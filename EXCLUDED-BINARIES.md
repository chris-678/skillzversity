# Excluded binaries and non-text files

The GitHub snapshot sync carries UTF-8 text files only (max 2,000 files / 16 MiB). The files below exist in the source locations but are deliberately **not** in this repo. They remain on the Skillzversity server / in the project workspace and are covered by server backups.

## Server code exclusions (10 files, 696.4 KiB)

Theme images (logos, favicon, OG image, screenshot) plus editor backup files and a PHP error log, under `wp-content/` on the live server:

| Size | Path (relative to wp-content) |
|---|---|
| 0.3 KiB | `plugins/skillzversity-lms/error_log` |
| 7.5 KiB | `plugins/skillzversity-lms/includes/class-sv-enrollment.php.bak-p2a` |
| 6.6 KiB | `themes/skillzversity-theme/assets/css/login.css.bak-2026-12-15` |
| 34.7 KiB | `themes/skillzversity-theme/assets/img/favicon-512.png` |
| 156.8 KiB | `themes/skillzversity-theme/assets/img/logo-lockup-dark.png` |
| 192.1 KiB | `themes/skillzversity-theme/assets/img/logo-lockup-light.png` |
| 102.2 KiB | `themes/skillzversity-theme/assets/img/logo-mark.png` |
| 65.6 KiB | `themes/skillzversity-theme/assets/img/og-default.jpg` |
| 73.5 KiB | `themes/skillzversity-theme/screenshot.png` |
| 57.1 KiB | `themes/skillzversity-theme/style.css.bak-2026-12-15-logo` |

## Project-docs exclusions (125 files, 221.73 MiB)

Media produced during the LMS build (screenshots, marketing-video frames/audio/video, article images) under `workspace/goals/skillzversity-custom-lms/files/`:

| Type | Files | Total size |
|---|---|---|
| .png | 39 | 14.23 MiB |
| .jpg | 39 | 5.24 MiB |
| .mp3 | 16 | 2.36 MiB |
| .wav | 11 | 86.65 MiB |
| .mp4 | 10 | 112.94 MiB |
| .webp | 10 | 321.3 KiB |

Largest skipped files:

| Size | Path (relative to docs source) |
|---|---|
| 20.42 MiB | `marketing-video-2026-12-15/work/music/final.wav` |
| 20.42 MiB | `marketing-video-2026-12-15/work/music/voice.wav` |
| 20.42 MiB | `marketing-video-2026-12-15/work/music/mixed.wav` |
| 20.23 MiB | `marketing-video-2026-12-15/skillzversity-relaunch-2026-12-15-1080p-nomusic-backup.mp4` |
| 20.18 MiB | `marketing-video-2026-12-15/skillzversity-relaunch-2026-12-15-1080p.mp4` |
| 10.59 MiB | `marketing-video-2-2026-12-15/skillzversity-find-your-path-2026-12-15-16x9.mp4` |
| 10.07 MiB | `marketing-video-2-2026-12-15/work/audio/mix_final.wav` |
| 10.07 MiB | `marketing-video-2-2026-12-15/work/audio/mix_raw.wav` |
| 9.50 MiB | `marketing-video-2-2026-12-15/skillzversity-find-your-path-2026-12-15-4x5.mp4` |
| 9.48 MiB | `marketing-video-2-2026-12-15/work/render/v169.mp4` |
| 9.23 MiB | `marketing-video-2-2026-12-15/skillzversity-find-your-path-2026-12-15-9x16.mp4` |
| 8.63 MiB | `marketing-video-2026-12-15/skillzversity-relaunch-2026-12-15-720p-mobile-nomusic-backup.mp4` |
| 8.59 MiB | `marketing-video-2026-12-15/skillzversity-relaunch-2026-12-15-720p-mobile.mp4` |
| 8.39 MiB | `marketing-video-2-2026-12-15/work/render/v45.mp4` |
| 8.12 MiB | `marketing-video-2-2026-12-15/work/render/v916.mp4` |

## Other exclusions (by policy, not listed above)

- **Third-party WordPress code**: WooCommerce, WooPayments, Stripe/Paystack gateways, Wordfence, Akismet, WPForms, Divisero multicurrency, WordPress core — installed from upstream, not Chris's work product.
- **Secrets and configuration**: `wp-config.php`, `/etc/exim.brevo.auth`, database dumps, API keys/tokens (all live in server config / WP options / Secure Vault, never in this repo).
- **Data exports**: `tutor_import.json` (course/user data), uploads, order/student data.
- **Generated files**: `llms.txt` (AIOSEO-generated), `maintenance.php` (plugin-generated), `temp-write-test-*` junk files, `backup.zip`, server `error_log` files.
- **Backups**: `/home/elajremo/recovery-2026-12-15-*/` server recovery bundles stay on the server.
