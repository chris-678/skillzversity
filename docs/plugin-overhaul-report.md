# Skillzversity Plugin-Stack Overhaul Report

Date: 2026-12-15 · Scope: staging-first overhaul, then safe live rollout (Tutor→LMS live swap still pending Chris's go-ahead after staging review)
All custom plugins built from scratch, free, no subscriptions. Source: `~/workspace/goals/skillzversity-custom-lms/src/sv-plugins/`

## 1. Audit (live, before overhaul)

Live had 26 active plugins. Sizes are on-disk; autoloaded options totaled 342 KB / 682 options.

| Plugin | Purpose | Verdict | Notes |
|---|---|---|---|
| all-in-one-seo-pack (20 MB) | SEO | REPLACE → sv-seo | Only 3 custom titles + 5 descriptions in `aioseo_posts`; migrated to `_sv_seo_*` meta |
| google-analytics-for-wordpress / MonsterInsights (33 MB) | GA4 | REPLACE → sv-analytics | Double-tracking GA4 `G-TJZCJG3GDP` alongside Site Kit |
| google-site-kit (22 MB) | GA/Search Console | REPLACE → sv-analytics | Same GA4 ID as MonsterInsights |
| fluent-smtp (11 MB) | SMTP (Brevo) | REPLACE → sv-mailer | Password was AES-encrypted with WP salts; salt rotation during backdoor cleanup made it undecryptable — sv-mailer re-seeded from server Brevo auth (`/etc/exim.brevo.auth`) |
| wps-hide-login (1 MB) | Hidden login slug `izuchrisa` | REPLACE → sv-guard | Slug preserved exactly |
| loginizer (2 MB) | Login limiting | REPLACE → sv-guard | Default settings only |
| classic-editor (1 MB) | Classic editor | REPLACE → sv-essentials | sv-essentials defaults classic editor ON, matching live |
| hide-admin-bar-from-non-admins | Admin bar | REPLACE → sv-essentials | |
| easy-maintenance | Maintenance mode | REPLACE → sv-essentials | Was inactive in practice |
| ultimate-shortcode | Shortcodes | REPLACED → sv-essentials | Was malware (backdoor); already quarantined, never restored |
| userfeedback-lite (19 MB) | Feedback widget | REPLACE → sv-feedback | 0 feedback entries ever recorded |
| duplicator (13 MB) | Backup/migration | REPLACE → sv-backup | |
| updraftplus (32 MB) | Backups | REPLACE → sv-backup | No schedule configured (manual only) |
| mailpoet (53 MB) | Newsletter | REPLACE → sv-newsletter | 1,111 subscribers: 1,082 unconfirmed + 29 bounced, **0 subscribed**, 2 draft newsletters, never sent a campaign. All imported |
| buddypress (15 MB) | Community | REPLACE → sv-community-lite | Only activity/members/xprofile/notifications active; 700 activity rows, 23 in last 90 days. 699 rows imported |
| elementor (87 MB) + elementskit-lite (17 MB) | Page builder | REMOVE on staging; KEEP on live until theme swap | Live pages (Marketplace, Courses, About, Contact…) are Elementor-built; new theme replaces them at LMS swap time |
| tutor + tutor-pro + tutor-lms-certificate-builder + tutor-lms-elementor-addons + tutormate + tutor-paystack + tutor-stripe (~70 MB) | LMS | REMOVE on staging; KEEP live until Chris approves LMS swap | Live monetization = Tutor native checkout + Paystack (`monetize_by=tutor`); WooCommerce inactive on live |
| woocommerce (71 MB) | Commerce | KEEP-INFRA | Payment processing/checkout engine for new LMS; hand-rolling payments would endanger revenue |
| woo-paystack, woocommerce-payments, tutor-paystack, tutor-stripe | Payment gateways | KEEP-INFRA | Regulated payment processing; never hand-roll |
| woocommerce-paypal-payments (11 MB, inactive) | Gateway (unused) | REMOVE | Deleted |
| wordfence (22 MB) | WAF/security | KEEP-INFRA | Deep security layer; sv-guard complements, does not replace. (wflogs ownership fixed — geoip warnings resolved) |

KEEP-INFRA justification: payment gateways and WooCommerce handle card data, fraud checks and PCI scope — replacing them with hand-rolled code would put revenue and compliance at risk for zero speed benefit. Wordfence provides a maintained WAF/threat-intel feed that cannot be replicated by a small custom plugin. Everything else was replaced or removed.

## 2. What was built (9 custom plugins, 32–60 KB each vs 11–87 MB replaced)

- **sv-seo** — title templates, meta descriptions, canonical/robots, Open Graph/Twitter, XML sitemap at `/sitemap.xml` (transient-cached, core sitemaps disabled to avoid hijack), Organization/WebSite/Course/Breadcrumb JSON-LD, per-post meta box, breadcrumbs shortcode. Filters: `sv_seo_title/description/schema/og_image`.
- **sv-analytics** — GA4 gtag loader (default `G-TJZCJG3GDP`), outbound/download events, WooCommerce purchase + LMS enrollment events, admin-exclusion + consent-cookie support, dashboard link widget.
- **sv-mailer** — Brevo SMTP via `phpmailer_init`, From identity, mail log table + viewer, test send, FluentSMTP settings migration, 30-day log retention cron.
- **sv-guard** — hidden login (slug `izuchrisa`, wp-login.php 404s), login attempt limiting with lockouts + unlock UI, XML-RPC off, file editor off, REST user-enumeration blocked, security headers, author-enumeration redirect, generator removal.
- **sv-essentials** — classic editor toggle, admin-bar hiding, maintenance mode (503 + Retry-After, login-route safe), comment/emoji toggles, safe shortcodes (`sv_button`, `sv_columns`, `sv_course_grid`, `sv_testimonial`, `sv_alert`, `sv_divider`).
- **sv-feedback** — floating feedback widget (vanilla JS), star rating + categories, honeypot + rate limit, admin inbox with status workflow, admin email notification.
- **sv-backup** — scheduled/manual ZIP backups (incremental SQL dump + wp-content + manifest), retention pruning, download/delete, restore with pre-restore safety backup, WP-CLI `wp sv-backup run`.
- **sv-newsletter** — subscribers/campaigns/send-queue tables, double opt-in, unsubscribe tokens + List-Unsubscribe header, CSV import/export, campaign queue (50/batch cron), MailPoet importer.
- **sv-community-lite** — member directory, `/member/{username}/` profiles, activity feed + posting, profile edit shortcode, BuddyPress activity importer, legacy `/members/{name}/` → `/member/{name}/` 301 redirects.

All: namespaced classes, settings pages with sanitizers, nonces + capability checks, i18n-ready, no jQuery, uninstall cleanup, documented filters for extensibility.

## 3. Staging results (staging.skillzversity.com)

- Removed: entire Tutor stack, BuddyPress, Elementor/ElementsKit, MailPoet, FluentSMTP, AIOSEO, MonsterInsights, Site Kit, Loginizer, WPS Hide Login, Classic Editor, Hide Admin Bar, Easy Maintenance, UserFeedback, Duplicator, UpdraftPlus, WooCommerce PayPal Payments. **14 active plugins remain** (LMS + theme stack + 9 sv-* + WooCommerce + Paystack + WooPayments + Wordfence).
- Imports: MailPoet 1,111 subscribers; BuddyPress 699 activity rows.
- Verified: student journey (login via guard slug → dashboard → learn player → certificate SV-FWWGOD), paid journey (Woo order → auto-enroll), feedback AJAX submit, newsletter double opt-in subscribe, footer newsletter wired to sv-newsletter (theme handler now delegates to `Plugin::subscribe`), sv-backup full run (462 MB ZIP, 43,661 files), sitemap 200 (62 URLs), guard slug 200 / wp-login.php 404 / security headers present, member profiles 200.

### Speed proof (staging homepage, origin, uncached)

| Metric | Before overhaul | After |
|---|---|---|
| TTFB | ~0.70 s | **~0.53 s** |
| HTML size | 92 KB | **86 KB** |
| JS/CSS references | 12 | 11 |
| Autoloaded options | 318 KB / 710 | **194 KB / 547** |
| Active plugins | 15 (+24 inactive dirs) | **14 total** |
| Plugin disk footprint | ~500 MB of third-party plugins | **<1 MB custom + Woo/Wordfence** |

## 4. Staging polish fixes (Chris's live-review screenshots)

1. **Navigation** — old 15-item Tutor-era menu (incl. two Dashboard items) replaced with clean **Courses · About · Instructors · Contact**; right side keeps search, dark-mode toggle, Log in, orange "Start Learning" CTA. CSS: `flex-wrap:nowrap` + `white-space:nowrap` + tighter padding at 64–80 rem → single line at 1280–1440 px.
2. **Account menu / logout** — header now has an avatar+name dropdown (**My Dashboard · My Courses · Settings · Log out**) with JS toggle (outside-click/Esc close); Log out buttons added to the dashboard hero and LMS dashboard header. New **Settings** page (`/settings/`, profile-edit shortcode). Verified end-to-end: login → dashboard → logout → dashboard shows login prompt.
3. **Price bug root-caused** — WooCommerce `get_price_html()` embeds screen-reader text ("Original price was… Current price is…"); LMS badge stripped tags and printed that text raw, and the theme appended the regular price a second time → triple/garbled prices. Fixed everywhere: LMS `price_html()` now emits only current price + struck regular once; new `price_text()` for badges/REST; theme `svtheme_price_info()` uses `wc_price(current)` instead of `get_price_html()`; theme adds `.screen-reader-text` sr-only CSS so Woo cart/checkout sr spans stay hidden. Verified: course page "$20.00 ~~$100.00~~ Limited offer", cards "$145.00/$999.00" pairs, dashboard badges single clean prices, zero "Original price was" strings in rendered HTML.
4. **Categories** — capped at 2 + "+N more" on LMS cards, theme cards (chips), and course hero (e.g. "Business Analysis · Business Intelligence · +14 more").
5. **Level labels** — `level_label()` maps raw meta (`all_levels` → "All levels", beginner/intermediate/advanced/expert) in LMS cards, course page, theme cards/hero/includes, and REST API. Zero raw "All_levels" strings remain in rendered pages.
6. **Price-card layout** — sidebar narrowed to 21.5 rem at 1024–1280 px, grid children `min-width:0`, price amounts `nowrap` with smaller step at laptop widths.

## 5. Live rollout (skillzversity.com) — completed safely

Backup first: `/home/elajremo/recovery-2026-12-15-plugin-overhaul/` (DB 271 MB + wp-content tarball 3.2 GB + active-plugin list).

Applied to live (Tutor stack + Elementor intentionally untouched until LMS swap approval):
- Activated + verified: sv-essentials, sv-feedback, sv-backup, sv-analytics (GA4 firing once — previously double-tracked), sv-seo (AIOSEO meta migrated: 8 fields; clean home description set; sitemap 200/42 URLs; robots.txt line), sv-mailer (test mail delivered to info@, logged `sent`; final check OK), sv-guard (slug login 200, wp-login.php 404, admin login/logout verified end-to-end with temp admin, lost-password 200, security headers live), sv-newsletter (MailPoet import: 1,114 subscribers), sv-community-lite (BP import: 699 rows; `/members/` + `/activity/` converted to shortcode pages, legacy profile URLs 301 → `/member/{name}/`).
- Deactivated + **deleted**: AIOSEO, MonsterInsights, Site Kit, FluentSMTP, WPS Hide Login, Loginizer, MailPoet, BuddyPress, Classic Editor, Hide Admin Bar, Easy Maintenance, UserFeedback Lite, Duplicator, UpdraftPlus, WooCommerce PayPal Payments.
- Cleanup: 178 orphaned options deleted; autoload 342 KB → **251 KB** (539 options). Wordfence wflogs ownership fixed.
- Live active plugins: **21** (was 26): Elementor, ElementsKit, Tutor stack (7), WooPayments, Woo Paystack, Wordfence + 9 sv-*.
- Verification: home/courses/cart/members/activity/login-slug/sitemap 200; checkout 302 (normal); Tutor course page 200; mail test delivered.

### Live speed (homepage, origin)

| Metric | Before | After |
|---|---|---|
| TTFB | 2.1–2.6 s | **1.5–2.3 s** |
| HTML | 167 KB | **147 KB** |
| JS/CSS refs | 46 | 45 |

Live gains are modest because Tutor + Elementor still power live pages; the big jump lands with the LMS/theme swap (staging already runs at ~0.53 s TTFB).

### Incident note (fixed)
During deployment, an `rsync -a` of the sv-plugins directory overwrote `wp-content/plugins/` directory permissions (2770 root:nobody), making plugins unreadable to the PHP-FPM user (elajremo) — new plugins silently didn't load on the frontend while WP-CLI (root) saw them active. Fixed by restoring `elajremo:elajremo 755` on the plugins directory (staging + live) and normalizing sv-* perms (755/644). Future deploys use `--no-perms --no-owner --no-group`.

### Rollback (live)
1. Restore DB: `wp db import /home/elajremo/recovery-2026-12-15-plugin-overhaul/live-db-pre-overhaul.sql`
2. Restore files: extract `live-wp-content-pre-overhaul.tar.gz` over `wp-content/` + `wp-config.php` + `.htaccess`
3. `wp plugin activate` the list in `active-plugins-before.txt`; deactivate sv-* plugins.
Per-plugin rollback is also possible: every replaced plugin's settings/data remain in the DB (options cleanup removed only orphaned config; MailPoet/BP tables untouched), and plugin ZIPs can be reinstalled from wordpress.org.

## 6. Remaining Phase-2 items

- **Tutor → LMS live swap** (needs Chris's approval after staging review): freeze Tutor changes, re-run migration on live, activate skillzversity-theme + LMS, retire Elementor-built pages (Marketplace/Courses/About/Contact are rebuilt by the theme), redirect old Tutor URLs, delete Tutor + Elementor stacks. Checklist in Phase 1 report.
- Elementor content remnants on live until swap (pages listed in audit); staging has none (theme templates verified).
- BuddyPress deep features not replicated (friends, private messages, groups were inactive components — only activity/members were in use; sv-community-lite covers the used surface).
- sv-backup restore is DB+files with safety backup; test a full restore on staging before relying on it for live disaster recovery.
- Live AI test still needs Chris's free Gemini key (LMS AI Settings).
- Chris to change WP admin password (backdoor cleanup) + team admins theirs.
- Create live Settings page at swap time (staging has `/settings/`; live account menu arrives with the theme swap).

## Polish round 2 (2026-12-15, staging only)

### Course page blank main column — root-caused and fixed
The LMS plugin's `course_content_filter` replaced `the_content` with its full landing UI on single course pages, while the theme's `single-sv_course.php` also rendered its own hero/layout — the landing nested inside the theme page, its grid breaking the main column (blank left, duplicated cards right), and the `[sv_course enroll_only="1"]` shortcode ignored `enroll_only`, rendering a second full landing inside the hero price card. Fixes:
- Plugin: content filter now passes content through when the theme provides `single-sv_course.php` (filterable via `sv_lms_theme_owns_course_page`); `[sv_course enroll_only="1"]` renders only the CTA; new `[sv_enroll_button]` shortcode + shared `render_enroll_cta()`.
- Theme: curriculum helper now uses `SV_CPT::get_curriculum()` (plugin topics/items format) — Power BI course correctly shows 10 topics · 53 lessons (was "1 topics · 10 lessons"); lesson count via `SV_CPT::course_item_count()`; outcomes fall back to `_sv_what_you_learn`, then curriculum topics; instructor from `_sv_instructor_id`; pluralization fixed.
- Layout: main column = hero (breadcrumb, chips, title, meta, short description), What you'll learn, Curriculum (full-width accordion), About, Requirements, Instructor, Reviews; sidebar = ONE sticky enroll card (price pair + CTA + includes) above "At a glance"; hero keeps its price card; mobile gets a sticky bottom enroll bar (<64rem) so the CTA is always reachable. Reveal-on-scroll failsafe added (threshold 0 + 1.6s reveal-all) so tall sections can never stay hidden.
- Verified logged-out on 4 courses (paid, free/test, short-description, bootcamp): single H1, zero `sv-course-landing` duplication, description text present, clean price pairs, 3 CTA placements (hero/sidebar/mobile bar). Enrolled state verified (progress + "Go to course").

### Branded login
Split-layout auth experience matching the theme (navy brand panel with logo, headline, feature list, live learner/course stats; form card right; dark-mode aware via `prefers-color-scheme`; mobile collapses to top banner). Contextual headings for login/register/lost-password/reset. WP logo removed (h1 hidden, header URL/title branded). sv-guard hidden slug `/izuchrisa/` and lockouts untouched; `wp-login.php` still 404s. Verified end-to-end with the test student: login → dashboard (302), logout → homepage (302, session cleared), register + lost-password pages render branded.

### Logo fix
Wrong inline SVG mark replaced with Chris's real logo mark (overlapping blue circles + orange triangle) at `assets/img/logo-mark.png`. `svtheme_brand()` now always renders mark + theme-type wordmark (Skillz blue / versity ink, adapts to dark; white chip behind the mark on dark surfaces — dark header, footer, learn topbar, login panel). Legacy cropped lockup (`LOGO-PNG-1-1.webp`) no longer rendered; `custom_logo` mod and `site_icon` now point at the real mark (attachment 11321), so favicon, WooCommerce email header, and schema logo are correct. Certificate page shows the mark above the brand line. Verified: `logo-mark.png` present on home/courses/login/certificate, zero references to the old lockup or SVG.

### Verification notes
All key staging URLs return 200. No headless browser is available on the VM, so 1280px/390px verification was done via rendered HTML + CSS breakpoint analysis (course-hero-grid 64/80rem, course-layout 64rem, mobile bar <64rem, minmax(0,1fr) guards) rather than screenshots — a visual pass in Chris's browser is still recommended. Staging only; live untouched.

## Brand assets deployment (2026-12-15)

Chris's official logo files (exact wordmark font — overlapping blue circles + orange triangle mark with stacked "Skillz Versity" wordmark) deployed across staging. Prepared transparent assets in theme `assets/img/`: `logo-lockup-light.png` (1569×571, black wordmark for light surfaces), `logo-lockup-dark.png` (1295×472, white wordmark for dark surfaces), `logo-mark.png` (mark only), `favicon-512.png`, plus composed `og-default.jpg` (1200×630, dark lockup centered on navy gradient).

- **Header + mobile drawer:** full lockup image, light/dark swapped via `[data-theme=dark]` CSS (both variants in DOM, one displayed); 40px height desktop, 33px ≤560px, width auto, 220×80 attributes for retina crispness.
- **Footer:** dark lockup (46px) on navy.
- **Login/register/lost-password:** dark lockup (54px) on the navy brand panel; front-end auth template uses light lockup (56px). WP default logo already hidden.
- **Learn player topbar:** dark lockup (34px). Dashboard uses the standard header lockup.
- **Favicon/site icon:** `site_icon` = favicon-512 attachment (11322); `custom_logo` = lockup-light attachment (11323) for Woo emails/schema.
- **Certificates:** lockup-light at top (64px height), replacing site-icon + typeset brand text.
- **Social/OG:** sv-seo `default_og_image` = og-default.jpg; `org_logo` = lockup-light. Course pages keep featured-image OG (correct precedence).
- **Removed:** all typeset wordmark instances (`brand-skill`/`brand-versity` spans and CSS, login panel typeset name, certificate brand text) — zero references remain in rendered HTML. `logo-mark.png` helper retained only as a tight-space reserve; no template calls it now.
- **Verified:** home/courses/course/login/dashboard all 200 with lockup references, favicon link present, og:image correct; certificate SV-FWWGOD renders lockup-light. Staging only — live receives the same assets at LMS swap (theme/plugin files carry over; re-import media + set site_icon/custom_logo/sv-seo settings on live during swap).

## Social sign-in (sv-social-auth) — 2026-12-15

Chris asked for new users to sign up directly with their socials. Built a new custom plugin **`sv-social-auth`** (from scratch, no third-party code, no paid services) on staging. Source: `~/workspace/goals/skillzversity-custom-lms/src/sv-social-auth/`; deployed at `wp-content/plugins/sv-social-auth/` (main file + `includes/` provider classes + `assets/social-auth.css` + `uninstall.php`). **Credentials are intentionally empty** — buttons stay hidden until Chris pastes his Google/Facebook app credentials (steps below). Live receives the plugin at LMS swap; only the domain in the redirect URIs changes (they are derived from `home_url()`).

### What it does
- **Providers:** Google (OAuth 2.0 + OpenID Connect) and Facebook (OAuth 2.0) behind a `ProviderInterface`, so Apple/X can be added later via the `sv_social_providers` filter.
- **Buttons:** "Continue with Google" (official multicolour G, white button) and "Continue with Facebook" (brand blue, white f) with an "or continue with email" divider — on the branded login page, the register page, and the front-end `/login/` form. Inline SVG only, zero external requests. A provider's button renders **only when its credentials are saved and enabled** — no broken buttons for visitors. Shortcode `[sv_social_buttons]` places buttons anywhere.
- **Flow:** authorization-code + PKCE (S256) + state token bound to a browser cookie (login-CSRF defence) + OIDC nonce. Google ID tokens are verified locally (RS256 signature against Google's certs, issuer, audience, expiry, nonce). Facebook tokens are verified via `debug_token` (must be valid and belong to the app) before the profile is read.
- **Accounts:** known provider ID → sign in. Verified email matching an existing account → link + sign in. Unverified email match → refused with guidance (prevents takeover via an unverified provider email). New email → account created (site default role = subscriber/student), display name + names imported, provider photo imported to the media library as the avatar, email marked verified, welcome email with a "set your password" link sent, redirect to `/dashboard/` with a one-time welcome banner ("Start with a free course"). Provider IDs stored in user meta (`sv_social_google_id`, `sv_social_facebook_id`); no access tokens are stored.
- **Facebook email withheld:** the profile is parked for 15 minutes and the visitor lands on a branded "One last step" form to add an email. If that email already has an account, they must sign in with their password and connect from Settings (the typed email is unverified, so it is never auto-attached).
- **Security:** administrator accounts **cannot** use social sign-in (default; toggle exists but off) — a compromised Google/Facebook account can never take over the site. Callback + start endpoints are rate-limited per IP (10 callbacks / 20 starts per 5 min). Every event is logged to `wp_sv_social_log` (start, login, register, link, unlink, denials, errors; 90-day pruning) and successful social logins fire `wp_login`, so sv-guard records them too; if a guard lockout is active it is noted in the log (social login bypasses password lockout by design, since the provider already authenticated the user). Secrets are stored in options, never echoed back into the settings page (masked placeholder; blank keeps the saved secret; explicit "remove" checkbox).
- **Connected accounts:** the `/settings/` page now ends with a Connected accounts section (`[sv_social_accounts]` shortcode appended after `[sv_profile_edit]`): connect/disconnect per provider, "Connected since" dates. Disconnecting requires the account password; if a social account is the user's only sign-in method, they must set a password first (inline set-password form for social-only users). Admins see an explanatory notice instead of connect buttons.
- **Settings:** wp-admin → **Skillzversity LMS → Social Login**. Per-provider enable + credentials + status ("Configured — button is live" / "Not configured — button hidden"), exact redirect URIs with Copy buttons (staging + live variants), button-placement toggles, admin toggle, avatar toggles, new-user role, post-login redirect, welcome-email toggle, and the last 20 log events.

### Chris's setup steps (free, ~10 minutes)
**Google:**
1. Go to console.cloud.google.com → create/select a project (e.g. "Skillzversity").
2. APIs & Services → OAuth consent screen: External, app name "Skillzversity", support email info@skillzversity.com; add scopes `openid`, `email`, `profile`; publish the app (or add test users while in Testing).
3. APIs & Services → Credentials → Create credentials → OAuth client ID → Web application.
4. Under "Authorized redirect URIs" add:
   - `https://staging.skillzversity.com/?sv_social=google`
   - `https://skillzversity.com/?sv_social=google` (for live, add now or at swap)
5. Copy the Client ID + Client secret into wp-admin → Skillzversity LMS → Social Login → Google → Save. The Google button appears immediately.

**Facebook:**
1. Go to developers.facebook.com → My Apps → Create App (type: Consumer / "Authenticate and request data from users with Facebook Login").
2. Add the "Facebook Login" product → Settings: turn on Client OAuth Login + Web OAuth Login.
3. Under "Valid OAuth Redirect URIs" add:
   - `https://staging.skillzversity.com/?sv_social=facebook`
   - `https://skillzversity.com/?sv_social=facebook` (for live)
4. App settings → Basic: copy App ID + App secret into wp-admin → Skillzversity LMS → Social Login → Facebook → Save.
5. For the public: complete App Review for `email` + `public_profile` (usually automatic/basic) and switch the app to Live mode; add a Privacy Policy URL (https://skillzversity.com/privacy-policy/) and data-deletion instructions URL. Until the app is Live, only app admins/testers can sign in.

**At live swap:** install the plugin on live, paste the same credentials, confirm the live redirect URIs above are registered in both consoles. Nothing else changes.

### Verification (staging, 2026-12-15)
- PHP lint clean on all files; plugin activates clean; log table created; zero sv-social-auth errors in debug.log.
- No credentials → zero social buttons on login/register/front-end; start URL returns the friendly "not available" message. Dummy Google credentials → Google button only; dummy Facebook credentials → both buttons; start redirects carry correct client_id, redirect_uri, scope, state, nonce and PKCE S256 challenge for both providers.
- Callback defences: bogus state / missing state cookie → friendly "link expired" message; `access_denied` → "Sign-in was cancelled"; full Facebook callback with valid state+cookie reached Graph, token exchange failed for the dummy app, logged `profile_failed`, friendly redirect. Error messages render on both the branded wp-login page (via `login_message` — WP only applies `login_errors` when core errors exist) and the front-end `/login/` form.
- Google ID-token verification unit-tested with a locally generated RSA keypair: valid token accepted; tampered payload, wrong audience and wrong nonce all rejected.
- Account logic (WP-CLI scenario tests, all passed): new verified profile → account created (subscriber, provider linked, email verified, welcome pending); repeat sign-in → same account, no duplicate; verified email match → linked to existing student; unverified email match → denied, no link; administrator email match → denied (`login_denied_admin`); no-email profile → completion form → account created with email unverified; link mode from Settings → linked; link conflict (provider ID owned by another user) → denied; avatar sideloaded and served locally via `pre_get_avatar_data`; unlink with wrong password → denied; set-password → `password_set=1`; unlink with correct password → removed; last-method unlink without a password → refused until password set.
- HTTP end-to-end: password login unaffected (test student → dashboard); `/settings/` shows Connected accounts with correct states and password-confirmed Disconnect; welcome banner shows once after social sign-up then disappears; completion page renders the branded form; wp-admin Social Login page renders (submenu registered at `admin_menu` priority 20 so the LMS parent menu exists), secrets masked (dummy secret absent from HTML), save via options.php works (blank secret keeps saved value), redirect URIs shown for staging + live.
- Cleanup: all test users, the temporary admin, test avatar and dummy credentials removed; settings reset to defaults (empty credentials); log truncated; transients cleared; test student's original password restored. Final state: login/home/courses/register 200, no buttons until Chris adds credentials, password login verified working.

## Dashboard duplication + Buy-logout fix + polish patch (2026-12-15, staging)

**Buy bug root cause:** WooCommerce cart/checkout page IDs on staging were stale live-clone values (47/48 — posts do not exist on staging; real pages are cart=12, checkout=13). `wc_get_cart_url()` therefore fell back to the homepage, so every Buy button linked to `https://staging.skillzversity.com?add-to-cart=<id>`: the item was added but the buyer landed on the homepage with no cart/checkout path (and on mobile, with the account menu hidden in the header bar, it read as "logged out"). Cart/checkout pages 12/13 also had empty content (no Woo shortcodes). Fixes: `woocommerce_cart_page_id=12`, `woocommerce_checkout_page_id=13`, `woocommerce_cart_redirect_after_add=yes`; `[woocommerce_cart]` / `[woocommerce_checkout]` restored to pages 12/13; `SV_WooCommerce::buy_url()` hardened to only use the cart URL when the cart page ID resolves to a published page (falls back to the product add-to-cart URL otherwise). Verified with the test student: course → Buy → 302 to /cart/ with item → checkout → test order #11332 (COD enabled temporarily for the test, disabled after; order total $180.00, status processing) → auto-enrolled in Power BI course, session intact throughout, course page shows "Go to course". Free path also verified: AJAX enroll on the test course succeeded for a temp user (temp user + enrollment removed after; test course re-drafted). Note for live swap: re-check Woo page IDs on live after migration (same stale-ID trap).

**Dashboard duplication:** theme hero kept as the single header (breadcrumb, "My learning", "Welcome back, {first name}", subtitle); hero Settings/Log out pills removed. LMS `[sv_dashboard]` gained a `show_header` attribute — the theme passes `show_header="0"`, so the plugin greeting + its Settings/Log out buttons no longer render under the hero (default `show_header="1"` preserves standalone embeds). Account actions now live only in account placement: desktop header avatar dropdown (enhanced with name/email header) and a new mobile-drawer account section (avatar, name, email, My Dashboard, My Courses, Settings, Log out); drawer-foot duplicates removed. Dashboard body: stat cards (Enrolled / In progress / Completed / Certificates, computed from enrollments + `SV_Progress::course_percent`), "My courses" as H2, designed empty state (dashed card, "You are not enrolled in any courses yet." + orange Browse courses CTA). Verified logged-in HTML: exactly one "Welcome back", zero Log out/Settings in hero or dashboard body (Log out appears only in dropdown + drawer markup), stats correct before/after test purchase (2→3 enrolled), empty state + zeroed stats for a fresh user, Settings 200, logout 302 → home → dashboard shows login prompt. Light/dark both covered via theme/LMS CSS variables (dark logout accents included).

**Polish patch (staging-polish-patch-2026-12-15.md) applied onto current staging files** (patch source predated the brand deployment, so hunks were merged, not wholesale-copied): (1) course-card category chips wrapped in flex `.thumb-chips` — no more overlap; (2) breadcrumb archive title fixed (`post_type_archive_title` / tag-stripped) — renders "Home / Courses"; (3) "SV Test Course — AI Basics" (11286) drafted, absent from homepage + catalogue; (4) Bootcamp lesson count checked against Tutor source: Tutor course 9409 has exactly 1 topic / 1 lesson ("2026 Data Analytics Bootcamp"), matching the migrated curriculum (1 item) — count is faithful, left unchanged; flagged as a content question for Chris (certificate-access product with a single forum lesson). All changed PHP files lint-clean; staging cache flushed; backups in `/home/elajremo/recovery-2026-12-15-dashboard-fix/`; edited sources synced back to `src/`.

### Bootcamp decision (2026-12-15 03:17 NST)
Chris confirmed: leave the Bootcamp course as is — it is a certificate-access product; the single-lesson count is correct.

## Phase 2 — Tutor LMS Pro parity build (2026-12-15)

Chris's instruction: "Add all these features on the tutor LMS pro to my skillzversity LMS and still keep the site super fast." Built in three workstreams into `skillzversity-lms/includes/phase2/` (21 files), wired via plugin loader; temporary mu-plugin loaders retired. Sources synced to `src/skillzversity-lms-phase2/`.

### Checkout logo bug (fixed in this pass)
Chris's screenshot: header lockup rendered enormous on checkout. Root cause: lockup sizing rules existed but had no `!important`/max-width guard and the browser held a pre-brand-deploy stylesheet, so the lockup rendered at natural size. Fix: global brand constraints (`height`/`max-height`/`max-width`/`object-fit:contain`, `!important`) across header/drawer/footer/login/learn contexts, stylesheet cache-busted via filemtime; checkout/cart/my-account given compact hero + dark-mode-safe Woo form/order-summary styling. Verified: new CSS serving, checkout/cart/my-account/course pages 200 with brand markup.

### Features delivered
- **Commerce/Admin:** Categories+Tags admin (tags taxonomy new), Orders admin (Woo + imported Tutor orders), Coupons (Woo engine), Students admin + detail, Enrollment manager (manual/bulk CSV/unenroll/caps/waitlist), Subscriptions (fixed-duration passes, Woo-linked, expiry enforcement + reminders), Bundles (CPT + product, buy→all courses).
- **Learning:** Announcements (+batched email), Assignments (submit/grade, pass completes lesson), Quiz Attempts admin (filters, manual grading, reset), per-lesson Q&A (threaded, resolve, moderation), Drip (days/date/course-interval), Reviews (completed-course eligibility, moderation, cached aggregate), Live sessions (Meet/Zoom/Classroom links, Join window, reminders).
- **Insights/Instructors:** Reports (SVG charts, CSV, transient-cached), Gradebook (+CSV), Instructor applications/approval/profiles, commission earnings ledger, Withdraw Requests (manual payout tracking), Tools (course JSON import/export, enrollment CSV, system status, cache flush, orphan cleanup), Addons registry + toggles, Phase 2 Settings, branded email notifications, pure-PHP PDF certificates.

### History migration (guardrails §3) — live inventory was far larger than the menu badge suggested
Live Tutor (read-only): **445 orders** (323 completed, $15,811.59), 1 coupon, 0 subscriptions, 6 bundles, 5 quiz attempts, 320 lesson-discussion comments, 23 reviews, 26 assignments, 2,757 earning rows, 1 withdrawal. Migrated to staging idempotently: **407/407 non-trash orders** as real Woo orders (HPOS meta `_sv_tutor_order_id`; reconciliation exact $15,811.59), coupon with usage preserved, 6 bundles, 5 attempts (full answers), 320 Q&A threads, 23 reviews (pending, as on live), 26 assignments + 1 submission, earnings opening balances (**parity exact: user 1 withdrawable 225.00, user 4239 45,515.00**), 1 paid withdrawal. Acceptance spot-check: Tutor order 444 (Susan Opara, $49.99, 2026-09-02) = Woo #11703 identical. 38 trash orders excluded by design (Chris can request them as cancelled history). The 1 announcement was skipped (its course is trashed on live).

### Speed budget (guardrails §4)
Baseline: TTFB ~0.53s, HTML ~86KB, autoload 194KB. After Phase 2 (integrated, coordinator-measured): homepage TTFB median **~0.58s** (within ~10%), HTML unchanged (zero new frontend assets off feature pages), autoload **195.7KB** (no material growth), course page 0.58s. Admin assets only on LMS screens; reports/gradebook indexed + transient-cached; CSV streamed.

### Feature matrix (guardrails §6)
| Tutor feature | Phase 1 state | Phase 2 target | Data to carry | Verified by |
|---|---|---|---|---|
| Categories / Tags | Categories only | Polished admin + tags + course-edit assign | Existing terms | Term create/assign test |
| Orders | Woo on staging, no admin | Orders admin incl. Tutor history | 445 orders → 407 imported | Order 444 spot-check; $15,811.59 reconciles |
| Subscriptions | — | Fixed-duration passes + expiry | 0 live subs | Subscribe/expire/extend tests |
| Coupons | — | Coupon admin (Woo engine) | 1 coupon + 2 usages | 25% coupon math; usage preserved |
| Students / Enrollment | Manual enroll | Students admin, bulk CSV, caps/waitlist | Enrollments intact (854) | Bulk 1/1/1/1; waitlist promote |
| Announcements | — | Per-course + batched email | 1 (course trashed, skipped) | REST visibility + email batch |
| Assignments | — | Submit + grade queue | 26 + 1 submission migrated | Pass completes lesson |
| Quiz Attempts / Gradebook | Attempts + grading | Attempts admin + gradebook/CSV | 5 attempts migrated | Manual grade/reset; counts reconcile |
| Q&A | — | Per-lesson threads | 320 comments migrated | Ask/reply/resolve; live thread identical |
| Reports | — | SVG charts + CSV | Derived | Aggregates reconcile; CSVs download |
| Instructors / Withdraw | Role exists | Commissions + withdrawals | Balances exact (225.00 / 45,515.00) | Withdraw→approve→paid dry-run |
| Zoom / Meet / Classroom | — | Scheduled link sessions + Join | — | Join-window state test |
| Tools / Settings | Migration + settings | Import/export, status, addons | — | 53/53-item round-trip; test restore proven |
| Bundles | Enrollments expanded | Bundle products | 6 bundles | Buy bundle → all courses |
| Reviews, drip, PDF certs | HTML certs | Reviews + drip + PDF | 23 reviews migrated | Approve→average; drip lock HTTP; PDF GS-valid |

### Live-swap checklist additions (guardrails §5)
1. Freeze Tutor; full backup; **test-restore proven on staging** (sv-backup archive restored to scratch tables and verified; full in-place restore deliberately not run over staging).
2. Install LMS on live; run history migrations (idempotent; read live Tutor tables directly); verify counts (407 non-trash orders, $15,811.59, balances 225.00/45,515.00, attempts 5).
3. Activate WooCommerce; **set cart/checkout page IDs from actual live pages** (stale-ID trap); restore shortcode content if empty.
4. Paystack in Woo (test mode first); test order end-to-end (Buy→cart→checkout→paid→auto-enrolled→Go to course) **before** disabling Tutor native checkout (live monetizes via Tutor native Paystack today).
5. Verify player/quiz/assignment/Q&A with a real student; moderate the 23 pending reviews.
6. Wordfence WAF optimization: Chris's call (now vs pre-swap) — listed in Tools checklist, not performed.
7. Retire Tutor stack; keep rollback backup until first real sale on the new path.
8. Confirm Woo currency at swap (Tutor orders carry no currency field; amounts suggest USD pricing).
9. Paste Google/Facebook social-login keys into live settings (redirect URIs already registered); repeat brand media import (site_icon/custom_logo/OG).

### Test summary
Workstream suites: A 55 checks, B 64 checks, C full-scope evidence — all passing. Coordinator integration: all 14 Phase 2 classes load via plugin loader (mu-loaders removed), homepage/course/login 200, social buttons intact, 407 imported orders in HPOS, 854 enrollments, 68 certificates, no fatals. Test artifacts cleaned (test course/coupon/plan/bundle trashed); imported history retained.

### Open items for Chris
- Wordfence WAF optimization timing (live).
- 38 trash Tutor orders: import as cancelled history or leave excluded?
- Woo currency confirmation at swap (USD vs CAD display).
- Manual instructor payouts confirmed as tracking-only (no money movement).
- Gemini key still needed for live AI; WP admin password changes still owed.

---

## Settings rebuild — Tutor-style unified Settings (2026-12-15)

Chris asked for the LMS settings page to "render like this page" (Tutor LMS settings on live) and to "study the entire section before rebuilding." Study brief: `tutor-settings-study-brief.md`. The rebuild replaces the scattered settings screens (LMS Settings, AI Settings, Social Login, Phase 2 Settings) with one Tutor-chrome Settings experience at **wp-admin → Skillzversity LMS → Settings** (`admin.php?page=sv-settings`). Old URLs redirect to the matching tab (AI → Advanced/AI Studio, Social → Authentication, Phase 2 → General).

### Chrome (matched to Tutor, branded Skillzversity navy/blue/orange)
Sticky white header with "Settings", centred settings search (Alt+S; filters + highlights across all tabs), global **Save Changes** disabled until dirty, single AJAX save. Left nav (~300px, sticky): General, Course, Monetization (+ Subscriptions, Payment Methods, Taxes, Checkout), Design, Advanced, Gradebook, Email, Notifications, Authentication, Certificate, License — active = white pill, brand-blue icon/text, inline SVG icons. Content: per-tab **Reset to Default** (confirm dialog; License excluded), subsection headings over white cards (8px radius, hairline borders), label+description left / control right rows, pill toggles, visual radios, color presets + well/hex pairs, sortable Page Features pills with eye toggles, builder matrix, grade-scale editor, notification matrix, certificate template gallery with live previews.

### Storage & safety
One versioned option `sv_lms_settings` with a 187-field schema registry (defaults + sanitizers). Migration from legacy options (`sv_ai_*`, `sv_p2_*`, `sv_social_settings`, `sv_mailer_settings`, `sv_addons`, `sv_certificate_brand`, Woo options) preserved all values including social secrets (never printed); legacy options are kept in sync on save so older readers keep working. Secrets and social credential IDs are blank=keep and are never wiped by saves or resets. Nonces + `manage_options` on save/reset; partial saves never reset unposted keys. **Diff storage:** only non-default values persist, keeping the autoloaded option at ~2.1KB.

### Tab/field mapping vs Tutor (all controls functional)
- **General:** dashboard/terms/privacy page selects, marketplace toggle (hides instructor selling + blocks applications/creation), instructor publish + review workflow (publish blocked or forced to pending with admin approve/reject), become-instructor text/form, featured instructors, pagination.
- **Course:** visibility (listings), content access, summary, spotlight player, auto-complete (off = manual Complete button), completion process Flexible/Strict (strict locks out-of-order items + redirects), retake (wipes progress + certificate), attachment open mode, enrollment expiration, gifting (checkout gift fields enroll the recipient), lesson editor toggle, video completion % gate (HTML5/YouTube/Vimeo tracking), auto-load next, lesson comments; quiz attempt limits (global + per-quiz override), timer + time-expires behavior, stepped mode with previous button, answer reveal time, hide details, final grade calc (highest/average/first/last) feeding the gradebook; assignment final grade calc; video sources + player toggles.
- **Monetization:** WooCommerce engine (shown as the engine), paywall (guests blocked from prices/cart), display price, currency + formatting synced to Woo, revenue sharing driving commission ledger, platform fees (percent/fixed deducted in earnings with `fee_amount` recorded), withdraw minimum + methods enforced in requests, invoice prefix/company rendered on order emails + My Account.
- **Subscriptions:** membership plans list + New Plan (Phase 2 CRUD), pricing page, cancel-anytime (student cancel added; blocked when off), early renewal (re-buy blocked when off), membership-only mode (paid courses become "Included with membership"), free plans skip payment (instant claim + zero-total auto-complete).
- **Payment Methods:** real gateway cards only — Paystack (keys/test mode/webhook URL + copy), WooPayments/Stripe (enable/test mode/account status), Offline Payment (BACS instructions). PayPal/Razorpay/Mollie shown as not-installed note (no dead UI). Secrets write to Woo gateway options, masked, never rendered back.
- **Taxes:** Woo tax classes/rates list + Add/Delete via AJAX, tax-inclusive pricing toggle synced.
- **Checkout:** checkout/success/failure pages (success/failure redirects enforced), guest checkout, require phone (classic checkout), order notes, coupons — all synced to Woo options.
- **Design:** course layout Classic/Modern/Minimal (real theme variants), sidebar right/left/none, Page Features order + visibility honored by the theme, thumbnail/instructor toggles, color presets + 9 color wells driving CSS variables (`--sv-*` + theme vars), dark-mode default, font stack, base size, radius.
- **Advanced:** builder field matrix (Admin/Instructor columns gate builder fields + saves), reviews/Q&A/announcements toggles enforced, base permalinks (course/lesson/quiz slugs with rewrite flush), marketplace search/filter + per-page, content protection (right-click/copy block + email watermark on player), **AI Studio** absorbing AI Settings (enable, provider, masked key, model, feature toggles; Gemini free tier default).
- **Gradebook:** enable (removes menu + blocks export/student view when off), show to students (`[sv_my_grades]` + dashboard section), passing %, editable A–F grade scale used for letters/Pass-Fail in admin table, CSV, and student view.
- **Email:** from name/email via sv-mailer, header/footer editors applied to all LMS mail, manual compose (audiences: students/instructors/admins/specific), ~16 per-event toggles wired to real events (enrollment, completion, quiz, assignment, Q&A, certificate, order, subscription, announcement, instructor + admin events), cron batch interval/size for queued mail.
- **Notifications:** on-site notification centre implemented (table, bell, dashboard section, AJAX read state; transient-cached unread count). Push column shown disabled "Coming soon" — no push infrastructure exists, not faked.
- **Authentication:** registration toggles, auto-approve instructors, login/registration pages, redirect after login, **Social Login** absorbing sv-social-auth (Google/Facebook toggles + masked credentials, values preserved), password policy (min length + strong, enforced on registration/reset/profile) + optional expiry, **email-code 2FA** implemented end-to-end (hashed codes, 10-min expiry, 5 attempts, 12h trusted device); authenticator-app method falls back to email with a notice.
- **Certificate:** gallery with 4 templates (classic/modern/minimal/elegant) + live previews; template recorded per issued certificate; settings for enable, verification (off = 404 + disabled shortcodes), verification page + `[sv_certificate_verify]`, QR codes via a from-scratch pure-PHP QR encoder (verified by independent decode), signature image/name/title, logo toggle — all applied to web + PDF certificates.
- **License:** status card — "Skillzversity LMS — built for you, no licence needed" with version/build info. No fake licence system.

### Adapted/dropped Tutor fields (with reasons)
- Tutor's PayPal/Razorpay/Mollie gateway cards → not-installed note (gateways absent; showing dead cards would mislead).
- Tutor "Push" notifications → disabled "Coming soon" (no push infra).
- Authenticator-app 2FA → email-code 2FA implemented; authenticator falls back to email with notice.
- Tutor License activation → replaced with an honest built-for-you status card.
- Course visibility hides listings only; direct course URLs show the enroll page (documented behavior).
- Require-phone applies to classic checkout (Woo Blocks ignores the filter).
- Retake deletes the earned certificate (fresh one on re-completion).

### Speed gate (Chris: "ensure that speed isn't compromised")
- Settings CSS/JS load **only** on the settings screen (verified absent from home/course HTML).
- Design CSS variables emit as one small inline block **only when values differ from defaults** (verified: absent at defaults; `--sv-blue`/`--blue` appear when primary changes).
- Settings read from the single autoloaded option with a static cache; settings core runs **zero** `$wpdb` queries on the frontend; bell unread count is transient-cached (60s).
- **TTFB (origin, median of 5): homepage 0.580s, course page 0.595s** — within 10% of the ~0.58s pre-build baseline (gate ≤0.638s).
- **Autoload:** `sv_lms_settings` = 2,118 bytes (diff storage) — build-attributable growth ≈2.1KB, under the 5KB gate. Total autoload 203.6KB vs 195.7KB pre-build (+7.9KB) is rewrite_rules (32.6KB, incl. new quiz-base rules) + transient variance (68.4KB volatile), not settings storage.
- Query counts (reference): homepage 124, course 221 (no per-request settings queries added).

### Verification
All 15 tabs render HTTP 200 with zero fatals; AJAX save round-trips per tab (change → save → reload → persists); enforcement spot-checks passed over HTTP + CLI: strict completion locks, marketplace off hides selling, Q&A off, sidebar-left + color change reflect on course page, grade scale/passing reflect in gradebook, Facebook social login button + flow intact after migration, email toggle off suppresses the event. Child workstream suites: commerce 71 checks, email/cert/gradebook 90+ checks (incl. QR decode verification), enforcement full matrix incl. live 2FA HTTP flow. Full PHP lint sweep clean; plugin active; test data cleaned; settings restored to intended defaults (gradebook/cert verification/logo/cron on, video sources all on).

### Incidents during the build (fixed)
1. A mid-edit deploy with a parse error fataled plugin load and WP auto-deactivated the LMS — fixed within minutes; lint-before-replace adopted for all deploys.
2. An rsync as root left `skillzversity-lms.php` root-owned 640 — web PHP couldn't read it (admin 404s) while CLI could. Fixed ownership; deploys now use `--no-perms --no-owner --no-group` + chown/chmod + HTTP verification.
3. Early partial-save test payloads wiped social client IDs/toggles — Facebook App ID + toggles restored, blank=keep guard added for credential IDs, sanitize hardened so partial saves never reset unposted keys, hidden-input fallbacks added so UI toggles/multi-selects always post. **Google Client ID still needs a 1-minute re-paste by Chris** (Google Cloud → Credentials → "Skillzversity Web" → copy Client ID into Settings → Authentication; the secret is intact).

### Sources
Synced to `src/skillzversity-lms-settings/` (plugin + theme, 47 PHP files). New files: `includes/settings/` (core, render, enforcement, commerce, email, cert, notifications-center, 2fa, qr) + player assets.

---

## Tutor LMS Pro Admin Replica (2026-12-15, staging)

Chris's instruction: study Tutor segment-by-segment, then "create the most exact replica" — with speed as a hard gate ("ensure that speed isn't compromised"). Built inside the existing skillzversity-lms plugin on staging only, in Skillzversity brand (navy/blue/orange), every screen wired to real Phase 1+2 data. Menu matches Tutor order exactly: Courses, Categories, Tags, Orders (live count badge), Subscriptions, Coupons, Students, Announcements, Assignments, Quiz Attempts, Q&A, Enrollment, Reports, Gradebook, Instructors, Withdraw Requests, Google Classroom, Zoom, Google Meet, Addons, Tools, Settings (the unified Settings rebuild), What's New. Old Phase 2 admin URLs redirect to the replica screens.

### Replica matrix

| # | Tutor segment | Replica status | Notes |
|---|---|---|---|
| 1 | Courses list | ✅ Exact | Thumbnails, Topic/Lesson/Quiz/Assignment meta, bundle purple label, inline status dropdown, View + kebab (Edit/Duplicate), New Course/New Bundle, counted filters (type/status/category/date), bulk Publish/Pending/Draft/Trash, server-side 20/page |
| 1b | Course Builder | ✅ Exact | Full-screen 3-step wizard (Basics/Curriculum/Additional), Generate with AI (Gemini features), preview, Publish split-button, Exit; Basics incl. Options tabs (General/Content Drip/Enrollment), Visibility/Schedule, Featured Image dropzone, Intro Video, Pricing + Purchase Options, Categories tree + Add, Tags tokens, Author/Instructors; Curriculum drag-drop (pointer + keyboard), inline topic edit, Lesson/Quiz/Assignment/Live editors, Import Quiz (JSON, Tutor keys mapped); Additional: Overview fields, Certificate picker, Prerequisites, Attachments, Schedule Live Class |
| 1c | Quiz engine | ✅ Extended | All 8 Tutor types live in engine + player + grading: True/False, Multiple Choice (single/multiple, partial credit), Short Answer (accepted answers), Open Ended/Essay (manual), Fill in the Blanks (per-blank), Matching, Image Answering, Ordering. Settings: layout, feedback modes, hide question number, max questions subset, shuffle, char limits, time/attempt limits, pass % |
| 2–3 | Categories / Tags | ✅ Exact | WP-taxonomy screens restyled: add form left, table right, hierarchy indent + category thumbnail, Quick Edit inline, Edit screen, counts link to filtered Courses |
| 4 | Orders | ✅ Exact | List (ID/Name/Date/Method/Payment Status/Status/Total/Edit/Invoice, counted filters, bulk Trash) + detail (summary/student/payment/notes/method cards, activity timeline + comment, Cancel with access-safe unenroll, Refund via Woo, Invoice view/print). 412 LMS orders, HPOS-optimized single query |
| 5 | Subscriptions | ✅ Exact | Over Phase 2 passes: ID/Student/Plan/Start/End/Status, bulk Pending/Cancel/Active/Hold with access enforcement, manual grant modal |
| 6 | Coupons | ✅ Exact | List + editor with live preview ticket, Method Code/Automatic (automatic auto-applies at cart), 6 Applies-To scopes, Add Items modal, usage/minimum/validity. Chris's `sv-efsigwgm` preserved |
| 7 | Students | ✅ Exact | Verified badge, Course Taken, Clear Sessions, Details → Reports student profile, bulk delete removes user + LMS data |
| 8 | Announcements | ✅ Exact | Header panel, expandable details, create modal (course target, Title, Summary, push → on-site notification + batched email), broadcast (all courses) surfaced in player/dashboard |
| 9 | Assignments | ✅ Exact | Review list (Pass/Fail/Pending), review screen with secure download, points, pass/fail, feedback, re-grade |
| 10 | Quiz Attempts | ✅ Exact | List + review: summary table, Quiz Overview with Mark correct/incorrect (recomputes score/pass/progress), Instructor Feedback |
| 11 | Q&A | ✅ Exact | Read/Unread/Important/Archived/Resolved states, thread view, reply + moderation, notifications |
| 12 | Enrollment | ✅ Exact | Counted filters, approve/cancel (pending/cancelled deny access), Tutor manual-enrol wizard (course picker → summary + Payment Status → student picker/CSV → Enroll Now), bundles expand, unpaid → Pending |
| 13 | Reports | ✅ Exact | Tabs Overview/Subscriptions/Courses/Reviews/Sales/Students, stat cards, SVG earning graph with metric toggles + date-range, transient-cached series, course detail, review moderation syncs ratings, student detail (8 stat cards, Reset Progress, toggleable completion) |
| 14 | Gradebook | ✅ Exact | Overview (students × grades, points-weighted finals, highest/average/first/last modes) + Grade Settings (bands CRUD, Import Sample Grade Data, CSV export); bands single-sourced with Settings grade scale |
| 15 | Instructors | ✅ Exact | Account Summary (Earnings/Withdrawal/Balance), Commission (Default/Percent/Fixed — fixed applied to ledger), inline status Pending/Approved/Blocked, Add/Edit modals (profile, commission, bio, images, password on create) |
| 16 | Withdraw Requests | ✅ Exact | Masked details click-to-view, approve/reject/mark-paid with balance-safe accounting (no double-deduct), notifications |
| 17 | Google Classroom | ✅ Built | JSON credential dropzone, real Google token exchange verified, connected card, per-course Classroom links, Sync courses mapping. Needs Chris's real service-account JSON to go live |
| 18 | Zoom | ✅ Built | Set API / Settings / Help tabs; real token test against zoom.us verified; "Create a Zoom Meeting" in builder creates via API when credentials saved, else link flow. Needs Chris's Zoom S2S credentials to go live |
| 19 | Google Meet | ✅ Built | Set API (JSON upload, Redirect URI + Copy, Save & Connect) / Settings / Help; OAuth flow implemented. Needs Chris's Google OAuth client to go live |
| 20 | Addons | ✅ Exact | Search + Active/Available cards, 23 internal modules with real toggles (plugin-backed where a real sv-* plugin exists; WooCommerce locked Required). WPForms Lite omitted (not installed) rather than faked |
| 21 | Tools | ✅ Exact | Status (system info), Import/Export (course/settings JSON-ZIP), Pages (create/regenerate required pages), Rest API (keys hashed, shown once, read/write permission gate enforced), Settings Log (audit trail) |
| 22 | What's New | ✅ Ours | Skillzversity LMS v2.0.0 changelog from our build reports, Tutor-style layout |
| + | Frontend parity | ✅ | Prerequisites gate + CTA, intro video, gifting (checkout → recipient enrolled), purchase options incl. membership-only, spotlight mode, `[sv_calendar]`, target audience/materials/duration sections |
| + | Settings | ↪ Parallel build | Unified Settings rebuild (separate agent) sits in the Tutor menu position; replica shares its design tokens, grade scale, and notifications center |

### Speed gate (Chris: "ensure that speed isn't compromised") — PASS

Origin-side, median of 5, same method before/after (`curl --resolve …:104.207.66.94`):

| Surface | Before | After | Verdict |
|---|---|---|---|
| Homepage TTFB | 0.594s | 0.608s (+2.4%) | ✅ within 10% |
| Homepage HTML | 82,061 B | 77,885 B | ✅ smaller |
| Courses archive TTFB | 0.547s | 0.556s (+1.6%) | ✅ |
| Course page TTFB | 0.553s | 0.579s (+4.7%) | ✅ |
| Course page HTML | 63,883 B | 65,609 B (+2.7%) | ✅ parity sections only |
| Autoloaded options | 209,852 B | 203,940 B | ✅ shrank ~5.9KB |
| Frontend assets on homepage | — | zero replica assets | ✅ verified by curl |
| Admin renders (warm) | — | Courses 16ms, Orders 20ms, Reports 14ms, Gradebook 40ms, builder load ≤27ms (78-item course) | ✅ |

How: admin assets enqueue only on their screens, builder assets only on the builder, frontend parity assets only on course/player pages; lists paginate server-side 20/page with single COUNT + batched lookups (no N+1); reports use indexed queries + 10-minute transients; credentials/API keys stored non-autoloaded, encrypted/hashed.

### Verification

Integration suite (all green): all 20 replica screens render with real staging data; full builder flow — draft course → topic/lesson/quiz with all 8 question types → enroll → submit → every type graded correctly (essay pending manual) → coupon applies in cart; reports reconcile with DB counts; manual enrol, instructor approve → earnings → withdraw approve/reject/mark-paid, subscription hold/reactivate, review moderation, gradebook weighting all asserted in DB. 200+ assertions across segment suites. JS-heavy interactions (builder drag-drop, coupon preview, modals, media picker) were verified at the AJAX/DOM-contract level; a live-browser click-through is the remaining check before Chris's review.

### Decisions applied on staging (reversible, logged in Settings Log)

Coupons, Q&A, Announcements, and Gradebook were enabled in Settings (they were off, which would have shown Chris disabled notices on screens he commissioned; his coupon `sv-efsigwgm` already existed). WooCommerce coupons synced on. Turn any off in Settings if not wanted.

### Known gaps / next steps

- Live-browser click-through of builder/modals/preview/media picker (parent to arrange).
- Zoom/Meet/Classroom meeting creation + Meet OAuth callback implemented against real APIs; live test needs Chris's credentials.
- AI generation in builder wired to Gemini features; live test needs Chris's free Gemini key.
- Relative assignment deadlines stored; per-enrollment deadline computation not yet enforced (fixed due dates enforced).
- Topic duplicate copies structure, not items (Tutor duplicates items too) — small follow-up.
- `[sv_calendar]` + live-session links cover Calendar; no membership-plans shortcode yet (Pricing page uses `[sv_bundles]`).
- Student frontend grade average is unweighted (Phase 2) vs admin gradebook points-weighted — align at swap prep.
- No frontend payout-details form writes `_sv_payout_details` yet (withdrawals read it + legacy Tutor meta).

### Sources

Synced to `src/skillzversity-lms-replica/` (13 replica classes + assets + coordinator-patched core files: class-sv-cpt/enrollment/quiz/rest + settings letter_grade fractional-gap fix). Staging == mirror verified by rsync dry-run.

### Courses archive empty fix (2026-12-15)
Root cause: `course_visibility`, `enable_course_search`, and `enable_course_filter` were stored as 0 in staging `sv_lms_settings` (schema defaults are 1; left off from settings-build enforcement spot-checks). With Course Visibility off, `SV_Settings_Enforcement::catalogue_queries()` restricts the archive/search main query to `visible_course_ids()` — anonymous visitors get `post__in=[0]`, so /courses/ rendered "No courses here yet" while homepage custom queries still showed cards. Fix: restored all three settings to 1 via `SV_Settings::store()` (diff-persisted, legacy-synced). Verified: /courses/ lists 12 cards + 3 on page 2 (15 published), category archive non-empty, search input + WP search work, Power BI present. Swap-day note: ensure these three settings are 1 on live (they are schema defaults, so a fresh settings store is fine; only a copied staging diff would carry the zeros — staging diff no longer contains them). Copy aligned: archive intro now "…taught by real instructors who show you how to put AI to work."; course-page checklists say "AI help inside every lesson" / "AI help & adaptive quizzes included"; learn-gate copy aligned. In-lesson "Ask the AI tutor" panel naming kept as the help feature. Backups: /home/elajremo/recovery-2026-12-15-courses-archive-fix/.

### Double-logo fix (2026-12-15)
Header/drawer rendered both light and dark lockups in light mode. Root cause: the brand-constraint rule at style.css:913 (`.brand img,...{display:block}`) out-specified and post-dated `.brand-lockup-img--dark{display:none}` at :904, so the dark lockup showed washed-out on the light header. Fix: added higher-specificity swap rules after the constraint block (`.brand .brand-lockup-img--dark{display:none}`; `[data-theme=dark] .brand .brand-lockup-img--light{display:none}`; `[data-theme=dark] .brand .brand-lockup-img--dark{display:block}`). Cascade verified for both modes and both header + drawer pairs; CSS version is filemtime-based so browsers pick it up immediately. Backup: /home/elajremo/recovery-2026-12-15-courses-archive-fix/style.css.bak.

## Email registration path (2026-12-15)

Chris asked for a respected non-social account-creation path. Root cause of its absence: `student_registration` was 0 in `sv_lms_settings` (synced to `users_can_register=0`), hiding every create-account link; no front-end registration form existed (old Tutor student-registration page holds a dead Tutor shortcode).

Built on staging:
- New `SV_Registration` module (`includes/settings/class-sv-registration.php`, shortcode `[sv_register_form]`): first/last name, email, password + confirm with show toggles, Learn/Teach intent pills (Teach only when instructor applications are open), Terms/Privacy line, social buttons below an "or sign up with" divider (`[sv_social_buttons context="register"]` → "Sign up with Google/Facebook"), "Already have an account? Log in" link. Security: nonce, honeypot, signed time-trap, per-IP rate limit (10/15 min), Settings password policy + `registration_errors` filter honoured, friendly inline errors via one-shot transient (duplicate email → Log in / reset password links; input preserved, passwords never stored).
- New page `/register/` (ID 12038, theme `template-register.php`); Settings: `student_registration=1`, `instructor_registration=1` (schema default; applications stay admin-reviewed), `registration_page=12038` → `users_can_register=1`, `wp_registration_url()` = `/register/`. Core `?action=register` on the guard slug 302-redirects to `/register/`. Closed state verified: toggling registration off shows the graceful notice and hides create-account links; restored on.
- Entry points: front-end `/login/` gets a "New to Skillzversity? Create an account" block; slug login heading carries the same link; header + drawer "Start Learning" sends logged-out visitors to `/register/` (signed-in → catalogue); Teach page "Apply to teach" preselects Teach intent.
- Instructor application page (ID 11, `/instructor-registration/`) now hosts `[sv_instructor_apply]` (was empty), so Teach sign-ups land on the real application form.
- New accounts: role = default (subscriber/student), auto-logged-in to `/dashboard/` (Teach → application with welcome notice), branded welcome email via `SV_P2_Notifications::send` + core admin notice (staging mail remains hard-blocked by mu-plugin; live will send).
- Verified over HTTP: login + slug show create-account + both social buttons; register page renders form/social/assets (assets absent from homepage); test registration → 302 dashboard, header chip shows name, role subscriber, `sv_registered_via=email`; duplicate email / weak password / mismatch inline errors; Teach registration → application form; test users deleted. Origin TTFB ~0.01s cached; external ~1.3s (Cloudflare transit, unchanged). Backups: `/home/elajremo/recovery-2026-12-15-registration/`.

Swap-day additions: repeat on live — create `/register/` page with `template-register.php`, set `registration_page` to its ID, confirm `student_registration=1` + `instructor_registration=1`, put `[sv_instructor_apply]` on the live instructor-registration page, and run one real registration to confirm the welcome email sends (live mail is not blocked).

## Email verification for new sign-ups (2026-12-15)

Chris's requirement: new users must verify their email so nobody signs up with a fake address. Implemented as `SV_Email_Verification` (`includes/settings/class-sv-email-verification.php`), wired into `SV_Registration`, the social-auth hooks, and Settings → Authentication.

- **Email registration:** account created unverified (`sv_email_verified=0`); branded verification email with a single-use link (64-hex random token, SHA-256 hashed in user meta, 48h expiry); flow ends on a "Check your inbox" screen with a rate-limited Resend (60s cooldown, 5/day per account, 10/hour per IP). No auto-login; welcome email moves to post-verification (admin notice still sends at registration).
- **Login block:** `authenticate` filter (priority 25, before 2FA) rejects unverified users with "Please verify your email first — we sent a link to <email>" + resend link. A session gate on `init` also signs out any unverified session created by other routes (social typed-email completion, checkout auto-login) and lands it on the check-inbox screen. Admins always exempt.
- **Verify click:** activates, auto-logs in, sends welcome, redirects to dashboard with a welcome banner (Teach intent → instructor application). Expired link → resend screen; invalid/used → invalid screen; already verified → "log in" screen.
- **Social:** provider-verified emails (Google `email_verified` claim; Facebook provider email) mark the account verified via `sv_social_registered`/`sv_social_login`/`sv_social_linked` hooks. The Facebook email-withheld completion (typed email) goes through email verification.
- **Grandfather:** one-time migration marked all pre-existing accounts verified (`sv_email_verify_grandfathered` option); missing meta also reads as verified, so nobody is locked out.
- **Purge cron:** daily `sv_purge_unverified_accounts` deletes unverified email-registration accounts older than `verification_purge_days` (default 7) only when they have no enrollments, no Woo orders, and no caps beyond student.
- **Settings (Authentication → Login & Registration):** `require_email_verification` (default ON; off restores immediate auto-login), `verification_expiry_hours` (48), `verification_purge_days` (7).
- **Profile email change:** core profile.php changes already require core's confirmation link (counted as verified); any other route (e.g. Woo account page) triggers re-verification via `profile_update`. The front-end `[sv_profile_edit]` form does not change email.
- **Verification (26/26 HTTP checks passed):** register → check-inbox + no session; login blocked with resend link; resend cooldown + daily limit enforced; token click → dashboard + banner + meta verified; login works after; reused link → already-verified; expired/invalid screens; social verified vs typed-email paths; session gate logout; grandfathered test student unaffected; purge dry-run/enrollment-protection/delete; toggle OFF restores auto-login. Homepage TTFB ~0.58–0.62s (unchanged). Test users deleted.
- **Swap-day notes:** staging mail is hard-blocked, so verification emails were verified server-side (token in meta, click simulated over HTTP). On live they send via Brevo (sv-mailer); do one real registration test after swap. The grandfather migration runs automatically on first load; settings fields travel with the plugin. Backups: `/home/elajremo/recovery-2026-12-15-email-verification/`.

## Gemini integration fix (2026-12-15)

**Root cause (Google's actual errors, captured server-side):** the key and auth were fine — the plugin already sent `x-goog-api-key`. Every configured/default model was dead for this new key: `gemini-2.5-flash` → 404 "no longer available to new users… use models/gemini-3.5-flash-lite"; `gemini-2.0-flash` (old plugin default) → 404 "no longer available"; `gemini-flash-latest` → 503 high-demand/timeouts; `gemini-3.8-flash` → 90s timeouts. The plugin swallowed error bodies, so students only saw "AI is unavailable right now."

**Fix (class-sv-ai.php):**
- Default + configured model: **gemini-3.5-flash-lite** (Google's suggested successor; answers in ~1s on the free tier).
- Fallback chain on model-availability failures only (404/500/503/timeout): configured → gemini-3.5-flash-lite → gemini-flash-lite-latest → gemini-3.1-flash-lite. Auth/quota errors stop immediately. Model names normalized (`models/` prefix stripped).
- Proper `systemInstruction` field; maxOutputTokens 4096; response parsing concatenates all non-thought text parts (thinking-model safe).
- Provider errors now logged (HTTP code + Google message, never the key) for diagnosability; student-facing fallback unchanged. Caching/rate limits unchanged.
- Settings: model set to gemini-3.5-flash-lite; Quiz Generator, Course Outline Builder, Short-Answer Grading enabled (were off).

**Verified:** plugin-path complete() 0.7s; lesson summary + tutor answer on a real lesson; fallback chain proven by forcing retired gemini-2.0-flash (recovered via chain); quiz generator (2 valid questions), outline builder (5 topics), short-answer grading (100% + feedback). REST endpoints as test student: `/ai/summarize` 200, `/ai/tutor` 200, explain mode 200 — all real AI text, no fallback message. Homepage/courses 200, TTFB ~0.64s. Backups: `/home/elajremo/recovery-2026-12-15-gemini-fix/`. Swap-day: key + model travel in settings; re-run one lesson summary on live to confirm.
