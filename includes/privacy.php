<?php
/**
 * Personal data export and erasure (Tools → Export Personal Data / Erase Personal Data).
 *
 * Export: every saved reading position of the member (post, device, progress, last update).
 * Erase: deletes them all, including positions still waiting in the write buffer and old
 * positions not yet moved from user meta.
 *
 * Guests keep their position only in their own browser (localStorage), so nothing is stored
 * on the site for them.
 *
 * @package InitReadingPosition
 * @since   1.12
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ==========================
// Helpers
// ==========================

/**
 * Rows exported per page.
 *
 * @since 1.12
 *
 * @return int
 */
function init_plugin_suite_reading_position_privacy_per_page() {
	/**
	 * Filters the reading positions exported per page.
	 *
	 * @since 1.12
	 *
	 * @param int $per_page Default 500.
	 */
	return max( 50, min( 5000, (int) apply_filters( 'init_plugin_suite_reading_position_privacy_per_page', 500 ) ) );
}

/**
 * User ID of an email address, or 0.
 *
 * @since 1.12
 *
 * @param string $email_address Email address of the request.
 * @return int
 */
function init_plugin_suite_reading_position_privacy_user_id( $email_address ) {
	$user = get_user_by( 'email', (string) $email_address );
	return $user ? (int) $user->ID : 0;
}

/**
 * Make the database complete for one member: write the positions waiting in the write
 * buffer and move old user meta positions into the table.
 *
 * @since 1.12
 *
 * @param int $user_id User ID.
 * @return bool False when positions are still waiting in the buffer.
 */
function init_plugin_suite_reading_position_privacy_prepare( $user_id ) {
	$ready = true;

	if ( function_exists( 'init_plugin_suite_reading_position_flush_write_behind' ) && function_exists( 'init_plugin_suite_reading_position_write_behind_backlog' )
		&& init_plugin_suite_reading_position_write_behind_backlog() > 0 ) {
		$ready = init_plugin_suite_reading_position_flush_write_behind( 10 ) <= 0;
	}

	if ( ! init_plugin_suite_reading_position_migration_is_done() ) {
		init_plugin_suite_reading_position_migrate_user( (int) $user_id );
	}

	return $ready;
}

/**
 * Label of a device key.
 *
 * @since 1.12
 *
 * @param string $device pc, mobile or tablet.
 * @return string
 */
function init_plugin_suite_reading_position_privacy_device_label( $device ) {
	$labels = array(
		'pc'     => __( 'Computer', 'init-reading-position' ),
		'mobile' => __( 'Phone', 'init-reading-position' ),
		'tablet' => __( 'Tablet', 'init-reading-position' ),
	);
	return isset( $labels[ $device ] ) ? $labels[ $device ] : (string) $device;
}

// ==========================
// Exporter
// ==========================

add_filter( 'wp_privacy_personal_data_exporters', 'init_plugin_suite_reading_position_register_privacy_exporter' );

/**
 * Register the exporter.
 *
 * @since 1.12
 *
 * @param array $exporters Exporters.
 * @return array
 */
function init_plugin_suite_reading_position_register_privacy_exporter( $exporters ) {
	$exporters['init-reading-position'] = array(
		'exporter_friendly_name' => __( 'Init Reading Position', 'init-reading-position' ),
		'callback'               => 'init_plugin_suite_reading_position_privacy_export',
	);
	return $exporters;
}

/**
 * Export the member's reading positions, one page at a time.
 *
 * @since 1.12
 *
 * @param string $email_address Email address.
 * @param int    $page          Page.
 * @return array
 */
function init_plugin_suite_reading_position_privacy_export( $email_address, $page = 1 ) {
	global $wpdb;

	$user_id = init_plugin_suite_reading_position_privacy_user_id( $email_address );
	if ( ! $user_id || ! init_plugin_suite_reading_position_table_exists() ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	if ( 1 === (int) $page ) {
		init_plugin_suite_reading_position_privacy_prepare( $user_id );
	}

	$table    = init_plugin_suite_reading_position_table();
	$per_page = init_plugin_suite_reading_position_privacy_per_page();
	$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the plugin's own helper.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin export, one page at a time.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, post_id, device, percent, updated_at FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
			$user_id,
			$per_page,
			$offset
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rows = is_array( $rows ) ? $rows : array();

	$data   = array();
	$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	foreach ( $rows as $row ) {
		$post_id = (int) $row['post_id'];
		$title   = get_the_title( $post_id );
		$url     = 'publish' === get_post_status( $post_id ) ? get_permalink( $post_id ) : '';

		$items = array(
			array(
				'name'  => __( 'Post', 'init-reading-position' ),
				'value' => '' !== $title ? $title : '#' . $post_id,
			),
			array(
				'name'  => __( 'Device', 'init-reading-position' ),
				'value' => init_plugin_suite_reading_position_privacy_device_label( (string) $row['device'] ),
			),
			array(
				'name'  => __( 'Progress', 'init-reading-position' ),
				'value' => (int) $row['percent'] . '%',
			),
			array(
				'name'  => __( 'Last read', 'init-reading-position' ),
				'value' => get_date_from_gmt( (string) $row['updated_at'], $format ),
			),
		);
		if ( $url ) {
			$items[] = array(
				'name'  => __( 'Link', 'init-reading-position' ),
				'value' => $url,
			);
		}

		$data[] = array(
			'group_id'          => 'init-reading-position',
			'group_label'       => __( 'Reading positions', 'init-reading-position' ),
			'group_description' => __( 'Where you stopped reading each post, so you can continue from there.', 'init-reading-position' ),
			'item_id'           => 'init-reading-position-' . (int) $row['id'],
			'data'              => $items,
		);
	}

	return array(
		'data' => $data,
		'done' => count( $rows ) < $per_page,
	);
}

// ==========================
// Eraser
// ==========================

add_filter( 'wp_privacy_personal_data_erasers', 'init_plugin_suite_reading_position_register_privacy_eraser' );

/**
 * Register the eraser.
 *
 * @since 1.12
 *
 * @param array $erasers Erasers.
 * @return array
 */
function init_plugin_suite_reading_position_register_privacy_eraser( $erasers ) {
	$erasers['init-reading-position'] = array(
		'eraser_friendly_name' => __( 'Init Reading Position', 'init-reading-position' ),
		'callback'             => 'init_plugin_suite_reading_position_privacy_erase',
	);
	return $erasers;
}

/**
 * Delete the member's reading positions.
 *
 * @since 1.12
 *
 * @param string $email_address Email address.
 * @param int    $page          Page.
 * @return array
 */
function init_plugin_suite_reading_position_privacy_erase( $email_address, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature of WordPress erasers.
	$out = array(
		'items_removed'  => false,
		'items_retained' => false,
		'messages'       => array(),
		'done'           => true,
	);

	$user_id = init_plugin_suite_reading_position_privacy_user_id( $email_address );
	if ( ! $user_id || ! init_plugin_suite_reading_position_table_exists() ) {
		return $out;
	}

	// Positions still in the buffer would be written back after the erasure.
	if ( ! init_plugin_suite_reading_position_privacy_prepare( $user_id ) ) {
		$out['items_retained'] = true;
		$out['messages'][]     = __( 'Some reading positions were still waiting to be saved. Run the erasure again in a few minutes to remove them too.', 'init-reading-position' );
	}

	// Batched internally; also clears the cached positions.
	if ( init_plugin_suite_reading_position_delete_where( 'user_id', $user_id ) > 0 ) {
		$out['items_removed'] = true;
	}

	return $out;
}

// ==========================
// Privacy policy
// ==========================

add_action( 'admin_init', 'init_plugin_suite_reading_position_privacy_policy_content' );

/**
 * Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide).
 *
 * @since 1.12
 *
 * @return void
 */
function init_plugin_suite_reading_position_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Init Reading Position remembers where readers stopped reading. Adjust the text to match the content types where it is turned on.', 'init-reading-position' ) . '</p>';
	$content .= '<p>' . esc_html__( 'When you read while logged in, we save where you stopped in each post (how far you scrolled, the percentage read, the type of device and the time), so you can continue from the same place on any device. If you are not logged in, this is only saved in your own browser.', 'init-reading-position' ) . '</p>';
	$content .= '<p>' . esc_html__( 'You can ask us to export or erase your reading positions. Positions you have not opened for a long time may also be removed automatically.', 'init-reading-position' ) . '</p>';

	wp_add_privacy_policy_content( 'Init Reading Position', wp_kses_post( $content ) );
}
