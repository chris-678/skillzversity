# Skillzversity mail routing: direct primary, Brevo secondary — 2026-12-15

Chris's direction implemented and verified live on 2026-12-15 night (server time 2026-12-16 ~03:10–03:20 UTC).

## Routing design (two fallback layers)

**WordPress layer (`sv-mailer` plugin):**
- New setting `route_mode` (default `direct_primary`). In direct mode PHPMailer submits to local Exim (127.0.0.1:25, no auth/TLS locally), envelope sender `bounces@mail.skillzversity.com`.
- If local submission fails, `wp_mail_failed` triggers one automatic resend via Brevo SMTP (existing Brevo settings/credentials untouched), logged in `wp8o_sv_mail_log` as `sent` with error note `fallback: brevo after direct failure: …`.
- All WP mail follows this route: password resets, email verification, WooCommerce order mail, admin mail.

**Exim layer (`/etc/exim.conf.local`, rebuilt via buildeximconf):**
- New `direct_primary_router` (before the Brevo router): non-local domains, senders `*@skillzversity.com`, `*@mail.skillzversity.com`, `*@server1.skillzversity.com` → `direct_primary_transport`.
- Transport: HELO `mail.skillzversity.com`, DKIM sign `skillzversity.com` selector `default` (cPanel key), return-path `bounces@mail.skillzversity.com`, `connection_max_messages=5`, `max_rcpt=10` (young-IP sanity; transactional only, no bulk).
- Delivery fallback: router `fallback_hosts = smtp-relay.brevo.com::587`; transport requires AUTH+TLS only for the Brevo host (existing `brevo_auth`), and the source interface is conditional (`${if eq{$host}{smtp-relay.brevo.com}{}{104.207.66.94}}`) so a direct-bind failure cannot break the fallback.
- Fallback triggers on connection failures and temporary (4xx) rejections. Permanent 5xx rejections (e.g. a hard reputation block) bounce to `bounces@` and are counted in the daily report — this Exim build (4.100.3) does not expose a `temp_errors` option to convert 5xx to fallback; watch the report's 5xx line in week 1 and use the kill-switch if it spikes.
- Fixed en route: `/etc/mailhelo` was malformed (missing newline produced an invalid HELO Gmail rejected with 501); rewritten cleanly (backup kept).

## Kill-switches (revert to Brevo-primary instantly)

1. **WordPress:** Settings → SV Mailer → Mail route → "Brevo (primary)" → Save. (Or `wp option patch update sv_mailer_settings route_mode brevo_primary`.)
2. **Server:** `touch /etc/exim.brevo_primary.enabled` — the direct router disables itself and all mail returns to the Brevo router. Remove the file to re-enable direct. (No Exim restart needed; the condition is evaluated per message.)

## Verification evidence (2026-12-15 night)

- Routing: `exim -bt -f info@skillzversity.com` → `direct_primary_router` for Gmail and Outlook MX; local mail still `virtual_user`/Dovecot.
- Direct delivery to Gmail (sendmail test + WP test + password-reset mail + verification mail + WooCommerce processing-order emails): all `250 2.0.0 OK` via `direct_primary_transport`, queue drained to 0.
- Gmail headers on direct mail: **INBOX** (CATEGORY_PERSONAL), `dkim=pass header.i=@skillzversity.com header.s=default`, `dmarc=pass`, Received `from mail.skillzversity.com (mail.skillzversity.com. [104.207.66.94]) by mx.google.com with ESMTPS (TLS1.3)`, Return-Path `<bounces@mail.skillzversity.com>`. SPF shows `none` for the bounce subdomain (see DNS below) — DMARC passes on DKIM alignment.
- **Exim fallback forced test:** direct source bind forced to an unassignable address → message delivered via `H=smtp-relay.brevo.com … A=brevo_auth … 250 queued`, queue 0. Production interface restored.
- **WP fallback forced test:** local submission port forced closed → `wp_mail` failed → automatic Brevo resend logged (`id 1081 … sent … fallback: brevo after direct failure`). Brevo accepted (250 queued); final Gmail delivery of the two Brevo-queued test mails was still pending at report time — consistent with the Brevo Free quota queue (exhausted 2026-12-15). The Wed 2026-12-16 ~09:36 NST Brevo retest cron now doubles as the fallback-health check.
- Test user (9448) and test order (11852) deleted after verification. No student/customer mail used for testing.

## Warmup/report automation

- `/root/bin/direct-mail-report.sh` updated (backup kept): now reports direct deliveries (total + by recipient domain), **fallback count** (direct route delivered via Brevo), Brevo-primary count, direct-route 5xx count, bounces, queue. Ran clean; report mail itself delivered.
- Warmup send cron unchanged (postmaster→Gmail seeds, 14:10 UTC) — still useful reputation building alongside real transactional volume.

## Risks / watch items (first week)

- **Volume ramp:** transactional volume is small; keep it that way. No bulk/newsletter sends on the direct route until placement is proven at Yahoo/Outlook too (Gmail verified; Outlook/Yahoo placement untested — no legitimate test inbox available; monitor bounces + the report's per-domain counts).
- **SPF for bounce subdomain:** Gmail reported `spf=none` for `bounces@mail.skillzversity.com` although `dig TXT mail.skillzversity.com` returns `v=spf1 ip4:104.207.66.94 -all`. Re-save the record cleanly in Cloudflare (below) and re-check headers on the next direct mail; DMARC already passes via DKIM.
- **Permanent 5xx:** if Gmail/Yahoo/Outlook start hard-blocking the IP, mail bounces (visible in daily report) rather than auto-falling back; flip the kill-switch and let Brevo carry mail while reputation recovers.
- **Brevo quota:** fallback capacity is capped by Brevo Free 300/day until reset/upgrade; direct-primary removes that ceiling for normal operations.

## DNS still pending (Cloudflare, from direct-mail-dns-records-2026-12-15.md)

1. TXT `mail` → `v=spf1 ip4:104.207.66.94 -all` (re-save cleanly as one string; record exists but Gmail read `spf=none`).
2. TXT `server1` → `v=spf1 ip4:104.207.66.94 -all` (currently missing).
3. TXT `_dmarc` → replace with `v=DMARC1; p=none; rua=mailto:postmaster@skillzversity.com,mailto:rua@dmarc.brevo.com; ruf=mailto:postmaster@skillzversity.com; fo=1; adkim=r; aspf=r` (current: `v=DMARC1; p=none; rua=mailto:rua@dmarc.brevo.com`).
4. Google Postmaster Tools verification TXT (value shown by Google at postmaster.google.com for izuchrisa@gmail.com).

## Backups / rollback

- `/etc/exim.conf.local.bak-2026-12-15-direct-primary`, `/etc/mailhelo.bak-2026-12-15`, `sv-mailer.php.bak-2026-12-15-direct-primary` (in plugin dir), `/root/bin/direct-mail-report.sh.bak-2026-12-15`.
- Fastest rollback: either kill-switch above (no file restore needed). Full rollback: restore the two backups, `/scripts/buildeximconf`, restart Exim, set `route_mode` back to `brevo_primary`.
