(function () {
function initReadingPosition() {
    if (typeof InitRPData === 'undefined' || !InitRPData.postId) return;

    const postId         = InitRPData.postId;
    const delay           = InitRPData.delay || 1000;
    const isLoggedIn      = !!InitRPData.loggedIn;
    const savedPositions  = InitRPData.savedPositions || {};
    const storageKey      = 'init_rp_' + postId;
    const restBase        = ((InitRPData.restUrl ? String(InitRPData.restUrl) : '/wp-json/initrepo/v1').replace(/\/$/, '')) + '/scroll';
    const headersJSON     = {
        'Content-Type': 'application/json',
        'X-WP-Nonce': InitRPData.nonce || ''
    };

    // localStorage có thể ném lỗi (Safari private mode cũ, trình duyệt chặn
    // cookie/storage, hết quota...) — bọc lại để lỗi storage không làm chết
    // toàn bộ script (và cả phần đồng bộ server cho user đã đăng nhập).
    function storageGet(key) {
        try { return window.localStorage.getItem(key); } catch (e) { return null; }
    }
    function storageSet(key, value) {
        try { window.localStorage.setItem(key, value); } catch (e) { /* ignore */ }
    }
    function storageRemove(key) {
        try { window.localStorage.removeItem(key); } catch (e) { /* ignore */ }
    }

    // Auto-clear at end of content area (from localized PHP; default ON)
    const autoClearOnEnd = !!InitRPData.autoClearOnEnd;

    // Multiple selectors support: ".entry-content, .post-content, #main"
    const selectors = (InitRPData && typeof InitRPData.selector === 'string')
        ? InitRPData.selector.split(',').map(s => s.trim()).filter(Boolean)
        : [];

    // Resolve elements once on load.
    const scopeElements = selectors.length
        ? selectors.map(sel => document.querySelector(sel)).filter(el => el && el.isConnected)
        : [];

    // ─── Cache absolute bounds (scoped elements + full page height) ───────────
    // getBoundingClientRect() and *.scrollHeight reads are layout-forcing.
    // We compute them once after DOMContentLoaded, refresh on resize (debounced)
    // and once more after full 'load' (images can grow the page afterwards),
    // so scroll handlers only ever do arithmetic, never layout queries.

    /** @type {Array<{absTop: number, absBottom: number}>} */
    let scopeBounds = [];
    let pageHeight  = 0;

    function refreshBounds() {
        const viewportY = window.scrollY || window.pageYOffset || 0;

        scopeBounds = scopeElements.map(el => {
            const rect        = el.getBoundingClientRect();
            const absTop      = viewportY + rect.top;
            const heightGuess = Math.max(el.scrollHeight || 0, rect.height || 0, el.clientHeight || 0);
            return { absTop, absBottom: absTop + heightGuess };
        });

        pageHeight = Math.max(
            document.body.scrollHeight || 0,
            document.documentElement.scrollHeight || 0
        );
    }

    refreshBounds();

    let resizeTimer;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(refreshBounds, 200);
    }, { passive: true });

    window.addEventListener('load', refreshBounds, { passive: true, once: true });
    // ─────────────────────────────────────────────────────────────────────────

    // Single source of truth for device — JS only.
    function getDevice() {
        if (/Mobi|Android/i.test(navigator.userAgent)) return 'mobile';
        if (window.innerWidth >= 1024) return 'pc';
        return 'tablet';
    }
    const device = getDevice();
    const savedPosition = savedPositions[device] || 0;

    // Restore scroll position
    if (savedPosition > 0) {
        window.scrollTo({ top: savedPosition, behavior: 'smooth' });
    } else {
        const localPos = storageGet(storageKey);
        if (localPos) {
            const y = parseInt(localPos, 10);
            if (!Number.isNaN(y) && y > 0) {
                window.scrollTo({ top: y, behavior: 'smooth' });
            }
        }
    }

    // ─── Scroll metric helpers (use cached bounds, never touch layout) ────────

    function computePercent(y, innerH) {
        for (let i = 0; i < scopeBounds.length; i++) {
            const { absTop, absBottom } = scopeBounds[i];
            if (y >= (absTop - 1) && y < (absBottom - 1)) {
                const yRel  = Math.max(0, y - absTop);
                const denom = Math.max(1, (absBottom - absTop) - innerH);
                return Math.min(100, Math.max(0, Math.round((yRel / denom) * 100)));
            }
        }
        const denom = Math.max(1, pageHeight - innerH);
        return Math.min(100, Math.max(0, Math.round((y / denom) * 100)));
    }

    function inScope(y) {
        if (!scopeBounds.length) return true;
        for (let i = 0; i < scopeBounds.length; i++) {
            const { absTop, absBottom } = scopeBounds[i];
            if (y >= (absTop - 1) && y < (absBottom - 1)) return true;
        }
        return false;
    }

    function isNearBottomPage(y, innerH) {
        return (innerH + y) >= (pageHeight - 100);
    }

    function isNearEndOfAnyScope(y, innerH) {
        for (let i = 0; i < scopeBounds.length; i++) {
            if ((innerH + y) >= (scopeBounds[i].absBottom - 100)) return true;
        }
        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────

    // ─── Behavior-based sync engine ────────────────────────────────────────────
    // Goal: talk to the server only on meaningful checkpoints instead of on a
    // fixed timer, so a reader who scrolls straight through an article and
    // leaves fires close to ONE request total, not one every few seconds.
    //
    //   - Scrolling down continuously  → hold off, just track locally
    //   - Real upward reversal (re-reading) → sync the FURTHEST point reached
    //     (never the current, lower position — so resuming never regresses)
    //   - Long continuous forward read  → occasional heartbeat, as a safety net
    //   - Tab hidden / closed          → final flush of any unsynced progress
    //   - Reaching the end of content  → clear, same as before
    //
    // REVERSE_THRESHOLD_PX filters out hand jitter so a couple of pixels of
    // wobble doesn't count as "the reader turned back". HEARTBEAT_MS bounds
    // the worst case (e.g. the tab is killed without pagehide/visibilitychange
    // ever firing) without reintroducing frequent polling.
    const REVERSE_THRESHOLD_PX = 80;
    const HEARTBEAT_MS         = (InitRPData.heartbeatMs > 0) ? InitRPData.heartbeatMs : 30000;
    const MIN_SEND_GAP_MS      = 1000; // hard floor between any two network sends

    let maxY      = Math.max(savedPosition, parseInt(storageGet(storageKey), 10) || 0, window.scrollY || 0);
    // syncedY: vị trí đã được server XÁC NHẬN nhận (cache HOẶC DB) — dùng để
    // tránh gửi lặp lại cùng một giá trị chưa đổi.
    // dbSyncedY: vị trí ĐÃ CHẮC CHẮN nằm trong DB (không phải cache-only) —
    // dùng riêng để quyết định final flush có cần ghi DB không. Heartbeat
    // cache-only (xem rest-api.php) chỉ nâng syncedY, KHÔNG nâng dbSyncedY,
    // để lần reversal/final kế tiếp vẫn ghi DB thật, không bị "tưởng nhầm"
    // là đã bền vững chỉ vì đã có trong cache.
    let syncedY   = savedPosition;
    let dbSyncedY = savedPosition;
    let runPeakY  = maxY;
    let dir       = null; // 'down' | 'up'
    let lastSent  = Date.now(); // treat page load as t0 so heartbeat doesn't fire on the first tick

    // serverCleared: đã gửi lệnh xóa vị trí lên server và chưa có lần lưu nào
    // sau đó. Khi người đọc lượn qua lại vùng cuối bài (bình luận, footer...),
    // mỗi lần dừng cuộn trước đây đều bắn 1 request xóa mới (xóa + 2 query
    // user_meta phía server) dù chẳng còn gì để xóa — giờ chỉ gửi 1 lần cho
    // tới khi có tiến độ mới được lưu.
    let serverCleared = false;

    let timeout;
    let lastScrollY      = window.scrollY || window.pageYOffset || 0;
    let lastKnownInnerH  = window.innerHeight || 0;

    /**
     * Gửi payload lên server. Trả về Promise<object|null> — object (body đã
     * parse) chỉ khi server XÁC NHẬN thành công (không throttle, không lỗi
     * mạng/HTTP); null nếu thất bại dưới mọi hình thức.
     */
    function sendPayload(extra) {
        return fetch(restBase, {
            method: 'POST',
            headers: headersJSON,
            credentials: 'same-origin',
            body: JSON.stringify(Object.assign({ post_id: postId, device: device }, extra))
        })
            .then(function (r) {
                if (!r.ok) return null;
                return r.json().then(function (json) {
                    return (json && json.success === true) ? json : null;
                });
            })
            .catch(function () { return null; });
    }

    /**
     * Persist `y` (always the furthest point, maxY) as the saved position.
     * Guarded by MIN_SEND_GAP_MS so a reversal-trigger and a heartbeat-trigger
     * can never double-fire back to back.
     *
     * syncedY/dbSyncedY chỉ tăng lên SAU KHI server xác nhận (thay vì
     * optimistic-update ngay khi gửi như trước) — nếu server throttle/lỗi,
     * checkpoint kế tiếp sẽ tự retry vì maxY vẫn còn lớn hơn watermark tương
     * ứng, thay vì JS "tưởng" đã lưu rồi bỏ luôn.
     */
    function syncPosition(y, now, isHeartbeat) {
        if (!isLoggedIn) return;
        if (now - lastSent < MIN_SEND_GAP_MS) return;
        lastSent      = now;
        serverCleared = false;

        const innerH  = window.innerHeight || lastKnownInnerH;
        const percent = computePercent(y, innerH);
        const extra   = { scroll: y, percent: percent, screen_height: innerH };
        if (isHeartbeat) extra.heartbeat = 1;

        sendPayload(extra).then(function (json) {
            if (!json) return;
            syncedY = Math.max(syncedY, y);
            // `queued`: chế độ write-behind — server đã xếp hàng và cron nền
            // sẽ ghi DB, nên coi như đã bền vững (không cần reversal/final
            // gửi lại cùng vị trí này nữa).
            if (!json.cached || json.queued) {
                dbSyncedY = Math.max(dbSyncedY, y);
            }
        });
    }

    function clearPosition(now) {
        maxY      = 0;
        syncedY   = 0;
        dbSyncedY = 0;
        runPeakY  = 0;
        storageRemove(storageKey);

        if (isLoggedIn && !serverCleared) {
            lastSent      = now;
            serverCleared = true;

            fetch(restBase, {
                method: 'POST',
                headers: headersJSON,
                credentials: 'same-origin',
                body: JSON.stringify({ post_id: postId, device: device, action: 'delete' })
            })
                .then(function (r) {
                    // Không xóa được → cho phép thử lại ở lần chạm cuối bài kế tiếp.
                    if (!r.ok) serverCleared = false;
                })
                .catch(function () { serverCleared = false; });
        }
    }

    // Best-effort final save when the tab is hidden/closed — flushes any
    // unsynced progress (maxY) via sendBeacon so it survives page teardown.
    // So sánh với dbSyncedY (không phải syncedY): nếu tiến độ gần nhất chỉ
    // mới nằm trong cache (từ một heartbeat) chứ chưa thật sự vào DB, final
    // flush vẫn phải chạy để ghi DB thật — đây là cơ hội cuối cùng.
    // `final: 1` báo server bỏ qua rate limit VÀ bỏ qua nhánh cache-only.
    function sendFinalPosition() {
        if (!isLoggedIn) return;
        if (maxY <= dbSyncedY) return; // đã chắc chắn nằm trong DB rồi, không có gì để ghi thêm

        const now = Date.now();
        lastSent      = now;
        serverCleared = false;
        syncedY       = maxY;
        dbSyncedY = maxY; // fire-and-forget (beacon/keepalive không có response để xác nhận)

        const innerH  = window.innerHeight || lastKnownInnerH;
        const percent = computePercent(maxY, innerH);

        const payload = JSON.stringify({
            post_id:       postId,
            device:        device,
            scroll:        maxY,
            percent:       percent,
            screen_height: innerH,
            final:         1
        });

        if (navigator.sendBeacon) {
            // sendBeacon can't set custom headers, so the REST nonce travels via
            // query string instead (WP core also accepts `_wpnonce` there). A
            // Blob with an explicit JSON type makes the request Content-Type
            // application/json so WP parses the body as JSON params.
            const url  = restBase + '?_wpnonce=' + encodeURIComponent(InitRPData.nonce || '');
            const blob = new Blob([payload], { type: 'application/json' });
            navigator.sendBeacon(url, blob);
        } else {
            fetch(restBase, {
                method:      'POST',
                headers:     headersJSON,
                credentials: 'same-origin',
                keepalive:   true,
                body:        payload
            }).catch(() => {});
        }
    }

    window.addEventListener('pagehide', sendFinalPosition);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') sendFinalPosition();
    });

    // ─────────────────────────────────────────────────────────────────────────

    window.addEventListener('scroll', () => {
        clearTimeout(timeout);
        timeout = setTimeout(() => {
            const viewportY   = window.scrollY || window.pageYOffset || 0;
            const innerHeight = window.innerHeight || 0;
            const now         = Date.now();

            lastKnownInnerH = innerHeight;

            if (viewportY > lastScrollY) {
                dir = 'down';
            } else if (viewportY < lastScrollY) {
                dir = 'up';
            }

            // autoClearOnEnd=true + no selector configured → fall through to page-bottom check.
            const nearEndScope = autoClearOnEnd && scopeBounds.length > 0 && isNearEndOfAnyScope(viewportY, innerHeight);
            const nearEndPage  = autoClearOnEnd && scopeBounds.length === 0 && isNearBottomPage(viewportY, innerHeight);

            if (nearEndScope || nearEndPage) {
                clearPosition(now);
                lastScrollY = viewportY;
                return;
            }

            if (inScope(viewportY)) {
                if (dir === 'down') {
                    runPeakY = Math.max(runPeakY, viewportY);
                    maxY     = runPeakY;
                    storageSet(storageKey, String(maxY));

                    // Still reading forward, but it's been a while since the last
                    // sync — send a heartbeat so a crash/kill can't lose too much.
                    if (maxY > syncedY && (now - lastSent) >= HEARTBEAT_MS) {
                        syncPosition(maxY, now, true);
                    }
                } else if (dir === 'up') {
                    const reversedBy = runPeakY - viewportY;
                    // So với dbSyncedY (không phải syncedY): nếu maxY hiện tại mới
                    // chỉ được một heartbeat cache-only báo cáo, vẫn cần một lần
                    // ghi DB thật khi người đọc quay lại đọc (reversal) — tránh vị
                    // trí "kẹt" mãi trong cache mà không bao giờ được ghi bền vững.
                    if (reversedBy >= REVERSE_THRESHOLD_PX && maxY > dbSyncedY) {
                        // Real backscroll (re-reading), not hand jitter — persist
                        // the furthest point reached, not this lower position.
                        syncPosition(maxY, now, false);
                    }
                }
            }

            lastScrollY = viewportY;
        }, delay);
    }, { passive: true });
}

// Script có thể được nạp SAU khi DOMContentLoaded đã bắn (plugin tối ưu hóa
// kiểu "delay/defer JS until interaction", nạp động, v.v.) — khi đó listener
// DOMContentLoaded không bao giờ chạy và plugin im lặng không hoạt động.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initReadingPosition);
} else {
    initReadingPosition();
}
})();
