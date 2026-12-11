=== Init Reading Position – Remember, Return, Continue ===
Contributors: brokensmile.2103
Tags: scroll, reading, reading progress, resume reading, reading position
Requires at least: 5.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Remembers reading position and auto-scrolls when returning. Works for guests (localStorage) and logged-in users (custom DB table, per device).

== Description ==

Init Reading Position enhances the reading experience by remembering how far a visitor has read on a post.  
When they return, it automatically scrolls back to where they left off.

Perfect for:

* Long-form articles
* Tutorials or guides
* Web novels or manga
* Any content where readers often stop and come back later

This plugin is part of the [Init Plugin Suite](https://en.inithtml.com/init-plugin-suite-minimalist-powerful-and-free-wordpress-plugins/) — a collection of minimalist, fast, and developer-focused tools for WordPress.

GitHub repository: [https://github.com/brokensmile2103/init-reading-position](https://github.com/brokensmile2103/init-reading-position)

**Features**

* Saves scroll position using localStorage (guests) or a dedicated database table (logged-in users)
* Smart device-based sync: remembers position separately for PC, Mobile, and Tablet
* Automatically scrolls back on page load
* Lightweight, no jQuery, no bloat
* Easy to extend via filters
* Optional settings page to control which post types are enabled
* Automatically cleans up orphaned data when a post or a user account is permanently deleted
* Optional, off-by-default housekeeping to remove abandoned or very old reading positions on large, long-running sites
* Optional, off-by-default write buffer for high-traffic sites: saves go to the persistent object cache and are written to the database in batches by a background job

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install via Plugins → Add New.
2. Activate the plugin.
3. Go to **Settings → Reading Position** and choose which post types should support this feature.

== Frequently Asked Questions ==

= Does it sync across devices? =
Yes. For logged-in users, scroll position is stored in a dedicated database table, saved separately for each device type (PC, Mobile, Tablet).

= Will it work with custom post types? =
Yes. You can enable it for any public post type in the plugin settings page.

= Will it slow down my site? =
No. It only runs a small JS script on enabled single pages and stores data efficiently in a dedicated table with indexed queries.

= Does it clean up after itself when a post or user is deleted? =
Yes. When a post is permanently deleted, or a user account is permanently deleted, any reading positions pointing to it are automatically removed in the background — no leftover rows for content or accounts that no longer exist.

= Does it delete my readers' progress automatically? =
Not unless you turn it on. Two housekeeping options are available under Settings → Reading Position, both **disabled by default**:

* **Clean up abandoned progress** — removes a single saved position only when it hasn't been touched in a long time (configurable, default 365 days) *and* progress on it is very low (configurable, default under 10%). A position with high progress is always kept, no matter how old, since the reader may still come back to finish it.
* **Clean up inactive accounts** — removes *all* saved positions for an account once none of its reading positions, across every post, have been updated in a long time (configurable, default 730 days).

Both run in small background batches (via WP-Cron) so they never lock up the database, and both pause immediately if you turn them back off.

= My database is overwhelmed by reading position writes. What can I do? =
If your site has a persistent object cache (Redis, Memcached…), enable **Buffer writes in object cache** under Settings → Reading Position (disabled by default). Every save and clear from readers is then stored in the object cache and queued; a background job (every 5 minutes by default) writes the queue to the database using one multi-row query per batch instead of one query per request. Saving the same post on the same device many times between two runs only results in a single database write.

While a position is waiting to be written, it is read straight from the cache, so readers who reload the page always resume from their latest spot.

Things to know before turning it on:

* It needs a persistent object cache shared by all of your web servers. Without one, the option has no effect and positions are written directly to the database as usual.
* Positions saved after the last background run can be lost if the object cache is flushed or evicts them before they are written. The settings page shows how many positions are pending and when the last run happened.
* If the background job stops running (for example WP-Cron is disabled with no system cron), the plugin detects it and automatically falls back to writing directly to the database. For busy sites, running WP-Cron from a real system cron job is recommended.
* Turning the option off, or deactivating the plugin, writes any pending positions to the database first.

Developers can tune it with the `init_plugin_suite_reading_position_flush_interval` (seconds, default 300, minimum 60), `init_plugin_suite_reading_position_flush_batch` (rows per batch, default 500), `init_plugin_suite_reading_position_write_behind_ttl` (seconds, default 1 day) and `init_plugin_suite_reading_position_write_behind_active` filters.

== Screenshots ==

1. Simple settings page — choose post types and optionally enter a CSS selector (e.g. `.entry-content`) to limit where reading progress is tracked.

== Changelog ==

= 1.12 – December 11, 2026 =
- Added: Reading positions now appear in Tools → Export Personal Data (post, device, progress, last read time and link), and Tools → Erase Personal Data deletes them
- Added: Erasing first writes positions still waiting in the object cache buffer and moves old positions kept in user meta, so nothing comes back after the erasure; large histories are deleted in batches
- Added: Suggested text for your privacy policy under Settings → Privacy → Policy Guide
- Added: Filter `init_plugin_suite_reading_position_privacy_per_page` (rows per export page, default 500)
- Translations: POT file updated, Vietnamese translation updated

= 1.11 – October 17, 2026 =
- Added: Optional "Buffer writes in object cache" setting (disabled by default) for high-traffic sites with a persistent object cache. Every save, heartbeat and end-of-content clear is stored in the object cache and queued; a background WP-Cron job (every 5 minutes by default) writes the queue to the database in batches — one multi-row `INSERT … ON DUPLICATE KEY UPDATE` per 250 rows and batched `DELETE` queries for clears — instead of one query per request. Repeated saves of the same post/device between two runs collapse into a single write
- Added: Positions waiting in the buffer are read straight from the object cache, so readers who reload or come back before the background job runs still resume from their latest spot; pending clears are honored too, so a cleared position is never brought back from the older database row
- Added: Built-in safety nets — the buffer is only used when a persistent object cache is detected, falls back to direct database writes whenever the background job is overdue (e.g. WP-Cron not running) or a cache operation fails, retries rows whose database write failed, and recovers on its own after the object cache is flushed or restarted
- Added: Turning the option off keeps the background job running until every pending position has been written, then removes it; deactivating the plugin writes pending positions before unscheduling
- Added: The settings page shows whether a persistent object cache was detected, how many positions are pending, when the last background write ran, and warns when the background job appears to be stalled
- Added: Filters `init_plugin_suite_reading_position_flush_interval`, `init_plugin_suite_reading_position_flush_batch`, `init_plugin_suite_reading_position_write_behind_ttl` and `init_plugin_suite_reading_position_write_behind_active`
- Improved: Batched writes never overwrite a newer database row with an older buffered value, and a buffered clear never deletes a row saved after it
- Improved: The frontend script treats buffered saves as persisted, so it no longer re-sends the same position on re-read or tab close
- Updated: Vietnamese translation
- No breaking changes — with the new option left off (the default), behavior, REST API, database schema, cache keys and localStorage keys are unchanged

= 1.10 – September 28, 2026 =
- Fixed: The one-time user-meta migration used unescaped `LIKE` patterns — `_` is a SQL wildcard, so meta keys belonging to other plugins (e.g. `xinit_rp_settings`) could match and be deleted as junk. Patterns are now escaped with `$wpdb->esc_like()`, which also lets MySQL use the `meta_key` index instead of scanning the whole usermeta table on every batch
- Fixed: Permanently deleting a post (or user) with a very large number of saved positions loaded every affected row into PHP memory at once (166 MB for 300,000 rows in testing), which could exceed the memory limit mid-deletion. Rows are now removed in bounded batches of 1,000 (about 1 MB regardless of size); the "inactive accounts" cleanup uses the same batched path
- Fixed: Bulk reads could return incomplete data when the same post was first requested for a subset of devices; the shared per-post cache now fills in missing devices instead of trusting whatever was cached first
- Fixed: On sites with a persistent object cache, a heartbeat saved only to cache could be lost on reload if the per-post cache had expired during a long reading session; the newer cached position now takes priority over the older database row
- Fixed: Readers lingering near the end of a post sent a new "clear position" request on every scroll pause; it is now sent once until new progress is saved
- Fixed: The frontend script stopped entirely when `localStorage` was unavailable (blocked storage, some private-browsing modes), and never started when loaded after `DOMContentLoaded` (e.g. by "delay JavaScript" optimization plugins)
- Fixed: The settings page showed "Posts" as enabled after all post types had been unchecked, while the frontend correctly treated it as disabled
- Fixed: Enabling a cleanup option for the very first time now starts the job immediately, as it already did on later changes
- Fixed: The "abandoned progress" cleanup now clears cached positions after deleting rows rather than before, closing a window where a deleted position could be re-cached
- Fixed: Uninstall now also removes the internal `irp_index_migration_done` option
- Improved: Deleting a single saved position no longer runs legacy user-meta cleanup queries once migration is complete
- Improved: Database reads select only the columns they use; the migration completion check uses `LIMIT 1` instead of counting every remaining row
- Improved: Codebase follows the WordPress Coding Standards
- No breaking changes — hooks, filters, REST API, database schema, cache keys, and localStorage keys are unchanged

= 1.9 – September 10, 2026 =
- Added: Reading positions are now automatically deleted when their post or their user account is permanently deleted — previously these rows were left behind indefinitely, silently pointing at content or accounts that no longer exist
- Added: Optional "Clean up abandoned progress" setting (disabled by default) — periodically deletes a saved position only when it is both older than a configurable number of days (default 365) and its progress is below a configurable percentage (default 10%); positions with meaningful progress are never touched, no matter how old
- Added: Optional "Clean up inactive accounts" setting (disabled by default) — periodically deletes every saved position belonging to an account once none of its reading positions, across any post, have been updated in a configurable number of days (default 730)
- Improved: Both cleanup jobs run in small self-throttling batches via WP-Cron, walking the table by primary key (or by the existing `user_post_device` index prefix) — no new database index required, no long-running query, and no impact on sites that leave both options off
- Improved: Turning a cleanup option on from the settings page starts the corresponding job right away instead of waiting for the next scheduled check
- No breaking changes — REST API, database schema, localStorage keys, and frontend behavior remain fully compatible; both new cleanup options ship disabled and change nothing unless explicitly enabled

= 1.8 – August 2, 2026 =
- Fixed: The frontend script could fail to enqueue on every page of the site whenever the option controlling enabled post types had never been saved (fresh installs, or sites where the admin never opened Settings) — a mismatched default value caused the enabled post-type list to resolve to empty instead of the intended `post` default
- Fixed: Reading position saves could silently fail intermittently ("works, then doesn't") — the script previously marked a position as synced as soon as a save request was sent, without waiting for server confirmation; combined with server-side rate limiting on sites with a persistent object cache (Redis/Memcached), some saves were silently dropped while the script believed they had succeeded, resulting in stale or incorrect resume positions
- Added: The final save sent when a tab is hidden/closed now bypasses server-side rate limiting and always writes straight to the database — this is the last chance to persist unsaved progress, so it's no longer subject to being silently throttled or deferred away
- Improved: Save requests to the REST API now return an explicit `throttled` status instead of a false "success" when rate-limited, so the script can correctly retry instead of assuming the position was saved
- Added: On sites with a persistent object cache, heartbeat saves (the periodic safety-net sync sent while a reader keeps scrolling forward, as opposed to a real re-read reversal or the final save) are now written to cache instead of the database. This cuts sustained database write load dramatically on high-concurrency sites — e.g. a manga/webtoon theme with tens of thousands of simultaneously reading logged-in users — while page reloads still resume from the correct position, since reads are cache-first. Progress is always promoted to a real, durable database write at the next meaningful checkpoint (re-read reversal or tab close). Sites without a persistent object cache are unaffected and continue writing straight to the database, same as before
- Added: The heartbeat interval (default 30s) is now filterable via `init_plugin_suite_reading_position_heartbeat`, letting high-traffic sites widen the safety-net cadence to further reduce request volume at peak hours without editing plugin files
- No breaking changes — REST API, database schema, localStorage keys, and frontend behavior remain fully compatible

= 1.7 – August 1, 2026 =
- Added: Behavior-based sync engine replacing the fixed 5-second timer — the script now only talks to the server on meaningful checkpoints (a real upward reversal while re-reading, an occasional heartbeat while continuously reading forward, or right before the tab is hidden/closed), cutting network requests dramatically for the common case of a reader scrolling straight through an article
- Improved: The furthest scroll position ever reached is what gets persisted, not the current position — scrolling back up to re-read a section never regresses the saved/resume point, for both logged-in users and guests (localStorage)
- Improved: Scroll and resize listeners are now registered as passive — the browser no longer waits on the handler before scrolling, removing a source of jank on scroll-heavy pages
- Improved: Full-page scroll height is now cached alongside scoped-element bounds instead of being read on every debounced scroll tick — avoids repeated layout-forcing reads; refreshed on resize and once after full page load
- Added: Best-effort final save on tab hide/close (`pagehide` / `visibilitychange`) using `navigator.sendBeacon` where available — the last known position is no longer lost when a reader closes the tab between two sync checkpoints
- Improved: Reading position lookups now skip the legacy user_meta fallback entirely once the user_meta → database migration is confirmed complete — removes 1-2 unnecessary lookups per uncached request on the vast majority of sites
- Improved: Removed a redundant `user_id` database index — it duplicated the leftmost prefix of the existing `user_post_device` unique key, so dropping it removes unnecessary index-maintenance overhead on every write with no read-performance impact. Existing sites get this cleaned up automatically and safely, exactly once, on upgrade
- No breaking changes — REST API, database schema (aside from the redundant index removal above), localStorage keys, and frontend behavior remain fully compatible

= 1.6 – April 23, 2026 =
- Improved: Reading position retrieval is now handled via a single bulk query instead of multiple per-device lookups — reduces database queries and improves performance for logged-in users
- Added: Bulk cache layer for multi-device reading positions with a deterministic cache key (`pc_mobile_tablet`) — ensures consistent cache hits and simplifies invalidation logic
- Improved: Cache invalidation now clears both single-device and bulk cache entries — prevents stale data when users continue reading across sessions
- Improved: Data flow refactored to return all device positions (`pc`, `mobile`, `tablet`) in one payload — frontend now selects the correct device slot dynamically
- Fixed: Inconsistent cache key generation (previous md5-based keys) that could lead to stale or non-invalidated cache entries
- Fixed: Potential PHP notice when `savedPositions` was undefined for guest users — now always initialized with default values
- Improved: Internal code cleanup and minor optimizations for better maintainability and consistency
- No breaking changes — REST API, database schema, localStorage keys, and frontend behavior remain fully compatible

= 1.5 – April 23, 2026 =
- Improved: Device detection is now handled entirely by JavaScript — PHP no longer performs UA sniffing on the server side, eliminating mismatches between detected device on page load vs. save
- Improved: Saved scroll position lookup now tries all three device slots (pc, mobile, tablet) in order, so the correct position is always restored regardless of which device the user was last on
- Improved: Scope element bounds (`absTop`, `absBottom`) are now cached after DOMContentLoaded and refreshed on window resize — `getBoundingClientRect()` is no longer called on every scroll event
- Improved: REST API rate limiting switched from transient-based to `wp_cache`-based — eliminates transient writes to `wp_options` on high-traffic sites; works best with an object cache (Redis/Memcached), degrades gracefully without one
- Fixed: `autoClearOnEnd` with no CSS selector configured would never trigger the end-of-content clear; now correctly falls back to page-bottom detection in that case
- No breaking changes — REST API, localStorage keys, and all existing settings remain fully compatible

= 1.4 – April 21, 2026 =
- Refactored: Migration now runs via a self-scheduling WP-Cron event instead of admin_init
- Added: Automatic re-scheduling every 30 seconds until migration completes
- Improved: Removed dependency on admin requests for background processing
- Improved: Added locking to prevent overlapping migration runs
- No breaking changes

= 1.3 – April 21, 2026 =
- Added: Switched from user_meta storage to a dedicated custom database table for reading positions
- Added: Automatic migration from existing user_meta data to the new database structure (runs safely in the background)
- Added: Optimized database schema with unique keys (user_id, post_id, device) for efficient upsert operations
- Improved: Faster read/write performance and better scalability for large sites
- Improved: Reduced API request frequency by adding a throttle layer on top of existing debounce
- Improved: Device detection now uses normalized lowercase values (`pc`, `mobile`, `tablet`) for full backend consistency
- Improved: Added fail-safe handling for REST requests to prevent JavaScript errors on network issues
- Performance: Significantly reduced server load for logged-in users and improved overall responsiveness
- Backward-compatible: Existing user_meta data is migrated seamlessly, with fallback support during transition
- No breaking changes — REST API, localStorage keys, and frontend behavior remain fully compatible

= 1.2 – November 12, 2025 =
- Added: Support for multiple CSS selectors separated by commas (e.g. `.entry-content, .post-content, #main`)
- Added: Option "Auto-clear saved position at content end" (enabled by default)
- Improved: Scroll tracking now activates if the reader is inside *any* of the configured selector areas
- Improved: Percent calculation prioritizes the selector in scope, falls back to whole page when outside all selectors
- Behavior: When auto-clear is enabled, progress is cleared at the end of the content area; when disabled, it falls back to clearing at page end
- Zero breaking changes — existing settings, localStorage keys, and user_meta structure remain compatible

= 1.1 – November 5, 2025 =
- Added: CSS Selector option — plugin now only tracks progress inside the selected content area (e.g. `.entry-content`)
- Added: i18n ready strings for new settings field (English + Vietnamese translations included)
- Improved: Scroll position tracking logic — no longer saves progress when user scrolls outside the selected content area (e.g. comments section)
- Improved: Cleanup behavior — scroll progress is deleted only when reaching end of the page, never based on selector range
- No breaking changes — keeps old localStorage keys and user meta structure
- Updated: Admin settings page UI/UX (placeholder instead of default selector)

= 1.0 – May 20, 2025 =
- Initial release
- Saves scroll position using localStorage (guests) and user meta (logged-in users)
- Auto-scrolls back to last position on load
- Per-device storage (PC, Mobile, Tablet)
- Settings page to choose post types
- Filter `init_plugin_suite_reading_position_delay` to adjust debounce time

== License ==

This plugin is licensed under the GPLv2 or later.  
You are free to use, modify, and distribute it under the same license.
