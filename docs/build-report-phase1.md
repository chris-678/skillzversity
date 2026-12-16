# Skillzversity Custom LMS — Phase 1 Build Report

Date: 2026-12-15 · Environment: staging.skillzversity.com (clone of live; live site untouched)
Built entirely with free/open-source components. No subscriptions, no paid services.

## ⚠️ URGENT SECURITY FINDING (live site — needs Chris's decision)

During staging setup, a plugin named **"ultimate-shortcode"** active on the **live** Skillzversity site was found to contain an obfuscated backdoor: it executes arbitrary server commands supplied via the HTTP `Authorization` header. This is malware, not a legitimate plugin. It was **deleted from staging** (which also fixed the staging 500 error — the staging PHP handler blocks the dangerous function it calls). The **live site was not modified** per the build constraints. Recommendation: remove this plugin from the live site immediately, then rotate WordPress admin passwords and review admin users. A scan of the remaining plugins found only legitimate vendor libraries.

Also found: the live site's WooCommerce core plugin is damaged (main plugin file missing — same damage pattern seen earlier on the Elajuase site). Live course sales currently run through Tutor's native checkout + Paystack, so sales still work. On staging, a fresh WooCommerce 11.3.2 was installed and all paid courses linked to products (see below).

## What was built

### 1. Staging clone (Milestone 1)
- Full clone of live Skillzversity (7.3 GB files + 271 MB DB) at `/home/elajremo/public_html/staging`, separate database `[REDACTED: DB username]`, fresh salts, URLs rewritten to staging.skillzversity.com, `blog_public=0` (noindex), outgoing mail hard-blocked (mu-plugin + FluentSMTP/MailPoet deactivated), AutoSSL requested (origin serves a valid Cloudflare Origin CA cert).
- Note: public DNS for staging.skillzversity.com does not yet resolve to the server — add a Cloudflare DNS record (A `staging` → 104.207.66.94) so Chris can open it in a browser. Server-side verification used origin resolution and everything responds correctly.

### 2. Custom LMS plugin — `skillzversity-lms` v1.0.0 (19 files, ~5,000 lines)
- Post types `sv_course` / `sv_lesson` / `sv_quiz`, taxonomy `sv_course_category`, JSON curriculum (topics → lessons/quizzes), lesson types (video/text), quiz engine (MCQ, true/false auto-graded; short answer AI-graded with manual-review fallback).
- Custom tables: `sv_enrollments`, `sv_progress`, `sv_quiz_attempts`, `sv_certificates`. Roles/caps (`sv_instructor`), ownership enforcement, nonces + sanitization throughout.
- Enrollments: free via AJAX; paid via WooCommerce order completion (Paystack-compatible). Progress tracking with % completion → automatic certificate (`SV-XXXXXX` codes) with public verification page.
- REST API `sv-lms/v1` (courses, enroll, progress, quiz submit, my-courses, AI endpoints, certificate verify).
- Shortcodes: `[sv_courses]`, `[sv_course]`, `[sv_learn]` (full learning player), `[sv_dashboard]`, `[sv_instructor]`, `[sv_certificate]`. Virtual pages `/learn/{slug}/` and `/certificate/{code}/`.
- Admin: Dashboard, Courses/Lessons/Quizzes, Enrollments (search + manual add), Quiz Attempts (incl. manual grading), Certificates, Migration, AI Settings, Settings; curriculum builder + quiz builder meta boxes with AI quiz generation.
- Source: `~/workspace/goals/skillzversity-custom-lms/src/skillzversity-lms/` (deployed to staging `wp-content/plugins/skillzversity-lms/`).

### 3. Custom theme — `skillzversity-theme` (24 files, ~3,900 lines)
- Complete visual departure from TutorStarter: modern design system (CSS custom properties, fluid type scale, 8pt spacing), palette from the Skillzversity logo (deep navy / vivid blue / orange), light + dark mode (toggle, OS-aware, no flash), self-hosted typography (system stack — zero external requests), micro-interactions with reduced-motion support, glass sticky header, mobile drawer.
- Award-style homepage (gradient-mesh hero, live stats, categories, featured courses, AI section, testimonials, FAQ), marketplace with instant search/filter, course landing pages with sticky price card + curriculum accordion, polished learning-player styling, dashboard/instructor/auth page templates.
- Performance: no jQuery (0 references), 5 script tags total on homepage, lazy-loaded media, semantic HTML, WCAG AA contrast verified numerically in both modes.
- Source: `~/workspace/goals/skillzversity-custom-lms/src/skillzversity-theme/`.

### 4. AI features (Gemini free tier, provider-switchable)
- AI tutor chat per lesson (answers grounded in lesson content), lesson summary, "explain simpler", AI quiz generator, AI course-outline builder, AI short-answer grading, course recommendations.
- Server-side calls with timeouts, postmeta caching, per-user rate limit (20/hr), graceful fallback ("AI is unavailable right now") — verified live with no key configured. Providers: Gemini (default, `gemini-2.0-flash`), OpenAI, Claude — switchable in AI Settings. Key stored in wp_options, never hardcoded.

### 5. Tutor migration (run on staging)
| Data | Tutor source | Migrated |
|---|---|---|
| Courses | 26 | **26** (15 published, rest draft/pending as in source) |
| Lessons | 670 | **641** (29 orphan lessons with no topic/course parent in Tutor were skipped — likely remnants of deleted courses) |
| Quizzes | 24 (81 questions) | **24** with questions converted to the new format |
| Enrollments | 1,133 records | **840** unique enrollments (252 bundle records expanded into member-course enrollments; duplicates/invalid users skipped) |
| Progress | 6,394 completed-lesson records | **6,394** |
| Certificates | — | **66** auto-issued for courses already 100% complete |
| Paid products | Tutor prices | **22** WooCommerce products created/linked with original prices preserved |

Migration tool is idempotent (`_sv_tutor_source_id`), has dry-run mode, admin UI + `wp sv migrate-tutor` CLI. Two migration bugs were found and fixed during verification (Tutor's custom enrollment statuses; Tutor 3.x per-lesson progress usermeta format) plus bundle expansion.

## Verification results (all on staging)
- PHP lint: all plugin PHP files pass; JS syntax checks pass; CSS balanced; zero external URLs in theme assets.
- Pages (HTTP 200): home, /courses/, course landing, /learn/ player (logged-in: curriculum, lessons, quiz render), /dashboard/, /teach/, /login/, /certificate/SV-FWWGOD/, REST `/wp-json/sv-lms/v1/courses`.
- Student journey end-to-end: test student enrolled → lessons completed (67%) → quiz submitted (MCQ/TF auto-graded; short answer correctly parked as `pending_review` without AI key) → graded → 100% → enrollment `completed` → certificate **SV-FWWGOD** issued and publicly verifiable.
- Paid journey: WooCommerce order completed → student auto-enrolled in linked course. ✔
- AI fallback: tutor + summary endpoints return friendly 503 with no key; recommendations work without AI. ✔
- Admin: all 7 LMS admin pages return 200; AI Settings shows Gemini defaults. ✔
- Performance (origin, uncached): homepage TTFB ~0.44s, total ~0.45s, 85 KB HTML; other pages 0.42–0.58s. Tutor/BuddyPress/Elementor stack deactivated on staging — new stack only.
- Test accounts on staging (staging only): student `sv_test_student` / `SvTest2026!x`; a published "SV Test Course — AI Basics" exists for trying the player.

## The one step Chris must do
1. Get a **free Gemini API key** from Google AI Studio (aistudio.google.com → "Get API key" — free, no card).
2. In staging wp-admin → **Skillzversity LMS → AI Settings**, paste the key and save. AI tutor, summaries, quiz generator, outline builder, and short-answer grading switch on immediately. (Live AI test was not possible without the key; the no-key fallback path is fully verified.)
3. Add the Cloudflare DNS record for `staging` so the staging site opens in a browser, review it, and approve before any live swap.

## Phase 2 (not in this build)
- Live swap plan: freeze Tutor changes, re-run migration on live, switch theme, redirect old Tutor URLs, keep Tutor data as rollback.
- Course bundles as a sellable product type (currently expanded into member enrollments).
- Assignments with file uploads, drip content, discussion/Q&A per lesson, instructor payouts reporting, email notifications (welcome, completion, reminders), reviews/ratings capture, PDF certificates, search indexing polish, orphan-lesson cleanup (29), bundle product pages.
- AI: embeddings-based tutor over full course corpus, AI-generated lesson drafts, learning-path planner.

## Constraints honored
No changes to the live site's code or data (read-only inspection only, which surfaced the malware finding above). No emails sent from staging (mail blocked). No paid services or subscriptions. No external signups in Chris's name.
