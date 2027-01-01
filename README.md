# Skillzversity — code + project docs

Private repository holding the custom code that runs [skillzversity.com](https://skillzversity.com) and the project documentation produced while building it. Maintained as a versioned mirror of the live server and project workspace.

## What's in here

```
code/
  wp-content/
    plugins/
      skillzversity-lms/     Custom LMS (courses, lessons, quizzes, AI features, commerce)
      sv-analytics/          Custom analytics (GA4 dual-tracking + first-party Analytics Pro)
      sv-backup/             Backup tooling
      sv-community-lite/     Community features
      sv-essentials/         Core site essentials
      sv-feedback/           Feedback collection
      sv-guard/              Registration/login guards
      sv-interview-practice/ Interview Practice Studio (rubric-graded practice, coached retries)
      sv-job-tracker/        Job Match, Application Tracker and Career Agent
      sv-linkedin-optimizer/ LinkedIn profile optimizer tool
      sv-mailer/             Transactional mailer (direct primary, Brevo fallback; branded email design, per-recipient delivery tracking)
      sv-newsletter/         Newsletter handling
      sv-portfolio-builder/  Portfolio builder tool with visitor analytics
      sv-resume-builder/     Resume builder tool (ATS scoring, job suggestions; vendored PDF/zip libraries under assets/lib/)
      sv-seo/                SEO tooling
      sv-social-auth/        Google/Facebook social login
    themes/
      skillzversity-theme/   Custom theme incl. WooCommerce email templates (text files; images excluded — see EXCLUDED-BINARIES.md)
    mu-plugins/              Must-use plugins (forced password reset, legacy redirects, multicurrency, links hub, cookie consent, internal-view exclusion, full-traffic totals, admin dashboard tidy, Eden mentor dashboard card, Aegis security, Iris design gate)
    advanced-cache.php       Custom anonymous page cache (currency-aware)
    object-cache.php         Custom Memcached object-cache drop-in
  server-scripts/            Direct-mail warmup + reporting scripts (from /root/bin)
docs/                        Build reports, security audits, SEO articles, legal texts,
                             marketing-video build scripts, launch records (text only)
EXCLUDED-BINARIES.md         Every binary/media file left out, with sizes
REDACTIONS.md                Secret-scan record for this snapshot
```

## How sync works

- The live server (`/home/elajremo/www.skillzversity.com`) and the project workspace are the sources of truth; this repo is a **mirror**, not the deployment path. Nothing here auto-deploys to the server.
- After a work session changes code or docs, the staging tree is refreshed, the secret scan re-run, and a snapshot commit pushed. Each push is a full text snapshot of the selected files (UTF-8 text only, ≤2,000 files / ≤16 MiB per the sync mechanism).
- Commit history therefore reads as a work log: what changed, session by session.

## What is excluded, and why

- **Secrets**: API keys, passwords, tokens, `wp-config.php`, SMTP credentials, DB dumps. Code reads credentials from WordPress options/server config at runtime; values never enter this repo. See `REDACTIONS.md`.
- **Binaries & media**: images, fonts, audio, video (snapshot sync is text-only). Inventoried in `EXCLUDED-BINARIES.md`; originals live on the server / workspace backups.
- **Third-party code**: WordPress core, WooCommerce, payment gateways, Wordfence, etc. — reinstallable from upstream.
- **Data**: student/order data, uploads, exports, backups.
- **Generated files**: `llms.txt`, plugin-generated maintenance pages, logs, editor `.bak` files.

## Restoring from this repo

Copy `code/wp-content/` over a WordPress install's `wp-content/` (plugins, theme, mu-plugins, cache drop-ins), reinstall the third-party plugins listed in the build reports under `docs/`, restore theme images from the server backup, and re-enter credentials (Brevo, Paystack, Stripe, Gemini, Google/Facebook login) through the site's settings screens. Database content is not in this repo and must come from a database backup.
