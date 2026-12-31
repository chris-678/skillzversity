# Redactions

Secret scan run 2026-12-30 over the full staging tree before this snapshot push (previous scan 2026-12-29). Patterns covered: Stripe/Paystack live & test keys (`sk_live_`, `rk_live_`, `sk_test_`, `rk_test_`, `pk_live_`, `pk_test_`), Google API keys (`AIza…`) and OAuth client secrets (`GOCSPX-…`), Brevo keys (`xkeysib-…`), generic `sk-…` keys, GitHub tokens, AWS access keys, PEM private keys, credential assignments (`password`/`secret`/`api_key`/`token` = value), `Authorization`/`x-api-key` headers with literal values, WordPress salt/`DB_PASSWORD` defines, and database connection strings.

**Result: no secret values found.** All credential handling in the code is runtime-only (WordPress options / variables); the security reports deliberately reference credentials by location, never by value. The credential-assignment pattern hits were re-reviewed and are not stored secrets: a runtime-generated quiz token attribute, a course-visibility comparison, and a runtime-generated API-key prefix, all in LMS code. The new Aegis security must-use plugin (`sv-aegis.php`) and the updated backup plugin (`sv-backup`, backup storage moved outside the webroot) were reviewed in the 2026-12-30 scan: no credential values. The Eden mentor dashboard card must-use plugin (`sv-eden-dashboard.php`, pilot/admin-gated dashboard card reading its feature flag from server config; no credentials, no settings) was reviewed in the 2026-12-29 scan: no credential values. The admin dashboard tidy must-use plugin (`sv-admin-tidy.php`) and the direct-mail report script were reviewed in the 2026-12-27 scan: no credential values. The LinkedIn Optimizer (`sv-linkedin-optimizer`) and Portfolio Builder (`sv-portfolio-builder`) plugins, the new cookie-consent, internal-view-exclusion and full-traffic must-use plugins (`sv-consent.php`, `sv-exclusion.php`, `sv-full-traffic.php`), and the updated Interview Practice Studio, Job Tracker, Resume Builder, Analytics, Guard, Mailer, SEO and theme code were reviewed for credential handling: keys are read from settings at runtime and no key values are stored in code. The single credential-assignment pattern hit in LMS replica code is a course-visibility comparison, not a stored secret. The Resume Builder plugin and Analytics Pro code (`sv-analytics` 2.0.0) were likewise reviewed line by line in the previous scan; the vendored JavaScript libraries shipped under `sv-resume-builder/assets/lib/` (PDF and zip libraries) contain no credentials. AI-provider names in LMS code (e.g. the Anthropic API endpoint and provider labels) are product integration code, not credentials; API keys are read from settings at runtime.

## Redactions applied (defense in depth)

Credential *identifiers* (usernames that form half of a credential pair) were replaced with placeholders even though no password/key values were present:

| File | Pattern type | Occurrences |
|---|---|---|
| `docs/build-report-phase1.md` | MySQL/FTP usernames | 1 |
| `docs/security-window2-2026-12-15.md` | Brevo SMTP login identifier | 1 |
| `docs/security-window2-2026-12-15.md` | MySQL/FTP usernames | 18 |

Neutral-wording scrubs were also applied to copied docs so the mirror carries no assistant branding (deployment-key, session and reply-monitoring wording, relative doc links; 2026-12-19: a connector connect URL in `docs/seo-audit-2026-12-15.md` replaced with neutral wording). On 2026-12-25 the same neutral wording was applied in the staging copies of `sv-full-traffic.php`, `sv-exclusion.php`, `sv-analytics` server-events code and `sv-portfolio-builder` script (internal QA/checks wording; the QA-account name pattern segment was renamed to match), so the mirror carries no assistant branding in code either. The live server files are unchanged.

## Reviewed, intentionally not redacted

- **Key suffixes** (e.g. Paystack public key "ends 1133", `pk_live_...1133`): last-4 fingerprints only; the full keys never appear.
- **Malware file hashes** (SHA-256/MD5 of quarantined backdoors in the security sweep): forensic identifiers, not credentials.
- **cPanel username in filesystem paths** (`/home/elajremo/…`): path component throughout the docs; the password never appears.
- **Chris's own email addresses** and site mailboxes (`info@`, `postmaster@skillzversity.com`): the repo owner's own contact points in his private repo. Public support contacts and community links that appear in the live email footer are likewise already public on the site.
- **WordPress usernames listed in the security sweep** (suspicious-account review): usernames only, no passwords or emails.
- **Attacker IP** (`45.61.187.50`): exfiltration endpoint from the June 2026 compromise, kept for the forensic record.
- **UI strings** containing the word "password" (show/hide toggles, form field names): no values.
- **GA4 measurement ID** in the build reports: a public tracking identifier rendered on site pages, not a credential. The sv-analytics code default is now empty (tracking off until an ID is entered in Settings); placeholder IDs in code (`G-XXXXXXXXXX`) are examples only.
- **Vendored JavaScript libraries** under `sv-resume-builder/assets/lib/` (PDF.js and JSZip, shipped with the plugin): third-party library code included so the mirrored plugin is complete as deployed; license headers retained in the files. No credentials.
