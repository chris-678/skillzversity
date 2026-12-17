# Skillzversity Security Remediation — Window 1 (2026-12-15)

Executed 2026-12-15 ~16:33–17:12 UTC (13:03–13:42 NST), before Chris's 14:30 NST Porter check-in. Plan: `~/workspace/proactivity/2026-12-15-security-remediation/security-execution-pack-2026-12-15.md`. Backup: `/home/elajremo/recovery-2026-12-15-window1/` (live + staging mu-plugins/themes/.htaccess/wp-config tarballs, mode 600; Wordfence scan logs).

## 1. All 1,206 accounts flagged for reset-on-next-login ✅

- Mechanism: existing `sv-force-password-reset.php` mu-plugin (meta `sv_force_pw_reset_20261215=1`; on `wp_login` destroys sessions, logs out, redirects to lost-password with `sv_notice=password_expired`; flag clears on password reset/change).
- **Staging test first** (test user 9494, deleted after): flagged login → sessions destroyed (1→0), redirect fired; `reset_password()` cleared the flag. Email-verification gate confirmed separate (unverified test user blocked with `sv_email_unverified` before the reset path).
- **Social login behaviour**: `sv-social-auth` fires `do_action('wp_login', ...)` (line 630), so flagged Google/Facebook users get the same safe bounce to the lost-password page, where they set a password via email (social sign-ups are provider-verified, so the reset email reaches them). No lockout loop: completing the reset clears the flag and normal/social sign-in resumes.
- **Live**: bulk insert in one verified batch — flagged_before 48 → **1,206 of 1,206** (1,158 added). All 3 administrators flagged. No mass email sent (flag-only).
- **Live end-to-end test** (test user 9436, deleted after): flagged login → sessions 1→0; reset cleared flag; counts returned to 1,206/1,206. New registrations after today are not auto-flagged (they set fresh passwords — correct behaviour).
- Lost-password target verified: `wp_lostpassword_url()` = `/my-account/lost-password/` → 200 with reset form. Hidden login `/izuchrisa/` → 200.

## 2. Wordfence ✅

- Updated **8.2.2 → 9.2.1** (wp plugin update; maintenance mode handled by WP-CLI).
- WAF set to **learning mode** (`wafStatus=learning-mode`, read back verified). Basic protection (no `wordfence-waf.php` auto-prepend bootstrap exists; extended protection is a Window 2 decision).
- Full scan run and completed: **15,336 files, 15 plugins, 2 themes, 53 posts, 465 comments, 5,776 URLs in 10m57s**; final status "Scan complete. Congratulations, no new problems found." Stage results: core files match repository, no unknown files in wp-admin/wp-includes, no known malware, no publicly accessible config/backup/log files, no suspicious admin users, no suspicious site options.
- **Issues on file (57 "new")**: 1× Paystack WooCommerce gateway upgrade 5.8.3→5.9.0 (severity 100), 1× WooPayments upgrade 10.8.0→11.3.1 (severity 50), 55× duplicate `easyPassword` entries for subscriber `admin_lin` (one weak-password user recorded repeatedly across scan stages; that account is now force-flagged for reset like all others). **No malicious files found — nothing to quarantine.**
- Scan-start note: a stale `wf_scanRunning` lock (from an earlier failed fork) initially blocked `startScan`; lock cleared, scan then forked and ran normally. Loopback test (`wordfence_testAjax`) returns WFSCANTESTOK.
- Scheduled scans enabled (already 1); alert email set to the site admin email (was empty).
- Pages unaffected with WAF in learning mode (see §5 timings).

## 3. Inactive themes removed ✅

- Live: `ipsum` deleted → only active `skillzversity-theme` remains.
- Staging: `tutorstarter` and `ipsum` deleted → only active `skillzversity-theme` remains.
- Nothing the custom LMS depends on was removed (theme + plugins untouched).

## 4. Exfil IP 45.61.187.50 blocked ✅

- Wordfence: permanent IP block created (`wfBlock::createIP`, block id 2; `findIPBlock` verified; export shows the block with the Window 1 reason).
- `.htaccess` (live, outside the WP markers): `Require not ip 45.61.187.50` block inserted and verified; homepage/courses still 200 afterwards.

## 5. End-to-end verification ✅

- HTTP 200: `/` (0.22s), `/courses/` (0.20s), `/login/` (0.21s), `/register/` (0.23s), `/articles/` (0.15s), `/my-account/lost-password/` (0.25s). `/checkout/` 302 → login for guests (expected login-before-checkout).
- Login page renders Google + Facebook social buttons.
- `wp-content/themes/fone1.php` URL serves the themed "Page Not Found" page (file absent; soft-404 cosmetic only — shell dead).
- No new PHP fatals from Window 1 changes (latest error_log fatal is 15:08 UTC, pre-window, wp-toolkit context; CLI-only eval errors during block creation did not affect the site).
- Caches flushed (object + page cache purge call). Mu-plugin identical on live and staging (`diff` clean); no `src/` tree exists on the server to sync (custom code lives in the docroots; staging is the mirror).

## Not done in Window 1 (by design — Window 2)

- Secret rotation (Gemini, Brevo, Google/Facebook app secrets, Paystack secret, DB/cPanel/mailbox passwords) — untouched.
- Chris/Eberechi/Susan passwords — not changed during the session; all three are force-flagged and will set new passwords at next sign-in.
- Wordfence WAF stays in learning mode until Window 2 reviews the log and enables blocking.
- Pending plugin upgrades flagged by the scan: Paystack gateway 5.9.0, WooPayments 11.3.1 (payments-adjacent; recommend riding with Window 2's Paystack key rotation).

## Chris taps still needed

1. Sign in to Skillzversity → forced reset prompts → set a new unique password.
2. Confirm: Paystack live public key ending 1133 is his; phpMyAdmin use on 2026-07-01 was him.
3. Approve/send the Eberechi + Susan message (draft in the execution pack).
