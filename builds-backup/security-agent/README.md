# Aegis, Skillzversity Security Agent

Active protection for skillzversity.com and the other sites on the account.
Built 2026-12-29 at Chris direction: a security agent that protects, not only
watches, and must prove itself before Wordfence is deleted.

## Where it lives

- Dashboard + chat + incidents + approvals + audit + breaker:
  https://skillzversity.com/security/ (WordPress admin only, noindex)
- Guard: mu-plugin `wp-content/mu-plugins/sv-aegis.php` (loads early)
- Core library, state, config, audit, quarantine, snapshots: OUTSIDE webroot
  at `/home/elajremo/security-agent/` (`lib/aegis-lib.php`, `config.json`,
  `incidents.json`, `approvals.json`, `audit.jsonl` hash-chained,
  `baseline.json`, `posture.json`, `inventory.json`, `feed.json`)
- Collector: `/home/elajremo/security-agent/collector.php` on system cron
  (quick every 15 min, full hourly). Silent when clean.
- Gemini key: read server-side from the existing sales-agent key file at chat
  time only. Never copied into this repo or state.

## What it actively does

1. Login: progressive lockout by account+IP+fingerprint (5 fails = 15 min,
   then 1h, 6h cap; admin accounts cap 15 min per IP so Chris is never locked
   out globally), IP-aggregate credential-stuffing lock, admin alerts,
   one-tap unblock. Cloudflare real IP trusted only from Cloudflare peers.
2. Registration: Dec 29 spam patterns scored (casino_/astrologiy_/
   fizicheskaya ohrana coded usernames, 10-char gibberish, generated names,
   junk/disposable email). Score 70+ rejected, 45-69 quarantined (role
   removed, reversible). Honeypot + timing on core form; LMS form already
   has its own honeypot/time-trap and Aegis adds pattern scoring on top.
3. WAF: SQLi/XSS/traversal/RCE payload blocking on sensitive endpoints,
   rate limits on nopriv ajax/REST/login/register/checkout. Webhooks,
   payment callbacks, social callbacks, Eden/Amara/Store/Mail/Studio and
   career-tool guest actions are allowlisted (career tools log-only).
   Per-rule block/log/off modes, staged in the dashboard.
4. Uploads: script/executable extensions blocked (including double
   extensions); collector scans uploads and auto-quarantines executable
   files outside the webroot, reversible via approval.
5. File integrity: baseline hashes of mu-plugins, custom plugins, standalone
   apps, wp-config, .htaccess; drift incidents + accept-baseline approval.
   Guard self-integrity checked hourly.
6. Drift watch: new admin, role escalation, plugin activation/deactivation,
   critical option changes alert immediately with disable approvals queued.
7. Vulnerability/update management: inventory of every WordPress site on the
   account (Skillzversity, Elajuase, Strip of Gaza, QA; Heroes/WCCRM/EMN/
   izuchukwu are standalone/static and labelled as such), official changelog
   fetch with security-keyword severity triage (labelled unverified when no
   changelog), approval queue with plugin snapshot before update and
   rollback on failure. WooCommerce updates are refused by Aegis while the
   parallel task handles them. Core updates queue but execution stays manual
   until an off-server backup is proven.
8. Backups: webroot backup exposure, recency/size, failing backup crons;
   move-outside-webroot queued for approval, never auto-deleted.
   2026-12-30 (Chris approved): UpdraftPlus (15 files, 3.13 GB) and SV
   backups (5 files, 1.15 GB) moved outside webroot to
   /home/elajremo/private-backups/aegis-moved-*/ with sha256 manifests
   verified identical; original paths recreated empty with deny
   placeholders. SV Backup storage_dir now writes to
   /home/elajremo/private-backups/sv-backups/ (filter
   sv_backup_storage_dir) so weekly backups never re-enter the webroot.
   Hopebay cron fixed (cron PATH php was php-cgi without -r; script now
   calls /usr/local/bin/php and logs "Backup written"); WCCRM backup.sh
   made executable. Collector backup-cron check reads only the latest
   run, so old error lines above a fresh success do not re-alert.
9. Posture: disk, SSL expiry, SPF/DKIM/DMARC, mail queue, Wordfence config,
   admin/user counts, CSF/lfd/SSH log readability (root-only gaps labelled).
10. Mail digests: postmaster subjects relevance-filtered (headers only);
    Chris sees action/result/critical, not noise.
11. Approvals: typed allowlisted actions only, atomic claim, idempotent,
    7-day expiry, before/after/rollback recorded. Destructive work waits
    for Chris tap; reversible protections act automatically.
12. Chat: Gemini retry/fallback grounded in deterministic evidence, plain
    text, degraded deterministic mode when the brain is unavailable.
13. Kill switch: active / paused (log only) / off, in dashboard Rules tab.

## Native app API contract (com.skillzversity.security)

Base: `https://skillzversity.com/security/`
Auth: WordPress admin session cookie. Google sign-in for the app:
`google-app-login.php?action=config|token|start|complete|exchange`
(owner allowlist, PKCE-style challenge, deep link `security://auth?code=...&state=...`,
same proven pattern as Amara/Store). After login, `api.php?action=nonce`
returns the POST nonce.

- GET `api.php?action=status|incidents|approvals|inventory|posture|audit|feed`
- POST `api.php?action=chat` {message, history, nonce}
- POST `api.php?action=execute_approval|reject_approval` {id, nonce}
- POST `api.php?action=kill_switch` {mode: active|paused|off, nonce}
- POST `api.php?action=toggle_rule` {rule, mode: block|log|off, nonce}
- POST `api.php?action=unblock` {what: ip|account|all, nonce}
- POST `api.php?action=simulate` {username, email, payload, filename, nonce}

All responses JSON, `ok` boolean, errors as `{error: code}` with HTTP status.
Unauthenticated or non-admin: 403 `login_required`. Bad nonce: 403 `bad_nonce`.

## Rollback

- Pause everything: dashboard Rules tab, Paused. Or set `"mode": "paused"`
  in `/home/elajremo/security-agent/config.json`.
- Remove guard: delete `wp-content/mu-plugins/sv-aegis.php` (site unaffected,
  sv-guard and Wordfence keep running).
- Remove dashboard: delete `security/` folder in docroot.
- State is outside webroot; deleting it loses history only.

## Wordfence

Not deleted in this build. See IMPLEMENTATION-REPORT-2026-12-29.md for the
replacement matrix, proven/gap per protection, and the export plan.

## Version 1.1.0 (2026-12-29 proof-gap closure)

- WAF expanded: curated signature set with normalization (repeated decoding,
  HTML entities, SQL comment splicing, MySQL conditional comments, JSON and
  magic-quote unescaping) across SQLi, XSS, traversal/LFI, RCE, XXE, PHP
  object deserialization and WordPress exploit shapes, plus virtual patching
  on request shape: sensitive files (.env, .git, wp-config, SQL/log/backup
  downloads), PHP in uploads, author and REST user enumeration,
  unauthenticated REST writes to users/settings/plugins/themes, plugin/theme
  file editors, XML-RPC multicall/pingback/brute-force methods. Webhook
  allowlist narrowed: only wc-api payment webhooks, WooPayments webhook,
  WooCommerce Store API guest checkout, social-login callback and the
  standalone agent apps bypass payload blocking; wc/v3 REST no longer does.
- Known-good scan (collector full hourly, or `collector.php scan`): WordPress
  core checksums from api.wordpress.org, plugin checksums from
  downloads.wordpress.org/plugin-checksums where available, custom code via
  the integrity baseline (now 445 files: all sv-* plugins, LMS, theme,
  mu-plugins, standalone apps), PHP malware heuristics over executable code.
  Unverifiable items are labelled, never assumed clean. First live run:
  core 7.2, 3,541 files checked, 0 modified/missing/extra PHP; 6 plugins
  verified (WooCommerce, Stripe, WooPayments, Paystack, Divisero,
  Wordfence), 16 custom-baseline, akismet/wpforms-lite leftovers labelled
  no-main-file; 8,907 PHP files heuristic-scanned, 0 critical after tuning.
- Critical email alerts: critical incidents only, server mail from
  postmaster@skillzversity.com to the admin address in live config outside
  the webroot, relevance-gated (dedupe, per-kind cooldown, daily cap,
  spam-score check, plain text, one dashboard link), every attempt queued in
  alert-queue.json and audited. Proven dry-run plus one delivery to the
  postmaster mailbox, then switched live. No test mail was sent to Chris.
- Two-factor authentication: TOTP (RFC 6238) enrollment in the dashboard
  Rules tab for each admin, secret AES-256-GCM encrypted outside the webroot,
  recovery codes hashed and single-use, replay protection, login challenge
  on the hidden login, WooCommerce and theme login forms. Opt-in until Chris
  enables enforcement; nobody is enrolled yet, enrollment is each admin tap.
  Google social login and application passwords do not pass through the TOTP
  challenge and remain separate gaps to decide on.
- Live simulations passed 2026-12-29 (see implementation report): payload
  blocks with X-Aegis headers and audit, virtual patch probes, script upload
  block, spam registration rejected and mid-score quarantined then deleted
  via approval, login throttle lock/unblock, kill-switch paused/off/active
  rehearsal, non-admin and bad-nonce 403, grounded admin chat, webhook and
  career-tool allowlists, Eden/Amara/Store/Mail gating, homepage/courses/
  dashboard/register/cart/checkout/store-API verification. Synthetic accounts
  were deleted and QA incidents closed. Live QA found and fixed a real bug:
  the login-lock check ran before core password auth and was overwritten by
  a correct password; it now runs after password and email verification,
  before 2FA.
- API additions: POST totp_status, totp_enroll_start, totp_enroll_confirm,
  totp_disable, totp_reset_user (owner only), alert_test (dry-run default,
  send_to_postmaster option), close_incident; GET scan_report. Status now
  includes known_good_scan, alerts and two_factor summaries.
