# Skillzversity direct-mail setup — 2026-12-15

Goal (Chris, 2026-12-15): server sends email directly without Gmail rejections. Honest scope delivered: full best-practice direct-send stack + warmup started. Gmail acceptance is reputation-based — no setup can guarantee zero rejections on day 1; reputation is earned over the warmup below. Brevo remains primary for student-critical mail (password resets) until direct placement is proven.

## Audit (2026-12-15, via 8.8.8.8 + server)

| Check | Result |
|---|---|
| PTR 104.207.66.94 | `mail.skillzversity.com` ✓ |
| HELO | Was effectively `mail.skillzversity.com` via cPanel `/etc/mailhelo` (`*: mail.skillzversity.com`); made explicit per-domain |
| A records | mail + server1 → 104.207.66.94 ✓ |
| SPF (skillzversity.com) | Present: mx/a/ip4 + Brevo + Google includes, ~all ✓ |
| SPF (mail.skillzversity.com) | TXT visible via 8.8.8.8 but Gmail returned `spf=none` on test → re-save cleanly in Cloudflare (see DNS file) |
| SPF (server1.skillzversity.com) | Missing → record prepared |
| DKIM | `default` selector, 2048-bit RSA, signing works (Gmail: dkim=pass) ✓ |
| DMARC | `p=none`, rua only to Brevo → updated record prepared (add postmaster@ reporting) |
| TLS outbound | Gmail MX did **not** offer STARTTLS to this IP on 2026-12-15 (EHLO lacked STARTTLS — reputation-based withholding). Opportunistic TLS configured; deliveries succeeded plaintext. Monitor for STARTTLS appearing as reputation builds. Gmail bulk-sender TLS requirement applies at >5,000/day. |
| Blocklists | Clean: Spamhaus ZEN, Barracuda, UCEPROTECT 1/2, SpamCop, CBL, PSBL — no listings |
| Gmail rejections tonight | Reset-link mail: 554 5.7.1 "high probability of spam" (content+reputation on a cold IP). Plain test + "Password Changed" mail: 250 accepted. Some bounce-generated attempts showed 550-5.7.26 unauthenticated (empty-envelope SPF path) — addressed by HELO-domain SPF records. |
| Google Postmaster Tools | Not verifiable from server; registration is a Chris Google-account action (steps in DNS file) |
| Queue | 0 after tests |

## Fixes applied (server-side, additive — Brevo router + sv_mailer_settings untouched)

1. `/etc/mailhelo`: explicit `skillzversity.com: mail.skillzversity.com` + `mail.skillzversity.com: mail.skillzversity.com` (HELO = PTR = A, fully aligned). `/etc/mailips`: pinned `skillzversity.com: 104.207.66.94`.
2. Mailboxes created: `postmaster@skillzversity.com`, `bounces@skillzversity.com` (generated password stored root-only at `/root/.direct-mail-mailbox-pass`); forwarders `abuse@` and `postmaster@` → info@skillzversity.com (Gmail bulk guidelines expect monitored postmaster/abuse).
3. Direct warmup route in `/etc/exim.conf.local` (before the Brevo router, narrowly scoped):
   - Router `direct_warmup_router`: domains gmail.com/googlemail.com, sender postmaster@skillzversity.com only, gated by flag file `/etc/exim.direct_warmup.enabled` (currently enabled; delete the file to disable instantly).
   - Transport `direct_warmup_transport`: HELO mail.skillzversity.com, interface 104.207.66.94, DKIM d=skillzversity.com s=default (2048-bit), Return-Path `bounces@mail.skillzversity.com`, opportunistic TLS (Gmail not offering STARTTLS yet), `connection_max_messages=3`, `max_rcpt=1` (Gmail-friendly shaping).
   - Custom Gmail retry rules: cPanel's exim builder does not support an @RETRY@ section in exim.conf.local, so defaults apply (F,4h,5m; G,16h,1h,1.5; F,4d,8h) — acceptable backoff.
4. Backups: `/home/elajremo/recovery-2026-12-15-direct-mail/`.

## Day-1 verification (2026-12-15 22:58 UTC)

- Router selection verified (`exim -bt` → direct_warmup_router).
- 4 test messages from postmaster@ to izuchrisa@gmail.com: all **250 2.0.0 OK** from Gmail.
- Gmail placement: **INBOX** (CATEGORY_PERSONAL). Authentication-Results: `dkim=pass`, `dmarc=pass`, `spf=none` (mail-subdomain SPF re-save pending in Cloudflare — DKIM alignment carries DMARC meanwhile).
- Chris action: open the 3 "warmup day 1" messages, reply briefly, mark Not spam if needed.

## Warmup plan (14 days)

Volumes are Gmail-bound messages/day, sent only to engaged recipients (seeds who open/reply), content = real notifications + warmup mail from postmaster@. Ramp only while: bounce rate <2%, Gmail spam rate <0.1% (Postmaster Tools), zero 554s. Any 554 day → hold or step back one level.

| Day | Date (2026-12) | Gmail volume cap | Mail types |
|---|---|---|---|
| 1 | 15 | 5 | Seed tests to Chris (done: 4 delivered, inbox) |
| 2 | 16 | 10 | Seeds only |
| 3 | 17 | 20 | Seeds + admin notifications |
| 4 | 18 | 30 | Seeds + low-volume transactional to engaged Gmail users |
| 5 | 19 | 50 | Transactional slice grows |
| 6 | 20 | 75 | " |
| 7 | 21 | 100 | Review Postmaster Tools before continuing |
| 8 | 22 | 150 | Add course-completion notifications (Gmail recipients) |
| 9 | 23 | 200 | " |
| 10 | 24 | 300 | " |
| 11 | 25 | 450 | " |
| 12 | 26 | 650 | " |
| 13 | 27 | 900 | " |
| 14 | 28 | 1,200 | Review: if clean, begin moving non-reset transactional mail direct |

Rules: never route password resets direct until placement is proven (target: after day 14 review with spam rate <0.1% and STARTTLS offered). Newsletter/bulk stays on Brevo/MailPoet route regardless — direct route is for transactional. Real warmup needs more engaged Gmail seeds than one inbox: add 10–20 opted-in student/staff Gmail addresses to the seed list (Chris to supply/approve), otherwise effective volume stays tiny and reputation builds slowly.

Scripts prepared (workspace hidden_files, ready to install on server): `direct-warmup-send.sh` (ramp sender with automatic pause after any 554 day; seed list `/etc/direct-warmup-seeds`, start date `/etc/direct-warmup-start`) and `direct-mail-report.sh` (daily exim/Gmail health report to /home/elajremo/mail-reports/ + emailed summary). Server cron installation of these two scripts was not completed in this run — install step: copy to /root/bin/, chmod +x, add root crontab entries (report 07:05 UTC, warmup 14:10 UTC).

## DNS

Cloudflare is authoritative; no API token on server. Exact records + Postmaster steps: [direct-mail-dns-records-2026-12-15.md](sandbox://workspace/goals/skillzversity-custom-lms/files/direct-mail-dns-records-2026-12-15.md). Key items: re-save `mail` SPF, add `server1` SPF, DMARC rua/ruf to postmaster@, Postmaster Tools TXT.

## What remains Chris/provider-side

1. Cloudflare: apply the 3 DNS records above (5 minutes) — or approve a browser task with his Cloudflare login.
2. Google Postmaster Tools: register skillzversity.com, add the verification TXT, verify (steps in DNS file).
3. Gmail engagement: open/reply to warmup messages; supply 10–20 engaged Gmail seed addresses if available.
4. No PTR/provider ticket needed — HELO was aligned server-side to the existing PTR.

## Honest timeline

- Days 1–7: low-volume direct mail to engaged Gmail recipients should inbox (day 1 already did). Reset-link content will still risk 554s — keep resets on Brevo.
- Weeks 2–4: with clean metrics, transactional mail (receipts, completions, notifications) can move direct gradually; STARTTLS should start being offered as IP reputation improves.
- "Unlimited" direct sending is not a real target: Gmail bulk rules (auth, <0.3% spam rate hard ceiling, TLS, one-click unsubscribe for bulk) apply at scale regardless of route. Realistic end-state: direct route carries transactional volume (hundreds–low thousands/day) reliably; Brevo (or another relay) remains the safety net and newsletter route.

## Warmup automation installed (2026-12-15 23:01 UTC)

Scripts installed on server (from goal hidden_files, with two safety refinements noted below):

- `/root/bin/direct-warmup-send.sh` (755) — 14-day ramp sender. Day counter from `/etc/direct-warmup-start` = **2026-12-15** (Day 1 today; Day 2 = Dec 16, cap 10). Seed list `/etc/direct-warmup-seeds`: izuchrisa@gmail.com only (add engaged seeds as Chris supplies them; per-seed volume capped at 20/day). Log: `/var/log/direct-warmup.log`.
- `/root/bin/direct-mail-report.sh` (755) — daily health report to `/home/elajremo/mail-reports/` + emailed summary to info@.

Root crontab entries (server runs UTC; crontab backup at `/tmp/crontab.bak.2026-12-15`):

```
5 7 * * * /root/bin/direct-mail-report.sh >> /var/log/direct-warmup.log 2>&1
10 14 * * * /root/bin/direct-warmup-send.sh >> /var/log/direct-warmup.log 2>&1
```

Refinements vs the prepared scripts (disclosed):

1. **Flag-file gate in the sender**: script now exits immediately if `/etc/exim.direct_warmup.enabled` is absent (same gate as the exim router), so deleting the flag stops both routing and sending.
2. **Pause-on-554 scoped to the warmup route**: the prepared script counted *all* Gmail 554s in the log; Dec 14–15 554s came from `dkim_remote_smtp` (pre-setup root mail + reset-link mail), while the warmup route itself is 5/5 accepted. Pause now triggers only on `T=direct_warmup_transport` 554s from yesterday; the daily report still counts all 554s for visibility. Any warmup-route 554 day still pauses the next day's send entirely.
3. **Test mode** `WARMUP_TEST=1`: sends exactly 1 message to the first seed, no pacing sleep (used for verification below; cron never sets it).
4. Report script date greps anchored to line start (`^$DAY`).

Verification (2026-12-15 23:01 UTC):

- Flag gate proven: with flag temporarily removed, test run logged `SKIPPED: flag file … absent` and sent nothing; flag restored.
- Test send: `WARMUP_TEST=1` → log `day=1 cap=5 seeds=1 sent=1`; exim: `1xdbWT-00000001TFy-1Q7X => izuchrisa@gmail.com R=direct_warmup_router T=direct_warmup_transport H=alt2.gmail-smtp-in.l.google.com C="250 2.0.0 OK …"` — Gmail accepted. (Day-1 total now 5: 4 earlier + 1 test.)
- Report script run once: wrote `/home/elajremo/mail-reports/direct-mail-2026-12-14.txt` (Dec 14: 1 direct delivery, 60×550 + 1×554 rejections pre-setup, 19 bounce files, STARTTLS not offered yet, queue 0); summary email accepted by Brevo (`250 2.0.0 OK: queued` via brevo_gmail_router).
- Brevo untouched: `exim -bt -f info@skillzversity.com izuchrisa@gmail.com` → `brevo_gmail_router / brevo_smtp_transport`; postmaster@ → `direct_warmup_router`. Queue 0. No changes to `/etc/exim.conf.local`, `sv_mailer_settings`, or Brevo credentials in this install.

Current warmup state: **Day 1 of 14, cap 5/day, 1 seed**. Next automated send: Dec 16 14:10 UTC (Day 2, cap 10 — with 1 seed, per-seed cap 20 means 10 messages to izuchrisa@gmail.com unless more seeds are added). Next report: Dec 16 07:05 UTC. Ramp pauses automatically after any warmup-route 554 day; deleting `/etc/exim.direct_warmup.enabled` stops everything instantly.
