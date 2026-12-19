# Skillzversity LMS

Custom WordPress LMS (v1.0.0) replacing Tutor LMS. Courses, lessons, quizzes, WooCommerce/Paystack enrollments, certificates, and a free-tier AI tutor (Google Gemini by default). No jQuery, no build step, no subscriptions.

## Requirements

- WordPress 6.0+, PHP 8.0+
- WooCommerce (only for paid courses; free courses work without it)
- Optional: a Google AI Studio API key (free) for AI features

## Install

1. Upload the `skillzversity-lms` folder to `wp-content/plugins/` (or zip it and upload via Plugins → Add New).
2. Activate **Skillzversity LMS**. Activation completes the install by itself:
   - all `sv_*` tables/columns (every module, including replica tables) and the `sv_instructor` / `sv_co_admin` roles;
   - the required pages, matched by slug and created only when missing: **Home** (`home`), **Login** (`login`), **Create Account** (`register`), **Dashboard** (`dashboard`, the student "My learning" landing), **Settings** (`settings`), **Teach on Skillzversity** (`teach`), **Learn** (`learn`) — with the Skillzversity theme templates when that theme is active, shortcode content otherwise. The course catalogue needs no page: the `sv_course` archive serves `/courses/`;
   - the front page (Home) and posts page (Articles) **only when they are not already set**;
   - student registration **open** on a fresh install (see "Registration default" below);
   - rewrite rules flushed.
   Re-activating or updating on a site that already has its pages/settings is a no-op: existing pages are never edited or duplicated, and set options are never overwritten.
3. **Apache + WP-CLI installs:** activation writes rewrite rules to the database but cannot write `.htaccess` from the CLI. If pretty URLs 404, visit **Settings → Permalinks** and Save once (an admin notice flags this). Installs activated in wp-admin do not need this step.
4. Go to **Skillzversity LMS → AI Settings**, choose **Google Gemini**, paste your free AI Studio key. (Skip this and the LMS still works; AI panels show "AI is unavailable right now.")
5. Paid courses only: install WooCommerce + a gateway (Stripe/Paystack) and connect your accounts. Free courses work without WooCommerce.

### Registration default

A fresh install opens student registration (`users_can_register=1`) exactly once, recorded in the `sv_lms_registration_default_applied` option. Saving LMS settings also records the decision. If an admin later closes registration (Settings → Authentication, or WordPress → Settings → General), updates and re-activations never reopen it. Sites whose LMS settings already existed before this behaviour shipped keep whatever registration state they had.

### Activation order & dependencies

No custom plugin hard-depends on another: every integration (WooCommerce commerce, GA4 enrollment events, community profiles, social login) is guarded and simply stays inert when its partner is inactive, so any activation order works. Recommended order for a full stack: WooCommerce (+ gateways) → sv-mailer → sv-guard → Skillzversity LMS → sv-newsletter / sv-seo / sv-analytics / sv-essentials / sv-social-auth / sv-backup / sv-community-lite / sv-feedback → Skillzversity theme. The theme declares `Requires Plugins: skillzversity-lms` (WordPress 6.5+ header) because its page templates render LMS shortcodes; it still degrades gracefully without the LMS. WooCommerce is **not** declared as a hard LMS dependency because the free-course LMS is fully functional without it.

### Clean-install defaults

Fresh installs carry no production values: GA4 tracking is off until you enter your own Measurement ID (sv-analytics), the hidden login slug defaults to `sv-login` (sv-guard — change it in Settings), and the mail envelope Sender derives as `bounces@mail.{your-domain}` from the From address (sv-mailer — override with the Bounce email setting). Existing sites keep their saved values.

## Migrating from Tutor LMS

Tutor data is imported, never deleted. The import is **idempotent** (re-runs skip already-migrated items via `_sv_tutor_source_id` meta) and supports a dry run.

- Admin: **Skillzversity LMS → Migration** → optionally tick *Dry run* → **Run migration**. Review the counts/log.
- CLI: `wp sv migrate-tutor --dry-run` then `wp sv migrate-tutor`

Imported: courses (title, content, thumbnail, categories, instructor, price/product linkage), topics → curriculum, lessons (content + video URL + duration), quizzes + questions (MCQ / true-false / short answer from Tutor's question tables), enrollments (with original dates + completion status), and completed-lesson progress (certificates are issued for courses that reach 100%).

After migrating: spot-check a few courses in the player, confirm paid courses point at the right WooCommerce products, then you can deactivate Tutor. Keep Tutor's data (or a backup) until you are confident.

## How it works

### Data model

| Piece | Storage |
|---|---|
| Courses / lessons / quizzes | CPTs `sv_course` (public, `/courses/`), `sv_lesson`, `sv_quiz` (non-public, admin UI) |
| Categories | Taxonomy `sv_course_category` |
| Curriculum | `_sv_curriculum` JSON on the course: topics → ordered lesson/quiz items |
| Lesson | `_sv_lesson_type`, `_sv_video_url`, `_sv_duration`, content in `post_content` |
| Quiz | `_sv_questions` JSON, `_sv_pass_percent` |
| Course pricing | `_sv_price_type` (free/paid), `_sv_product_id` |
| Enrollments, progress, attempts, certificates | Tables `wp_sv_enrollments`, `wp_sv_progress`, `wp_sv_quiz_attempts`, `wp_sv_certificates` |

### Enrollments

- **Free courses:** logged-in students click *Enroll now* (REST `POST /enroll`, nonce-checked).
- **Paid courses:** link a WooCommerce product (course editor or product page → *Skillzversity course*). On `woocommerce_order_status_completed` / `payment_complete` / `processing`, buyers are auto-enrolled. Works with Paystack or any gateway. **Enable account creation at checkout** so buyers get a student account.
- **Manual:** Skillzversity LMS → Enrollments → enroll by email.

### Progress, quizzes, certificates

- *Mark complete* and passed quizzes write progress rows. At 100% the enrollment completes and a certificate (`SV-XXXXXX`) is issued and emailed.
- Quizzes auto-grade MCQ/true-false. Short answers are graded by AI when configured; otherwise the attempt is marked `pending_review` for manual grading under **Quiz Attempts**.
- Certificates verify publicly at `/certificate/{code}/` (or `[sv_certificate]`).

### AI module

Provider abstraction over Gemini (`gemini-2.0-flash` default), OpenAI, and Claude. Features: lesson tutor chat (answers only from lesson content), summaries, explain-simply, quiz generation, course outlines, short-answer grading, and category-based recommendations (deterministic fallback, AI optional).

- Summaries/explanations are cached in postmeta and cleared when a lesson is edited.
- Per-user rate limit: 20 AI calls/hour (transient-based).
- Any provider error/quota (429) degrades gracefully — the LMS keeps working.

### Roles & access

- `sv_instructor`: create/edit own courses, lessons, quizzes; upload media; view reports.
- Students: any logged-in user with an enrollment. Lesson/quiz content is only rendered inside the enrolled learning player; direct item URLs redirect to the player or course page.
- Admins: full access, including AI settings and migration.

### REST API (`sv-lms/v1`)

| Route | Auth | Purpose |
|---|---|---|
| `GET /courses?search=&category=` | public | Marketplace list |
| `GET /courses/{id}` | public | Course + curriculum |
| `POST /enroll` | logged in | Free enrollment |
| `POST /progress/complete` | enrolled | Mark item complete |
| `POST /quiz/submit` | enrolled | Grade a quiz attempt |
| `GET /my-courses` | logged in | Enrollments + progress + certificates |
| `POST /ai/tutor` | enrolled | Ask about a lesson |
| `POST /ai/summarize` | enrolled | Summary / explain (`mode`) |
| `POST /ai/quiz-generate` | instructor | Generate questions |
| `POST /ai/outline` | instructor | Generate a course outline |
| `GET /certificates/{code}` | public | Verify a certificate |

Frontend calls use `fetch()` with the `wp_rest` nonce (`X-WP-Nonce`). AJAX fallbacks (`sv_enroll`, `sv_mark_complete`, `sv_submit_quiz`) are also registered.

### Virtual pages & theming

- `/learn/{course-slug}/` and `/certificate/{code}/` render through plugin templates wrapped in your theme's header/footer.
- Single course pages (`/courses/{slug}/`) render the full landing UI (hero, CTA, curriculum) via a content filter — no theme template needed.
- Styles use CSS custom properties (`--sv-navy`, `--sv-blue`, `--sv-orange`, …). Override them in your theme/child theme; `[data-theme="dark"]` variables are included.

## File map

```
skillzversity-lms.php        Bootstrap, activation, WP-CLI command
includes/
  class-sv-lms.php           Wiring, assets, rewrites, virtual pages, access guard
  class-sv-cpt.php           Post types, taxonomy, curriculum/question helpers
  class-sv-db.php            Tables (dbDelta), roles & caps
  class-sv-enrollment.php    Enroll/access logic + AJAX/form handlers
  class-sv-progress.php      Progress + completion trigger
  class-sv-quiz.php          Quiz rendering, grading, attempts
  class-sv-ai.php            Gemini/OpenAI/Claude providers + AI features
  class-sv-rest.php          REST routes (sv-lms/v1)
  class-sv-shortcodes.php    Marketplace, landing, player, dashboards, certificates
  class-sv-admin.php         Menus, reports, settings, meta boxes + builders
  class-sv-migration.php     Tutor LMS import (idempotent, dry-run)
  class-sv-woocommerce.php   Paid enrollment on order completion
  class-sv-certificates.php  Certificate issuance/verification
assets/css/sv-lms.css        Component styles (CSS variables, dark mode)
assets/js/sv-lms.js          Vanilla JS: enroll, progress, quizzes, AI, builders
templates/                   learn.php, certificate.php
```

## Security notes

Nonces on every form/AJAX/REST write, capability checks on admin and instructor routes, `$wpdb->prepare` for all custom queries, output escaping throughout, and direct-access (`ABSPATH`) guards in every file. API keys live only in `wp_options` and are never exposed to the frontend.
