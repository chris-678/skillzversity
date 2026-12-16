# Skillzversity speed optimization — 2026-12-15

## Baseline (origin TTFB, median of 5, logged-out)
- Live: / 2.08s · /courses/ 2.04s · course page 2.14s · /login/ 2.12s
- Staging: / ~0.65s · /courses/ ~0.69s
- Autoload: 607 options / 245,446 bytes. HTML: home 107 KB, courses 82 KB.

## Root causes found (top 3)
1. **Live domain had PHP-FPM disabled** (`php_fpm: 0`) — every request spawned a fresh php-cgi process; staging had an FPM pool. This was the live-vs-staging gap.
2. **No page cache and no object cache** — every anonymous view ran full WordPress + WooCommerce + Wordfence.
3. **Dead-plugin autoload bloat** — Tutor/ElementsKit/Jetpack-sync leftovers (email_template_data 59 KB, tutor_option, elementskit data) loaded on every request. Plus oversized images (up to 5.4 MB originals).

## Optimizations applied
- **PHP-FPM enabled for skillzversity.com** (ea-php85 pool: pm_max_children 10, pm_max_requests 100, idle timeout 30s); httpd conf rebuilt.
- **Memcached object cache**: memcached 1.6.9 installed/enabled (127.0.0.1:11211, 256 MB); custom `object-cache.php` drop-in (multi-get, direct add). Live + staging.
- **Anonymous page cache** (`advanced-cache.php` drop-in, WP_CACHE on): static HTML for anonymous GETs only, 45-min TTL, X-SV-Cache header. Strict exclusions: logged-in/Woo-session/cart cookies, /login /register /dashboard /settings /learn /cart /checkout /my-account /wp-admin /wp-json, POST, search, non-tracking query args. Purge hooks in sv-essentials (save_post, settings save, review moderation, product update, theme switch).
- **Autoload trim**: 8 dead-plugin options set to autoload=no → 599 options / 133,283 bytes (−46%).
- **WebP images**: 388 WebP versions generated for uploads >150 KB (137 MB saved); sv-essentials wraps uploads `<img>` in `<picture>` with WebP source + original fallback.
- **Static cache headers**: .htaccess Expires/Cache-Control (images/fonts 1y immutable, css/js 1mo).

## Results (origin TTFB, median of 5)
- / : 2.08s → **0.56s** (cache HIT ~0.28–0.57s incl. TLS; HTTP HIT 0.30s)
- /courses/ : 2.04s → **0.66s**
- Course page: 2.14s → **0.60s**
- /login/ (always dynamic): 2.12s → **0.71s**
- /register/: **0.69s**
- Dynamic (uncached) renders: ~0.6–0.75s, matching staging.

## Verification
- Homepage/courses/course 200 logged-out with correct content; X-SV-Cache HIT for anonymous.
- Logged-in requests never served from page cache (cookie exclusion proven); real login 302 → dashboard "Welcome back"; homepage shows Log out.
- /cart/ dynamic 200; add-to-cart 302s to login notice (dynamic); /register/ 200.
- Purge freshness: saving a course cleared the cache (next fetch MISS with new timestamp); change reverted.
- AI summarize REST: 200 with real summary for an enrolled test user (403 sv_not_enrolled for non-enrolled, as designed). Courses REST 200.
- WebP: homepage serves 5 `<picture>` WebP sources; WebP files return 200 with immutable cache headers.
- No debug.log; no new fatals. Test users deleted.

## Deliberately not changed
- Wordfence kept (security; cost acceptable now under FPM + caches). WooCommerce/WooPayments/Paystack kept (payments).
- No DB indexes added — no specific slow query stood out once FPM/object cache landed; DB is small (options 6.6 MB).
- OPcache already enabled (128 MB, 4000 files) — no tuning needed.
- Staging received the same code/drop-ins; its uploads were not WebP-converted (live only).

## Rollback
Backup: /home/elajremo/recovery-2026-12-15-speed/ (DB dump + active plugin list). Caches can be disabled by removing wp-content/advanced-cache.php + object-cache.php and setting WP_CACHE false; FPM can be disabled by removing skillzversity.com.php-fpm.yaml + php_fpm_config --rebuild.
