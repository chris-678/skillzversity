# Aegis Security Agent - Implementation Report 2026-12-29

Chris order: a security agent that actively protects, much more than
Wordfence; Wordfence may be deleted only after the replacement is proven.
WooCommerce updates were handled in a separate parallel task; Aegis did not
update WooCommerce and its executor refuses WooCommerce update approvals.

## Access

- Dashboard: https://skillzversity.com/security/ - sign in with the normal
  Skillzversity admin account (or Google in the future native app). Tabs:
  Overview, Incidents, Approvals, Inventory, Chat with Aegis, Rules and
  breaker (kill switch + per-rule modes + one-tap unblock), Audit.
- Unauthenticated visitors are redirected to login; the API returns 403
  login_required. Verified live.
- State/config/audit outside webroot: /home/elajremo/security-agent/
  (mode active, all 8 rules in block mode at handover).

## Implemented and live

1. Mu-plugin guard wp-content/mu-plugins/sv-aegis.php (early load, hourly
   self-integrity hash check, fail-open with error log if library missing).
2. Login protection: progressive lockout account+IP+fingerprint (5 fails =
   15 min, then 1h, 6h cap; admin accounts cap 15 min per IP+fingerprint so
   Chris is never locked out globally), IP-aggregate credential-stuffing
   lock (25 fails across accounts), admin-account lockout incidents,
   one-tap unblock. Cloudflare CF-Connecting-IP trusted only when the peer
   is a Cloudflare range; Cloudflare edge IPs can never be blocked.
3. Registration spam: Dec 29 patterns scored (casino_/astrologiy_/
   fizicheskaya ohrana coded usernames, 10-char gibberish, generated and
   repeated names, junk a@a.com, disposable domains). 70+ rejected at
   registration_errors (covers LMS form, core form, WooCommerce), 45-69
   quarantined after creation (role removed, restore/delete approvals).
   Honeypot + timing added to the core form; the LMS form already had its
   own honeypot/time-trap and disposable/bot-name checks.
4. WAF + rate limits on sensitive endpoints (nopriv ajax, REST, login,
   register, checkout, wp-admin): SQLi/XSS/traversal/RCE payload patterns
   blocked, per-rule block/log/off. Payment webhooks, social callbacks,
   Eden/Amara/Store/Mail/Studio paths allowlisted; career-tool guest
   actions log-only with a higher rate limit so students pasting code or
   resume text are not blocked. Logged-in admins and allowlisted IPs exempt.
5. Uploads: script/executable extensions blocked including double
   extensions; collector scans uploads and auto-quarantines executable
   files outside the webroot with restore approvals.
   First live scan quarantined 4 legacy Sucuri PHP files from
   wp-content/uploads/sucuri/ (still quarantined, restore approvals pending
   Chris decision). 18 protective placeholder files (empty index.php/html,
   .htaccess) were false positives in the first scan, were restored the
   same hour, and the scanner now skips placeholders and handler-free
   .htaccess files.
6. File integrity: baseline of 128 custom-code files (mu-plugins, sv-guard,
   LMS plugin, agents/eden/store/mail-app/studio/security standalone apps,
   wp-config.php, .htaccess). Drift creates incidents + accept-baseline
   approval. Proven live: the collector detected the Aegis api.php redeploy
   as changed=1 before the baseline was accepted.
7. Drift watch: new administrator, role escalation to administrator, plugin
   activation/deactivation, and critical option changes (siteurl, home,
   admin_email, users_can_register, default_role, theme, active_plugins)
   alert immediately; disable-user approvals queued for admin creation and
   escalation. Owner/self can never be disabled by the executor.
8. Update management across the account: Skillzversity, Elajuase, Strip of
   Gaza, QA staging inventoried as WordPress 7.2; Heroes demo, WCCRM, EMN
   and izuchukwu.ca labelled standalone/static (no wp-config). Official
   wordpress.org changelog fetched per update, security-keyword severity
   triage (labelled unverified when no changelog exists, e.g. custom
   plugins). 9 plugin updates queued as approvals with snapshot-before-
   update and rollback-on-failure, including divisero 1.0.4 to 1.0.5 on
   Skillzversity and QA. QA WooCommerce 11.4.1 to 11.4.2 is queued but
   flagged handled-separately and the executor refuses it. Core updates
   queue but execution stays manual until an off-server backup is proven.
9. Backups: UpdraftPlus 3.0 GB in wp-content/updraft and SV backups 1.1 GB
   in uploads/sv-backups detected in the webroot with recency/size;
   move-outside-webroot approvals queued (rename, reversible, nothing
   deleted). Heroes and WCCRM backup cron logs flagged stale/failing.
   No proven off-server backup yet - still the biggest recovery gap.
10. Posture collectors: disk 69%, SSL expires 2027-02-03 (34 days at
    handover), SPF softfail ~all, DKIM selector default present, DMARC
    p=none monitor-only (incident raised), 4 admins, 820 users,
    registration open and guarded, Wordfence wafStatus learning-mode
    confirmed from its config table. CSF deny list, lfd log and SSH log are
    root-only and not readable by the agent user; labelled as gaps, not
    guessed. Mail queue count unavailable to the agent user.
11. Mail digest watch: postmaster subjects relevance-filtered (headers
    only, DMARC aggregate noise excluded); only actionable/update subjects
    become incidents.
12. Approvals: typed allowlist only (block/unblock, quarantine/restore
    file, disable/restore user, delete quarantined user, update plugin,
    toggle rule, kill switch, accept baseline, move backups), atomic claim,
    idempotent creation, 7-day expiry, before/after/rollback recorded.
13. Chat: Gemini retry/fallback (same model ladder as Amara) grounded in
    status/incidents/approvals evidence, plain-text no-asterisk cleaner,
    deterministic degraded reply when the brain is unavailable. Key read
    server-side from the existing sales-agent key file, never copied.
14. Audit: append-only hash-chained log, verified intact at handover
    (280 entries). Alerts feed server-side; watermark at
    ~/workspace/security-agent/security-alerted.json.
15. Collector on system cron (not WP-Cron): quick every 15 min, full
    hourly at minute 7. Silent when clean; findings deduped by fingerprint.
16. Native app contract: stable JSON API plus Google app login endpoint
    /security/google-app-login.php (owner allowlist, PKCE-style challenge,
    deep link security://auth) for package com.skillzversity.security.
    Config action verified live (google_configured true). Contract in
    README.md. Native app itself not built in this step.

At handover: 15 open incidents (4 quarantined Sucuri files, 2 webroot
backup exposures, 2 backup cron warnings, DMARC p=none, 6 security-keyword
update notices) and 15 pending approvals. Nothing destructive has run.

## Tested

- Synthetic suite tests/run.php: 46 passed, 0 failed. Covers Dec 29 spam
  patterns rejected/quarantined, 8 legitimate Nigerian/Canadian identities
  passing clean, SQLi/XSS/traversal detection, clean text passing, webhook
  and career-tool allowlists, upload script and double-extension blocking,
  Cloudflare IP trust and spoof rejection, refusal to block Cloudflare
  edges, rate limiting, progressive admin lockout capped at 15 min, owner
  on another IP unaffected, one-tap unblock, credential-stuffing IP lock,
  typed/idempotent/atomic approvals, audit hash chain, incident dedupe,
  plain-text cleaner, changelog severity, kill-switch persistence.
- Live benign checks with QA header: homepage, courses, register 200;
  checkout, Eden, Amara, Store, security dashboard 302 to login as
  expected; API unauthenticated 403 login_required; Google app-login
  config live. Site stayed up through mu-plugin activation.
- Live collector: baseline created (128 files), integrity drift detected,
  uploads scan quarantined real legacy PHP, inventory and changelog triage
  produced the approval queue above, posture values verified against audit.

## Limitations and not yet proven

- Live attack simulations (malicious payload POST, login-throttle test
  account, script-upload POST, spam registration POST, kill-switch flip,
  non-admin and bad-nonce API calls, admin chat round-trip) were not
  completed in this build run. The underlying logic is covered by the
  synthetic suite and the guard is live in block mode, but Chris or the
  parent agent should run the safe simulations before Wordfence deletion
  is considered. This is the main proof gap.
- Chat brain not live-tested with an admin session yet; degraded mode is
  deterministic and safe if Gemini fails.
- CSF/lfd/SSH signals unreadable by the agent user (root-only). Aegis
  reports the gap; server-layer blocking still runs independently.
- Changelog severity is keyword triage, not a vulnerability database.
  A high label means review first, not confirmed exploitable.
- No email/SMS alert sending yet; alerts live in the dashboard feed and
  incidents. Chris sees them when he opens Aegis or Muse surfaces them.
- Standalone apps (Eden/Amara/Store/Mail/Studio/Heroes/WCCRM) get file
  integrity coverage, not request-level WAF, same as Wordfence today.

## Wordfence replacement matrix

Wordfence today: 9.2.1 free, WAF learning-mode (not blocking, confirmed
live), no Extended Protection, rate limiting off, scans about every 3 days,
login lockout 20/240, no 2FA enrolled, captcha off.

- WAF blocking: Wordfence not blocking at all today. Aegis blocks generic
  SQLi/XSS/traversal/RCE patterns now. GAP: Wordfence has a large curated
  signature ruleset and virtual patching for known plugin vulnerabilities;
  Aegis has generic patterns only. This is the biggest replacement gap.
- Rate limiting: Wordfence off. Aegis active per endpoint. Proven by
  synthetic tests; live simulation pending.
- Login lockout: Aegis stricter and progressive, plus sv-guard hidden
  login 5/15. Stronger than current Wordfence settings.
- Registration spam: Aegis pattern scoring + quarantine. Wordfence free
  has no equivalent. Aegis stronger.
- Upload protection: Aegis blocks and quarantines. Wordfence scans after
  the fact. Aegis stronger for this site.
- Malware/file scanning: Wordfence signature scan of core/plugins/themes
  against known-good hashes. Aegis baseline covers custom code and
  standalone apps only, no signature database, no known-good core/plugin
  comparison. GAP.
- Vulnerability alerts: Aegis inventories 4 WordPress sites with changelog
  triage and approval queue. Wordfence free alerts are single-site and
  delayed. Aegis broader, triage less authoritative. Partial.
- Live traffic and IP blocking UI: Wordfence has live traffic; Aegis has
  incidents/audit and temporary IP blocks, no live traffic view. Partial.
- 2FA: Wordfence Login Security can enforce it; nobody is enrolled. Aegis
  does not provide 2FA. GAP if Chris wants 2FA (recommended for 4 admins).
- Country blocking, comment spam: not in Aegis; Akismet covers comments.
  Minor gap.
- Email alerts: Wordfence emails; Aegis dashboard feed only. GAP until an
  alert channel is wired.
- Multi-site/account coverage, backup exposure, DMARC/SSL/disk posture,
  drift watch, approvals with rollback: Aegis only. Wordfence has none.

Verdict: NOT ready to delete Wordfence yet. Aegis already protects more
than the current Wordfence configuration in login, registration, uploads,
rate limiting and account-wide update management, but three gaps must close
first: (1) live attack simulations passed, (2) known-good core/plugin file
comparison or an accepted decision to rely on baseline + updates, and
(3) an alert channel Chris actually sees, plus a 2FA decision for admins.
Wordfence in learning-mode costs little meanwhile; keep it.

Wordfence export plan for deletion day: export settings from Wordfence
Tools, snapshot its config table values (wafStatus etc.) into the Aegis
audit, back up the plugin folder outside webroot, deactivate first and
observe one week with Aegis incidents reviewed, then delete plugin and
optionally its tables after a final backup. Rollback is reinstall +
import settings.

## Rollback for Aegis itself

- Pause: dashboard Rules tab, Paused (log only), or set mode paused in
  /home/elajremo/security-agent/config.json.
- Remove guard: delete wp-content/mu-plugins/sv-aegis.php. Site unaffected;
  sv-guard and Wordfence keep running.
- Remove dashboard: delete the security/ folder in the docroot.
- Collector: remove the two Aegis cron lines. State outside webroot can be
  archived; deleting it loses history only.
- Quarantined files restore via approvals; moved backups rename back.

## Next steps for Chris

1. Open https://skillzversity.com/security/ and review the 15 approvals.
   Suggested first taps: move both backup folders outside the webroot,
   then divisero update. Leave Sucuri restore approvals rejected unless
   those files are wanted.
2. Decide 2FA for the 4 admin accounts.
3. Approve live safe simulations, then re-judge Wordfence deletion.

## Update 2026-12-29 night: proof gaps closed (Aegis 1.1.0)

Chris order for this run: close the proof gaps before any Wordfence
deletion, strengthen the named gaps, re-run tests, and judge deletion
readiness honestly. Wordfence was not deleted or deactivated; it remains
active 9.2.1 in learning mode. Rollback backup of the pre-1.1.0 files is
outside the webroot at /home/elajremo/security-agent/rollback-pre-1.1.0-20261230-045912/.

### Strengthened

1. Curated WAF signature set expanded with normalization (repeated URL
   decoding, HTML entities, null bytes, SQL comment splicing both ways,
   MySQL conditional comments, JSON/magic-quote unescaping) across SQLi,
   XSS, traversal/LFI, RCE, XXE, PHP deserialization and WordPress exploit
   shapes (XML-RPC multicall/pingback/brute-force methods, known exploited
   ajax actions, option-update and role-escalation probes). Virtual patching
   on request shape: .env/.git/.aws/wp-config/composer/.htpasswd, SQL/bak/
   log/ini downloads, UpdraftPlus and sv-backups folders, phpMyAdmin/Adminer
   probes, PHP execution in uploads, author enumeration, REST user
   enumeration, unauthenticated REST writes to users/settings/plugins/
   themes, plugin/theme editors. Upload script check now runs on every path
   including allowlisted ones. Webhook allowlist narrowed: wc/v3 REST and
   generic oauth/callback are no longer blanket-allowlisted; only wc-api
   payment webhooks, WooPayments webhook, Store API guest checkout,
   social-login callback and standalone agent apps bypass. Raw JSON/XML
   bodies are inspected on REST/XML-RPC. Checkout ajax and comment posts are
   sensitive endpoints now.
2. Known-good scan in the collector (full hourly and collector.php scan):
   core checksums from api.wordpress.org, plugin checksums from
   downloads.wordpress.org/plugin-checksums, custom code through an expanded
   integrity baseline (445 files, up from 128: all sv-* plugins, LMS,
   Divisero, custom theme, mu-plugins, standalone apps), and PHP malware
   heuristics (eval-decode, superglobal execution/include, dynamic calls,
   known webshell names, upload-to-php, and review-level obfuscation).
   Wordfence's own signature files and the Aegis guard are excluded from
   heuristics and covered by checksums/baseline instead. First live run,
   about 18 seconds: core 7.2 with 3,541 files checked, 0 modified, 0
   missing core files, 0 extra PHP in wp-admin/wp-includes (586 optional
   bundled files absent, mostly the default theme and Akismet, reported as
   optional). Plugins verified clean against wordpress.org: WooCommerce
   11.4.2 (4,429 files), WooPayments 11.3.1 (1,111), Wordfence 9.2.1 (503),
   Stripe gateway 11.3.0 (247), Divisero 1.0.4 (189), Paystack 5.9.0 (33).
   Sixteen custom plugins are baseline-covered and labelled as such.
   Akismet and WPForms Lite directories have no main plugin file (leftovers)
   and are labelled unverified; heuristic scan still covers them. Malware
   heuristics scanned 8,907 PHP files: one initial critical was a false
   positive (the words require and a superglobal in a WPForms code comment);
   the pattern was tightened to statement position, the incident closed, its
   quarantine approval rejected, and the re-run found 0 critical, 0 review.
3. Critical email alerts wired and live: critical incidents only, server mail
   from postmaster@skillzversity.com to the WordPress admin address held only
   in live config outside the webroot, relevance-gated with fingerprint
   dedupe, 6-hour per-kind cooldown, 5-per-day cap, spam-score check, plain
   text and one dashboard link. Every attempt is queued in alert-queue.json
   and audited. Proof was dry-run queue entries plus one real delivery to the
   internal postmaster mailbox, verified in the mailbox; no test email was
   sent to Chris. Dry-run was then switched off, so the next critical
   incident emails Chris. Deliverability to his Gmail specifically is not
   yet proven; the first real critical is the test, and the queue records
   the outcome either way.
4. TOTP two-factor authentication implemented for admins: dashboard
   enrollment (manual secret entry, otpauth URI, 15-minute pending window),
   AES-256-GCM encrypted secret outside the webroot with a server-generated
   key file, 10 recovery codes stored only as hashes and consumed on use,
   replay protection, login challenge after password and email verification
   on the hidden login, WooCommerce and theme login forms, owner-only reset
   for a co-admin who loses their authenticator. Proven end to end with a
   synthetic admin (below), then the synthetic enrollment and account were
   removed. Nobody real is enrolled yet; Chris and the co-admins each enroll
   in Aegis, Rules tab. Enforcement stays opt-in until Chris turns it on.
   Gaps stated plainly: Google social login and application passwords do not
   pass through the TOTP challenge.

### Live safe simulations (all with QA header, synthetic accounts deleted)

- Payload POSTs blocked by Aegis with X-Aegis header and audit entries:
  SQLi tautology, role-escalation probe, XXE, PHP deserialization,
  traversal, virtual-patch probes for .env, .git, author enumeration, REST
  user enumeration, backup-folder and uploads-PHP paths. Classic UNION
  SELECT, svg-onload XSS, XML-RPC multicall and .php uploads were blocked
  earlier by the server layer (ModSecurity-style 403 with no Aegis header),
  which is defense in depth; Aegis patterns for those shapes are proven by
  the synthetic suite and by the career-tool log-only audit entry recording
  the union-select pattern. Script upload of a .js file was blocked by
  Aegis itself.
- Spam registration through the real LMS form: junk-email pattern rejected
  with no account created and a spam_registration incident; mid-score
  generated-name pattern created then quarantined with no role, then deleted
  through the Aegis delete-quarantined-user approval executor.
- Login throttle: five wrong passwords for a synthetic subscriber locked the
  account for that IP and fingerprint; the correct password was then refused
  with aegis_locked, the same account from another IP logged in fine, and
  one-tap unblock restored access. Because this QA egress IP rotates per
  request, the fixed-IP lock proof ran through the live WordPress sign-on
  stack server-side; HTTP login, unblock and re-login were also proven.
  Live QA found a real bug here: the lock check originally ran at
  authenticate priority 4 and a correct password overwrote the lock error.
  It now runs at priority 29, after core password auth and email
  verification and before 2FA, and already-locked attempts no longer extend
  the lock. sv-guard has the same early-priority pattern; Aegis enforcement
  no longer depends on it.
- Kill-switch rehearsal through the admin API: active blocked the test
  payload, paused logged without blocking, off passed it while the homepage
  stayed up, active blocked again. Config verified back to active with all
  11 rules in block mode.
- API access control: unauthenticated 403 login_required, synthetic
  subscriber 403 on API and dashboard gated, admin bad-nonce 403 bad_nonce.
- Admin chat round-trip: Gemini reply grounded in live evidence (active
  mode, incident and approval counts matching status, Wordfence still
  installed), plain text with no asterisks.
- Allowlist checks: Paystack and Stripe wc-api webhooks reached the gateways
  (signature rejection, no Aegis block), career-tool action with SQL text in
  a resume field was log-only, Store API products returned 200, Eden, Amara,
  Store, Mail and the Aegis dashboard stayed gated for guests without Aegis
  blocks.
- Student surfaces verified after every deploy and at the end: homepage,
  courses, dashboard, register, cart, my-account and login 200; checkout
  redirects guests to login as before; Store API 200.
- Synthetic suite: 99 passed, 0 failed (up from 46), covering the expanded
  WAF, virtual patching, alert relevance and dry-run, TOTP RFC vector,
  enrollment, replay and recovery, and malware heuristics.
- Cleanup: synthetic subscriber, admin and quarantined accounts deleted, 2FA
  record removed, locks unblocked, QA incidents closed (audit retains the
  proof), sv-guard lockout email restored on. One QA mistake disclosed: a
  simulation script briefly corrupted the sv_guard_settings option through
  shell quoting; it was restored to the plugin defaults (sv-login slug,
  5 attempts, 15 minutes, lockout email on), which match all observed
  behaviour. If Chris had customised sv-guard beyond defaults, those values
  would need re-entering. Audit chain intact at 568 entries before this
  report; 15 open incidents and 16 pending approvals remain, all pre-existing
  items (backups in webroot, backup crons, DMARC, security updates, the 4
  quarantined Sucuri files).

### Replacement matrix after 1.1.0

- WAF blocking: Aegis blocks a curated local signature set plus virtual
  patching, proven live; the server layer blocks classic payloads even
  earlier. Remaining gap: Wordfence's commercial signature feed and
  same-day virtual patches for newly disclosed plugin vulnerabilities.
  Aegis relies on generic shapes, the update queue and known-good scans.
- Rate limiting, login lockout, registration spam, upload protection: proven
  live and stronger than the current Wordfence configuration.
- Malware and file scanning: core and wordpress.org plugin checksums plus
  custom baseline plus heuristics now match the Wordfence free scan shape
  for this site. Remaining gap: no commercial malware signature database;
  custom code has baseline drift detection, not known-good comparison.
- Vulnerability alerts: account-wide inventory with changelog triage;
  still keyword triage, not a vulnerability database. Partial.
- Live traffic and IP blocking UI: incidents, audit and temporary blocks;
  no live traffic view. Partial, minor.
- 2FA: implemented and proven with a synthetic admin; real admins not yet
  enrolled, enforcement opt-in, social login and application passwords
  bypass the challenge. Gap until Chris and co-admins enroll.
- Email alerts: live for critical only, proven to the postmaster mailbox;
  first real critical proves Gmail delivery.
- Country blocking and comment spam: still not in Aegis. Minor gap;
  comment posts are payload-scanned and rate-limited, Akismet is only a
  leftover directory on this site.
- Multi-site coverage, backup exposure, posture, drift watch, approvals
  with rollback: Aegis only.

### Deletion readiness verdict

NOT ready to delete Wordfence yet, and it was not deleted. Every protection
Wordfence currently provides on this site (learning-mode WAF, 20/240 login
lockout, periodic scans, email alerts, optional 2FA) is now replaced and
proven in Aegis, and Aegis protects more in registration, uploads, rate
limiting, virtual patching, known-good scanning and account-wide updates.
Two things still need Chris, not code: (1) Chris and the co-admins enroll in
2FA, or Chris explicitly accepts running admins without it; (2) Chris
explicitly accepts the remaining Wordfence-only gaps (commercial signature
feed and same-day virtual patches, malware signature database, live traffic
view, country blocking) as accepted risk. After those two decisions, the
safe path is the export plan above: export settings, snapshot config, back
up the plugin folder outside the webroot, deactivate first and observe one
week of Aegis incidents, then delete. Deactivation risk is low because
Wordfence is not blocking anything today, but deletion before the two
decisions would be accepting gaps silently, which this report refuses to do.

### Next steps for Chris

1. Enroll in 2FA: Aegis dashboard, Rules tab, Start enrollment, add the
   secret to your authenticator, confirm with a code, save the recovery
   codes. Ask Awesome, Eberechi and Susan to do the same, then decide on
   enforcement.
2. Decide the accepted-gap question above. If accepted, approve the
   deactivate-and-observe week; deletion only after that week.
3. Existing approvals still wait: move both backup folders outside the
   webroot first, then the Divisero update. The 4 quarantined Sucuri files
   stay quarantined unless wanted.
