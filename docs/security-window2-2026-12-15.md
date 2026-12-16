# Skillzversity Security Remediation — Window 2, server-side (2026-12-15)

Executed 2026-12-15 ~16:46–16:52 UTC (13:16–13:22 NST). Backup: `/home/elajremo/recovery-2026-12-15-window2/` (mode 700; plugin tarballs, pre-rotation wp-configs and old DB passwords at mode 600, settings fingerprints). No secret values in this report.

## Status: READY FOR CONSOLE VERIFICATION

Tasks 1, 2, 3 and 5 are complete and verified. Task 4 (post-rotation verification + Wordfence WAF blocking mode) is **gated on the parent's console-secret rotation**: as of 16:50 UTC the LMS settings fingerprints for `ai_api_key`, `social_google_secret` and `social_facebook_secret` are unchanged from the pre-rotation baseline, so Gemini/Brevo/Google/Facebook rotation had not landed yet. Per instructions I stopped before Task 4 rather than switch the WAF to blocking mode unverified.

## 1. Plugin upgrades ✅

- **Staging first**: `woo-paystack` 5.8.3 → **5.9.0**, `woocommerce-payments` 10.8.0 → **11.3.1**. Smoke test: `/`, `/courses/`, `/login/`, `/cart/` → 200; `/checkout/` → 302 to login (expected login-before-checkout); Paystack gateway enabled with live keys present; WooPayments enabled; 21 payment gateways load; no new fatals.
- **Live**: same two updates applied. Verified: home/courses/login/cart → 200, checkout → 302 (expected), Paystack enabled, live public key still ends **1133** (keys untouched — rotation is Chris's dashboard step), 20 gateways load, no new fatals, caches flushed.
- Rollback available: `plugins-*.tgz` in the backup dir. No rollback needed.

## 2. Database password rotation ✅

- **Staging** (`[REDACTED: DB username]` / db `[REDACTED: DB username]`): new 32-char random password set via `ALTER USER`, `wp-config.php` updated (mode 600). Verified: direct MySQL login OK, `wp db check` → "Success: Database checked.", site pages 200.
- **Live** (`[REDACTED: DB username]` / db `[REDACTED: DB username]`): same procedure. Verified: MySQL login OK, `wp db check` success, home/courses/login → 200, checkout → 302, **407 order rows readable** via WP-CLI.
- Old passwords kept only in `db-old-{live,staging}.txt` (mode 600) in the backup dir. Confirmed the old live password no longer appears anywhere under `/home/elajremo` outside that backup.
- Other installs use distinct DB users and were **not** touched: `[REDACTED: DB username]` (public_html root), `[REDACTED: DB username]` (stripofgaza.ca), `[REDACTED: DB username]`, `[REDACTED: DB username]` (previews) — their rotation belongs to the Elajuase relaunch decision.
- Softaculous metadata (`~/.softaculous/installations.php`) references `[REDACTED: DB username]` but does **not** contain the old password (checked both old passwords — absent); backed up regardless. No `.my.cnf` exists.

## 3. cPanel / mailbox password rotation — prepared, NOT executed

### Accounts sharing the one mailbox password (10 @skillzversity.com)

admin@, christian@, graceoha@, hr@, info@, joseph@, nneka@, sales@, support@, susan@skillzversity.com — all set to Chris's single mailbox password on 2026-12-14 (Secure Vault). Rotating means changing all 10 (uapi `Email passwd_pop` per mailbox) **and** updating every client that logs in with it: Chris's Gmail app (7 of 10 mailboxes configured there), plus anyone Chris shared the password with for graceoha@/joseph@/nneka@/susan@.

Also on the account (separate passwords, not part of the shared one — rotate if Chris wants full coverage): admin@, info@, projects@stripofgaza.ca; careers@, info@elajuase.ca; and the default `elajremo` system mailbox.

### Every place the cPanel / DB / mailbox / mail-relay credentials are referenced

| Credential | Referenced at | Notes for sequencing |
|---|---|---|
| Live DB password (`[REDACTED: DB username]`) | `www.skillzversity.com/wp-config.php` only | **Already rotated (Task 2).** No other live reference found. |
| Staging DB password (`[REDACTED: DB username]`) | `public_html/staging/wp-config.php` only | **Already rotated (Task 2).** |
| Preview DB passwords (`[REDACTED: DB username]`, `[REDACTED: DB username]`, `[REDACTED: DB username]`, `[REDACTED: DB username]`) | Their own `wp-config.php` files | Not rotated; Chris decides at Elajuase relaunch. |
| cPanel account password (`elajremo`) | cPanel/WHM login; **main FTP account `elajremo`** (shares cPanel password); `elajremo_logs` FTP is separate | Changing cPanel password changes main FTP too. Nothing server-side stores it in plaintext (no scripts found referencing it). Chris enters new value via secure entry; then verify cPanel + FTP login. |
| Shared mailbox password (×10) | Dovecot/Exim account store (server-side, hashed); Chris's Gmail app (7 mailboxes); shared with mailbox users by Chris | Server change is instant per mailbox; **clients break until updated** — sequence: change server-side, then Chris updates Gmail app entries, then hand the new password to mailbox users. Inbound mail is unaffected during the gap. |
| Brevo SMTP relay credential | `/etc/exim.brevo.auth` (login `[REDACTED: Brevo SMTP login]` + key, root:mail 640) used by `brevo_auth` in `/etc/exim.conf.local` → `smtp-relay.brevo.com:587` | **This is where the parent's Brevo rotation must land**: replace the key in `/etc/exim.brevo.auth`, restart Exim, send test mail. All site mail flows Exim → Brevo (active mail plugin is `sv-mailer` only). |
| Legacy SMTP.com API key | WP option `wp_mail_smtp` (mailer `smtpcom`, key SET) | WP Mail SMTP plugin is **inactive** (not in active list) — stale credential sitting in the DB. Recommend: delete the option or rotate at SMTP.com; it was readable by the webshell. (Value deliberately not reproduced here.) |
| Paystack live secret/public keys | WP option `woocommerce_paystack_settings` | Unchanged; Chris rotates in Paystack dashboard, then keys updated in WooCommerce → Settings → Payments → Paystack. Public key ends 1133 (confirmation still pending from Chris). |
| Gemini / Google / Facebook secrets | WP option `sv_lms_settings` (`ai_api_key`, `social_google_secret`, `social_facebook_secret`) | Parent rotating via consoles; fingerprints baseline saved for change detection. |
| Cron / scripts | `crontab -u elajremo` empty; no home-dir scripts referencing mail/DB credentials found | Nothing to update. |

Suggested order for Chris's secure-entry step: (1) cPanel password → verify cPanel + FTP; (2) mailbox password ×10 → Chris updates Gmail app → notify mailbox users; (3) confirm 2FA on cPanel.

## 4. Post-rotation verification + WAF blocking — PENDING parent confirmation

Not executed: console-secret fingerprints unchanged at 16:50 UTC. When the parent confirms Gemini/Brevo/Google/Facebook rotation has landed (new values in `sv_lms_settings` + `/etc/exim.brevo.auth`), the remaining steps are:

1. AI chat ("Ask Skillzversity") answers a test question.
2. Test email via Brevo; confirm delivery + DKIM/SPF/DMARC pass.
3. Google + Facebook login buttons initiate correctly (test account).
4. Paystack gateway settings present (keys unchanged until Chris's dashboard step).
5. Switch Wordfence WAF learning → **blocking** mode; final scan; purge caches.
6. Full health sweep: home/courses/checkout/login/register/articles → 200, no fatals.

## 5. Elajuase / Strip of Gaza backdoor sweep ✅ (nothing to quarantine)

Swept all three docroots: `elajuase-preview.skillzversity.com`, `stripofgaza-preview.skillzversity.com`, and legacy `stripofgaza.ca`.

- No `fone1.php`, no `.cache.php`, no dot-prefixed PHP files anywhere.
- mu-plugins: only `preview-guard.php` (147 bytes, blocks outgoing mail on previews — benign, from the Dec 14 recovery).
- PHP in uploads: only 28-byte `index.php` silence stubs (awsm-job-openings, mailpoet, wpforms cache).
- Pattern hits (`gzinflate`, `str_rot13`, etc.) are all in WordPress core (pclzip, SimplePie, kses, Requests) or known plugin files (WooCommerce vendor, LiteSpeed Cache minify, WPForms) — `wp plugin verify-checksums --all` reported no mismatches; `wp core verify-checksums` passes on all three (only warning: `wp-admin/error_log` should not exist — cosmetic).
- No exfil IP (`45.61.187.50`) or `getshell` strings.
- Admins: exactly one per site, the original 2023 accounts (`elajuase`, `stripofgaza`). No rogue admins.
- Credentials **not** rotated (per instructions — Chris decides at relaunch). Note for relaunch: preview DB users `[REDACTED: DB username]` / `[REDACTED: DB username]` and their WP admin passwords predate the compromise window and should be rotated before any public relaunch, as already flagged in the revival plan.

## Open items for the parent / Chris

1. Parent: confirm console rotation landed → I (or a follow-up run) execute Task 4 steps 1–6 above.
2. Chris: Paystack key rotation (dashboard) + confirm public key ending 1133 is his; phpMyAdmin 2026-07-01 confirmation.
3. Chris: cPanel + mailbox password secure-entry step (map in §3).
4. Cleanup suggestion: delete the stale `wp_mail_smtp` option (inactive plugin, exposed SMTP.com key) — needs Chris's/parent's word since it removes a stored credential.
