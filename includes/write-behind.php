<?php
/**
 * Write-behind buffer: lưu vị trí đọc vào persistent object cache trước,
 * cron nền mới ghi xuống DB theo lô (tùy chọn, MẶC ĐỊNH TẮT).
 *
 * @package InitReadingPosition
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Tổng quan
 * ---------
 * Khi bật tùy chọn (và site có persistent object cache dùng chung như
 * Redis/Memcached), MỌI lần lưu/xóa vị trí từ REST API (heartbeat, reversal,
 * final, auto-clear cuối bài) chỉ ghi vào object cache rồi xếp hàng chờ.
 * Một cron nền (mặc định mỗi 5 phút) gom hàng đợi và ghi xuống DB bằng 1 câu
 * INSERT … ON DUPLICATE KEY UPDATE nhiều dòng cho mỗi lô (thay vì 1 UPSERT
 * cho mỗi request), DELETE cũng gộp theo lô.
 *
 * Đọc: init_plugin_suite_reading_position_get() / get_bulk() vốn đã ưu tiên
 * cache trước DB; entry đang chờ ghi được lưu đúng cache key đó (TTL dài),
 * nên người đọc luôn nhận vị trí mới nhất kể cả khi cron chưa chạy. Lệnh xóa
 * đang chờ được biểu diễn bằng "tombstone" để lần đọc không lấy lại row cũ
 * trong DB.
 *
 * Hàng đợi (không cần lệnh riêng của Redis, chỉ dùng API wp_cache_* chuẩn):
 *   - `mark_{u}_{p}_{d}` : cờ "đã xếp hàng" (wp_cache_add là atomic) → mỗi
 *                          (user, post, device) chỉ chiếm tối đa 1 slot dù lưu
 *                          bao nhiêu lần giữa 2 lượt cron.
 *   - `tail`             : bộ đếm tăng dần (wp_cache_incr là atomic) cấp số slot.
 *   - `slot_{n}`         : mô tả entry "u|p|d" nằm ở slot n.
 *   - `epoch`            : đổi mỗi khi bộ đếm bắt đầu lại từ 1 (cache bị flush /
 *                          evict) để cron biết phải đặt lại con trỏ đầu hàng.
 * Con trỏ đầu hàng (`head`) + `epoch` + `settled` nằm trong option
 * `irp_wb_queue_state` (không autoload), chỉ ghi khi cron thật sự xử lý.
 *
 * Thứ tự thao tác đảm bảo không mất cập nhật giữa writer và cron:
 *   writer: ghi giá trị → add cờ → (nếu add thành công) cấp slot.
 *   cron  : xóa cờ → đọc giá trị → ghi DB.
 * Writer ghi sau khi cron đã đọc sẽ add cờ thành công (cờ vừa bị xóa) và tự
 * xếp hàng lại cho lượt kế tiếp.
 *
 * An toàn khi có sự cố:
 *   - Không có persistent object cache, hoặc không cấp được slot → ghi DB trực
 *     tiếp như cũ.
 *   - Cron bị trễ quá ngưỡng (WP-Cron không chạy) → tự động ghi DB trực tiếp
 *     cho tới khi cron hoạt động lại.
 *   - Tắt tùy chọn → cron vẫn chạy tiếp tới khi hàng đợi trống rồi tự gỡ lịch.
 *   - Deactivate plugin → ghi nốt hàng đợi (trong giới hạn thời gian) rồi gỡ lịch.
 */

define( 'INIT_PLUGIN_SUITE_RP_WB_GROUP', 'irp_write_behind' );
define( 'INIT_PLUGIN_SUITE_RP_WB_EVENT', 'init_plugin_suite_reading_position_flush_event' );
define( 'INIT_PLUGIN_SUITE_RP_WB_SCHEDULE', 'init_rp_write_behind' );
define( 'INIT_PLUGIN_SUITE_RP_WB_STATE_OPTION', 'irp_wb_queue_state' );
define( 'INIT_PLUGIN_SUITE_RP_TOMBSTONE_PREFIX', 'irp_deleted|' );

// ==========================
// Cấu hình
// ==========================

/**
 * Tùy chọn write-behind có đang được bật trong Settings không (chưa xét môi trường).
 *
 * @return bool
 */
function init_plugin_suite_reading_position_write_behind_enabled() {
	return (bool) get_option( 'init_plugin_suite_reading_position_write_behind', 0 );
}

/**
 * Chu kỳ cron ghi DB (giây), mặc định 5 phút. Có thể giảm qua filter nhưng
 * tối thiểu 60 vì WP-Cron không chạy dày hơn.
 *
 * @return int
 */
function init_plugin_suite_reading_position_flush_interval() {
	return max( MINUTE_IN_SECONDS, (int) apply_filters( 'init_plugin_suite_reading_position_flush_interval', 5 * MINUTE_IN_SECONDS ) );
}

/**
 * Số entry tối đa xử lý trong 1 lô (1 câu UPSERT nhiều dòng).
 *
 * @return int
 */
function init_plugin_suite_reading_position_flush_batch_size() {
	return min( 1000, max( 50, (int) apply_filters( 'init_plugin_suite_reading_position_flush_batch', 500 ) ) );
}

/**
 * TTL của entry đang chờ ghi trong cache. Phải dài hơn hẳn chu kỳ cron để
 * dữ liệu còn sống tới lúc được ghi, kể cả khi cron chạy trễ.
 *
 * @return int
 */
function init_plugin_suite_reading_position_write_behind_ttl() {
	$floor = max( HOUR_IN_SECONDS, 10 * init_plugin_suite_reading_position_flush_interval() );
	return max( $floor, (int) apply_filters( 'init_plugin_suite_reading_position_write_behind_ttl', DAY_IN_SECONDS ) );
}

/**
 * TTL của cờ "đã xếp hàng". Ngắn hơn TTL entry: nếu slot bị evict mất thì
 * entry chỉ bị "kẹt" không xếp hàng lại được tối đa trong khoảng này.
 *
 * @return int
 */
function init_plugin_suite_reading_position_write_behind_marker_ttl() {
	return max( 10 * MINUTE_IN_SECONDS, 5 * init_plugin_suite_reading_position_flush_interval() );
}

/**
 * Cron trễ quá ngưỡng này (giây) thì coi như ngừng chạy → ghi DB trực tiếp.
 *
 * @return int
 */
function init_plugin_suite_reading_position_write_behind_stall_threshold() {
	return max( 15 * MINUTE_IN_SECONDS, 6 * init_plugin_suite_reading_position_flush_interval() );
}

// ==========================
// Trạng thái môi trường
// ==========================

/**
 * Cron ghi DB có đang chạy đúng hạn không. Chỉ đọc mảng cron (option
 * autoload) – không phát sinh query nào.
 *
 * @return bool
 */
function init_plugin_suite_reading_position_write_behind_cron_healthy() {
	$next = wp_next_scheduled( INIT_PLUGIN_SUITE_RP_WB_EVENT );

	if ( false === $next ) {
		// Lịch bị mất (ví dụ mảng cron bị ghi đè) – lên lịch lại, coi như khỏe.
		init_plugin_suite_reading_position_write_behind_schedule();
		return false !== wp_next_scheduled( INIT_PLUGIN_SUITE_RP_WB_EVENT );
	}

	return ( time() - $next ) < init_plugin_suite_reading_position_write_behind_stall_threshold();
}

/**
 * Write-behind có thực sự được dùng cho request hiện tại không: tùy chọn bật
 * + có persistent object cache + cron ghi DB còn chạy đúng hạn.
 *
 * @return bool
 */
function init_plugin_suite_reading_position_write_behind_active() {
	$active = init_plugin_suite_reading_position_write_behind_enabled()
		&& wp_using_ext_object_cache()
		&& init_plugin_suite_reading_position_write_behind_cron_healthy();

	/**
	 * Lọc quyết định dùng write-behind cho request hiện tại.
	 *
	 * Chỉ nên trả về true khi site có persistent object cache dùng chung giữa
	 * mọi web server – nếu không, vị trí đọc sẽ không bao giờ được ghi DB.
	 *
	 * @param bool $active Kết quả mặc định.
	 */
	return (bool) apply_filters( 'init_plugin_suite_reading_position_write_behind_active', $active );
}

// ==========================
// Tombstone (lệnh xóa đang chờ ghi)
// ==========================

/**
 * Tạo tombstone kèm thời điểm xóa (UTC) – lúc ghi DB chỉ xóa row không mới hơn mốc này.
 *
 * @param string $deleted_at MySQL datetime UTC.
 * @return string
 */
function init_plugin_suite_reading_position_make_tombstone( $deleted_at ) {
	return INIT_PLUGIN_SUITE_RP_TOMBSTONE_PREFIX . $deleted_at;
}

/**
 * Kiểm tra 1 giá trị cache có phải tombstone không.
 *
 * @param mixed $value Giá trị đọc từ cache.
 * @return bool
 */
function init_plugin_suite_reading_position_is_tombstone( $value ) {
	return is_string( $value ) && 0 === strpos( $value, INIT_PLUGIN_SUITE_RP_TOMBSTONE_PREFIX );
}

// ==========================
// Ghi vào buffer
// ==========================

/**
 * Lưu 1 vị trí vào buffer (cache + hàng đợi), KHÔNG đụng DB.
 *
 * @param int    $user_id       User ID.
 * @param int    $post_id       Post ID.
 * @param string $device        Device key.
 * @param int    $scroll_top    Scroll offset (px).
 * @param int    $percent       Progress (0-100).
 * @param int    $screen_height Viewport height (px).
 * @param string $updated_at    MySQL datetime UTC.
 * @return bool False nếu không xếp hàng được – caller phải ghi DB trực tiếp.
 */
function init_plugin_suite_reading_position_write_behind_save( $user_id, $post_id, $device, $scroll_top, $percent, $screen_height, $updated_at ) {
	$device = sanitize_key( $device );

	$data = array(
		'scrollTop'    => (int) $scroll_top,
		'percent'      => (int) $percent,
		'screenHeight' => (int) $screen_height,
		'updated'      => $updated_at,
		'postId'       => (int) $post_id,
		'device'       => $device,
		// Chưa có row DB thật cho bản ghi đang chờ này.
		'_id'          => 0,
	);

	init_plugin_suite_reading_position_cache_store( $user_id, $post_id, $device, $data, init_plugin_suite_reading_position_write_behind_ttl() );

	return init_plugin_suite_reading_position_write_behind_enqueue( $user_id, $post_id, $device );
}

/**
 * Xếp lệnh xóa 1 vị trí vào buffer (tombstone + hàng đợi), KHÔNG đụng DB.
 *
 * @param int    $user_id User ID.
 * @param int    $post_id Post ID.
 * @param string $device  Device key.
 * @return bool False nếu không xếp hàng được – caller phải xóa DB trực tiếp.
 */
function init_plugin_suite_reading_position_write_behind_delete( $user_id, $post_id, $device ) {
	// Còn meta cũ chưa migrate → để đường xóa trực tiếp lo phần dọn meta.
	if ( ! init_plugin_suite_reading_position_migration_is_done() ) {
		return false;
	}

	$device    = sanitize_key( $device );
	$tombstone = init_plugin_suite_reading_position_make_tombstone( current_time( 'mysql', true ) );

	init_plugin_suite_reading_position_cache_store( $user_id, $post_id, $device, $tombstone, init_plugin_suite_reading_position_write_behind_ttl() );

	return init_plugin_suite_reading_position_write_behind_enqueue( $user_id, $post_id, $device );
}

/**
 * Đưa 1 (user, post, device) vào hàng đợi nếu chưa có trong đó.
 *
 * @param int    $user_id User ID.
 * @param int    $post_id Post ID.
 * @param string $device  Device key.
 * @return bool
 */
function init_plugin_suite_reading_position_write_behind_enqueue( $user_id, $post_id, $device ) {
	$group      = INIT_PLUGIN_SUITE_RP_WB_GROUP;
	$descriptor = (int) $user_id . '|' . (int) $post_id . '|' . sanitize_key( $device );
	$marker     = init_plugin_suite_reading_position_write_behind_marker_key( $descriptor );

	// add() thất bại = entry đã nằm trong hàng đợi và cron chưa lấy ra; giá trị
	// mới vừa ghi vào cache sẽ được cron đọc khi tới lượt.
	if ( ! wp_cache_add( $marker, 1, $group, init_plugin_suite_reading_position_write_behind_marker_ttl() ) ) {
		return true;
	}

	$slot = init_plugin_suite_reading_position_write_behind_reserve_slot();

	if ( $slot > 0 && wp_cache_set( 'slot_' . $slot, $descriptor, $group, init_plugin_suite_reading_position_write_behind_ttl() ) ) {
		return true;
	}

	wp_cache_delete( $marker, $group );
	return false;
}

/**
 * Cấp 1 số slot mới (atomic qua wp_cache_incr).
 *
 * @return int Số slot (> 0) hoặc 0 nếu backend cache không hỗ trợ.
 */
function init_plugin_suite_reading_position_write_behind_reserve_slot() {
	$group = INIT_PLUGIN_SUITE_RP_WB_GROUP;
	$slot  = wp_cache_incr( 'tail', 1, $group );

	if ( false === $slot ) {
		// Bộ đếm chưa tồn tại (lần đầu, hoặc đã bị flush/evict). add() để chỉ
		// 1 request khởi tạo; không đặt TTL để bộ đếm không tự hết hạn.
		wp_cache_add( 'tail', 0, $group );
		$slot = wp_cache_incr( 'tail', 1, $group );
	}

	$slot = (int) $slot;

	if ( 1 === $slot ) {
		// Bộ đếm vừa bắt đầu lại từ đầu → đổi epoch để cron đặt lại con trỏ.
		wp_cache_set( 'epoch', wp_generate_password( 12, false ), $group );
	}

	return max( 0, $slot );
}

/**
 * Cache key của cờ "đã xếp hàng".
 *
 * @param string $descriptor "user|post|device".
 * @return string
 */
function init_plugin_suite_reading_position_write_behind_marker_key( $descriptor ) {
	return 'mark_' . str_replace( '|', '_', $descriptor );
}

// ==========================
// Ghi buffer xuống DB
// ==========================

/**
 * Đọc trạng thái con trỏ hàng đợi.
 *
 * @return array{epoch:string,head:int,settled:int}
 */
function init_plugin_suite_reading_position_write_behind_get_state() {
	$state = get_option( INIT_PLUGIN_SUITE_RP_WB_STATE_OPTION, array() );
	$state = is_array( $state ) ? $state : array();

	return array(
		'epoch'   => isset( $state['epoch'] ) ? (string) $state['epoch'] : '',
		'head'    => isset( $state['head'] ) ? max( 0, (int) $state['head'] ) : 0,
		'settled' => isset( $state['settled'] ) ? max( 0, (int) $state['settled'] ) : 0,
	);
}

/**
 * Số entry còn chờ ghi (ước lượng: tail − head).
 *
 * @return int
 */
function init_plugin_suite_reading_position_write_behind_backlog() {
	if ( ! wp_using_ext_object_cache() ) {
		return 0;
	}

	$state = init_plugin_suite_reading_position_write_behind_get_state();
	$tail  = (int) wp_cache_get( 'tail', INIT_PLUGIN_SUITE_RP_WB_GROUP );
	$epoch = wp_cache_get( 'epoch', INIT_PLUGIN_SUITE_RP_WB_GROUP );

	if ( ( false !== $epoch && (string) $epoch !== $state['epoch'] ) || $tail < $state['head'] ) {
		return $tail;
	}

	return $tail - $state['head'];
}

/**
 * Thống kê lượt ghi gần nhất (lưu trong cache, không ghi DB).
 *
 * @return array{time:int,rows:int}|null
 */
function init_plugin_suite_reading_position_write_behind_stats() {
	$stats = wp_cache_get( 'stats', INIT_PLUGIN_SUITE_RP_WB_GROUP );
	return is_array( $stats ) ? $stats : null;
}

/**
 * Ghi hàng đợi xuống DB theo lô, trong giới hạn thời gian.
 *
 * @param int $time_budget Số giây tối đa cho lượt này.
 * @return int Số entry còn lại trong hàng đợi (ước lượng).
 */
function init_plugin_suite_reading_position_flush_write_behind( $time_budget = 20 ) {
	if ( ! wp_using_ext_object_cache() ) {
		return 0;
	}

	$group = INIT_PLUGIN_SUITE_RP_WB_GROUP;

	// Khóa atomic (add) – tránh 2 lượt cron chạy chồng lên nhau.
	if ( ! wp_cache_add( 'flush_lock', 1, $group, 5 * MINUTE_IN_SECONDS ) ) {
		return init_plugin_suite_reading_position_write_behind_backlog();
	}

	$started  = time();
	$state    = init_plugin_suite_reading_position_write_behind_get_state();
	$original = $state;
	$batch    = init_plugin_suite_reading_position_flush_batch_size();
	$written  = 0;

	$tail  = (int) wp_cache_get( 'tail', $group );
	$epoch = wp_cache_get( 'epoch', $group );

	if ( false === $epoch ) {
		// Chỉ riêng key epoch bị evict (bộ đếm vẫn còn) – khôi phục epoch đang
		// lưu thay vì coi là khởi động lại, tránh quét lại toàn bộ slot cũ.
		// Nếu bộ đếm thật sự khởi động lại, writer nhận slot 1 sẽ đặt epoch mới.
		$epoch = '' !== $state['epoch'] ? $state['epoch'] : wp_generate_password( 12, false );
		wp_cache_add( 'epoch', $epoch, $group );
		$epoch = wp_cache_get( 'epoch', $group );
	}
	$epoch = (string) $epoch;

	if ( $epoch !== $state['epoch'] || $tail < $state['head'] ) {
		// Bộ đếm đã khởi động lại (cache bị flush/evict) – quét lại từ slot 1.
		$state = array(
			'epoch'   => $epoch,
			'head'    => 0,
			'settled' => 0,
		);
	}

	while ( $state['head'] < $tail && ( time() - $started ) < $time_budget ) {
		$start = $state['head'] + 1;
		$end   = min( $tail, $state['head'] + $batch );

		$slot_keys = array();
		for ( $n = $start; $n <= $end; $n++ ) {
			$slot_keys[ $n ] = 'slot_' . $n;
		}

		$slots        = init_plugin_suite_reading_position_cache_get_multiple( array_values( $slot_keys ), $group );
		$descriptors  = array();
		$processed_to = $state['head'];
		$stopped      = false;

		foreach ( $slot_keys as $n => $key ) {
			$value = isset( $slots[ $key ] ) ? $slots[ $key ] : false;

			if ( is_string( $value ) && '' !== $value ) {
				$descriptors[ $value ] = true;
				$processed_to          = $n;
				continue;
			}

			if ( $n <= $state['settled'] ) {
				// Slot đã tồn tại từ lượt trước mà vẫn trống → đã mất (evict), bỏ qua.
				$processed_to = $n;
				continue;
			}

			// Slot vừa được cấp nhưng writer có thể chưa kịp ghi – đợi lượt sau.
			$stopped = true;
			break;
		}

		if ( ! empty( $descriptors ) ) {
			$written += init_plugin_suite_reading_position_write_behind_flush_entries( array_keys( $descriptors ) );
		}

		if ( $processed_to > $state['head'] ) {
			init_plugin_suite_reading_position_cache_delete_multiple(
				array_slice( array_values( $slot_keys ), 0, $processed_to - $state['head'] ),
				$group
			);
			$state['head'] = $processed_to;
		}

		if ( $stopped || $processed_to < $end ) {
			break;
		}
	}

	$state['settled'] = $tail;

	if ( $state !== $original ) {
		update_option( INIT_PLUGIN_SUITE_RP_WB_STATE_OPTION, $state, false );
	}

	wp_cache_set(
		'stats',
		array(
			'time' => time(),
			'rows' => $written,
		),
		$group,
		DAY_IN_SECONDS
	);

	wp_cache_delete( 'flush_lock', $group );

	return max( 0, $tail - $state['head'] );
}

/**
 * Ghi 1 nhóm entry (đã khử trùng) xuống DB.
 *
 * @param string[] $descriptors Danh sách "user|post|device".
 * @return int Số entry đã ghi thành công.
 */
function init_plugin_suite_reading_position_write_behind_flush_entries( array $descriptors ) {
	$group   = INIT_PLUGIN_SUITE_RP_WB_GROUP;
	$entries = array();

	foreach ( $descriptors as $descriptor ) {
		$parts = explode( '|', $descriptor );
		if ( 3 !== count( $parts ) ) {
			continue;
		}

		$user_id = (int) $parts[0];
		$post_id = (int) $parts[1];
		$device  = sanitize_key( $parts[2] );

		if ( $user_id <= 0 || $post_id <= 0 || '' === $device ) {
			continue;
		}

		$entries[ $descriptor ] = array(
			'user_id'   => $user_id,
			'post_id'   => $post_id,
			'device'    => $device,
			'cache_key' => init_plugin_suite_reading_position_cache_key( $user_id, $post_id, $device ),
		);
	}

	if ( empty( $entries ) ) {
		return 0;
	}

	// Xóa cờ TRƯỚC khi đọc giá trị: writer ghi sau thời điểm này sẽ tự xếp hàng lại.
	$markers = array();
	foreach ( array_keys( $entries ) as $descriptor ) {
		$markers[] = init_plugin_suite_reading_position_write_behind_marker_key( $descriptor );
	}
	init_plugin_suite_reading_position_cache_delete_multiple( $markers, $group );

	$values = init_plugin_suite_reading_position_cache_get_multiple(
		wp_list_pluck( $entries, 'cache_key' ),
		init_plugin_suite_reading_position_cache_group()
	);

	$upserts = array();
	$deletes = array();

	foreach ( $entries as $descriptor => $entry ) {
		$value = isset( $values[ $entry['cache_key'] ] ) ? $values[ $entry['cache_key'] ] : false;

		if ( is_array( $value ) ) {
			$entry['scroll_top']    = max( 0, (int) ( $value['scrollTop'] ?? 0 ) );
			$entry['percent']       = min( 100, max( 0, (int) ( $value['percent'] ?? 0 ) ) );
			$entry['screen_height'] = max( 0, (int) ( $value['screenHeight'] ?? 0 ) );
			$entry['updated_at']    = init_plugin_suite_reading_position_normalize_datetime( $value['updated'] ?? '' );
			$upserts[ $descriptor ] = $entry;
		} elseif ( init_plugin_suite_reading_position_is_tombstone( $value ) ) {
			$entry['updated_at']    = init_plugin_suite_reading_position_normalize_datetime(
				substr( $value, strlen( INIT_PLUGIN_SUITE_RP_TOMBSTONE_PREFIX ) )
			);
			$deletes[ $descriptor ] = $entry;
		}
		// Giá trị không còn (bị evict, hoặc đã bị invalidate bởi một lần ghi DB
		// trực tiếp mới hơn) → không có gì để ghi.
	}

	$written = 0;

	foreach ( array_chunk( $upserts, 250, true ) as $chunk ) {
		if ( init_plugin_suite_reading_position_upsert_many( $chunk ) ) {
			$written += count( $chunk );
		} else {
			init_plugin_suite_reading_position_write_behind_requeue( array_keys( $chunk ) );
		}
	}

	foreach ( array_chunk( $deletes, 200, true ) as $chunk ) {
		if ( init_plugin_suite_reading_position_delete_many( $chunk ) ) {
			$written += count( $chunk );
		} else {
			init_plugin_suite_reading_position_write_behind_requeue( array_keys( $chunk ) );
		}
	}

	return $written;
}

/**
 * Xếp lại các entry ghi DB thất bại để lượt sau thử lại.
 *
 * @param string[] $descriptors Danh sách "user|post|device".
 */
function init_plugin_suite_reading_position_write_behind_requeue( array $descriptors ) {
	foreach ( $descriptors as $descriptor ) {
		$parts = explode( '|', $descriptor );
		if ( 3 === count( $parts ) ) {
			init_plugin_suite_reading_position_write_behind_enqueue( (int) $parts[0], (int) $parts[1], $parts[2] );
		}
	}
}

/**
 * Chuẩn hóa datetime MySQL (UTC); giá trị sai định dạng → thời điểm hiện tại.
 *
 * @param mixed $value Giá trị cần kiểm tra.
 * @return string
 */
function init_plugin_suite_reading_position_normalize_datetime( $value ) {
	$value = is_string( $value ) ? $value : '';

	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
		$value = current_time( 'mysql', true );
	}

	return $value;
}

/**
 * UPSERT nhiều dòng trong 1 câu lệnh.
 *
 * Chỉ ghi đè khi bản trong buffer KHÔNG cũ hơn row đang có trong DB – phòng
 * trường hợp hiếm một lần ghi trực tiếp (fallback) chen vào giữa lúc cron
 * đọc cache và lúc ghi DB. `updated_at` phải gán SAU CÙNG vì MySQL đánh giá
 * các phép gán từ trái sang phải.
 *
 * @param array $rows Mỗi phần tử: user_id, post_id, device, scroll_top, percent, screen_height, updated_at.
 * @return bool
 */
function init_plugin_suite_reading_position_upsert_many( array $rows ) {
	if ( empty( $rows ) ) {
		return true;
	}

	global $wpdb;
	$table        = init_plugin_suite_reading_position_table();
	$placeholders = array();
	$args         = array();

	foreach ( $rows as $row ) {
		$placeholders[] = '(%d, %d, %s, %d, %d, %d, %s)';
		array_push(
			$args,
			$row['user_id'],
			$row['post_id'],
			$row['device'],
			$row['scroll_top'],
			$row['percent'],
			$row['screen_height'],
			$row['updated_at']
		);
	}

	$values_sql = implode( ', ', $placeholders );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$result = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table} (user_id, post_id, device, scroll_top, percent, screen_height, updated_at)
			 VALUES {$values_sql}
			 ON DUPLICATE KEY UPDATE
			   scroll_top    = IF( VALUES(updated_at) >= updated_at, VALUES(scroll_top), scroll_top ),
			   percent       = IF( VALUES(updated_at) >= updated_at, VALUES(percent), percent ),
			   screen_height = IF( VALUES(updated_at) >= updated_at, VALUES(screen_height), screen_height ),
			   updated_at    = GREATEST( updated_at, VALUES(updated_at) )",
			$args
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	return false !== $result;
}

/**
 * DELETE nhiều (user, post, device) trong 1 câu lệnh. Chỉ xóa row không mới
 * hơn thời điểm ra lệnh xóa (cùng lý do với upsert_many()).
 *
 * @param array $rows Mỗi phần tử: user_id, post_id, device, updated_at.
 * @return bool
 */
function init_plugin_suite_reading_position_delete_many( array $rows ) {
	if ( empty( $rows ) ) {
		return true;
	}

	global $wpdb;
	$table      = init_plugin_suite_reading_position_table();
	$conditions = array();
	$args       = array();

	foreach ( $rows as $row ) {
		$conditions[] = '( user_id = %d AND post_id = %d AND device = %s AND updated_at <= %s )';
		array_push( $args, $row['user_id'], $row['post_id'], $row['device'], $row['updated_at'] );
	}

	$where_sql = implode( ' OR ', $conditions );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$where_sql}", $args ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	return false !== $result;
}

// ==========================
// Lịch cron
// ==========================

// Chu kỳ mặc định 5 phút (dưới mức 15 phút) là có chủ đích: khoảng thời gian
// dữ liệu chỉ nằm trong cache phải ngắn. Event chỉ được lên lịch khi admin bật tùy chọn (mặc
// định tắt), và tự gỡ khi tắt. Có thể nới qua filter
// `init_plugin_suite_reading_position_flush_interval`.
add_filter( 'cron_schedules', 'init_plugin_suite_reading_position_write_behind_cron_schedules' ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected

/**
 * Đăng ký chu kỳ cron riêng cho lượt ghi buffer.
 *
 * @param array $schedules Các chu kỳ hiện có.
 * @return array
 */
function init_plugin_suite_reading_position_write_behind_cron_schedules( $schedules ) {
	$schedules[ INIT_PLUGIN_SUITE_RP_WB_SCHEDULE ] = array(
		'interval' => init_plugin_suite_reading_position_flush_interval(),
		'display'  => __( 'Init Reading Position: write buffered positions', 'init-reading-position' ),
	);

	return $schedules;
}

/**
 * Lên lịch cron ghi buffer nếu chưa có.
 */
function init_plugin_suite_reading_position_write_behind_schedule() {
	if ( ! wp_next_scheduled( INIT_PLUGIN_SUITE_RP_WB_EVENT ) ) {
		wp_schedule_event( time() + init_plugin_suite_reading_position_flush_interval(), INIT_PLUGIN_SUITE_RP_WB_SCHEDULE, INIT_PLUGIN_SUITE_RP_WB_EVENT );
	}
}

add_action( INIT_PLUGIN_SUITE_RP_WB_EVENT, 'init_plugin_suite_reading_position_write_behind_runner' );

/**
 * Cron runner: ghi buffer; tự gỡ lịch khi tùy chọn đã tắt và hàng đợi đã trống.
 */
function init_plugin_suite_reading_position_write_behind_runner() {
	if ( ! wp_using_ext_object_cache() ) {
		// Không còn persistent object cache – không còn hàng đợi nào để ghi.
		wp_clear_scheduled_hook( INIT_PLUGIN_SUITE_RP_WB_EVENT );
		return;
	}

	$remaining = init_plugin_suite_reading_position_flush_write_behind();

	if ( 0 === $remaining && ! init_plugin_suite_reading_position_write_behind_enabled() ) {
		wp_clear_scheduled_hook( INIT_PLUGIN_SUITE_RP_WB_EVENT );
	}
}

add_action( 'admin_init', 'init_plugin_suite_reading_position_write_behind_maybe_schedule' );

/**
 * Đảm bảo lịch cron tồn tại khi tùy chọn đang bật (kể cả sau khi nâng cấp/khôi phục).
 */
function init_plugin_suite_reading_position_write_behind_maybe_schedule() {
	if ( init_plugin_suite_reading_position_write_behind_enabled() && wp_using_ext_object_cache() ) {
		init_plugin_suite_reading_position_write_behind_schedule();
	}
}

add_action( 'update_option_init_plugin_suite_reading_position_write_behind', 'init_plugin_suite_reading_position_write_behind_on_update', 10, 2 );
add_action( 'add_option_init_plugin_suite_reading_position_write_behind', 'init_plugin_suite_reading_position_write_behind_on_add', 10, 2 );

/**
 * Bật tùy chọn → lên lịch ngay. Tắt tùy chọn → GIỮ lịch để cron ghi nốt
 * hàng đợi, runner tự gỡ lịch khi đã trống.
 *
 * @param mixed $old_value Giá trị cũ (unused).
 * @param mixed $new_value Giá trị mới.
 */
function init_plugin_suite_reading_position_write_behind_on_update( $old_value, $new_value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
	if ( (bool) $new_value && wp_using_ext_object_cache() ) {
		init_plugin_suite_reading_position_write_behind_schedule();
	}
}

/**
 * Như init_plugin_suite_reading_position_write_behind_on_update() nhưng cho lần
 * lưu đầu tiên (option chưa từng tồn tại → chỉ `add_option_{$option}` chạy).
 *
 * @param string $option Option name (unused).
 * @param mixed  $value  Giá trị vừa lưu.
 */
function init_plugin_suite_reading_position_write_behind_on_add( $option, $value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
	init_plugin_suite_reading_position_write_behind_on_update( null, $value );
}

register_deactivation_hook( INIT_PLUGIN_SUITE_RP_FILE, 'init_plugin_suite_reading_position_write_behind_on_deactivation' );

/**
 * Deactivate: ghi nốt hàng đợi (tối đa ~25 giây) rồi gỡ lịch cron. Phần
 * còn sót (nếu hàng đợi quá lớn) vẫn nằm trong cache và được ghi tiếp khi
 * plugin được kích hoạt lại với tùy chọn còn bật.
 */
function init_plugin_suite_reading_position_write_behind_on_deactivation() {
	if ( wp_using_ext_object_cache() ) {
		init_plugin_suite_reading_position_flush_write_behind( 25 );
	}

	wp_clear_scheduled_hook( INIT_PLUGIN_SUITE_RP_WB_EVENT );
}
