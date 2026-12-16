# Redactions

Secret scan run 2026-12-15 over the full staging tree before first push. Patterns covered: Stripe/Paystack live & test keys (`sk_live_`, `rk_live_`, `sk_test_`, `rk_test_`, `pk_live_`, `pk_test_`), Google API keys (`AIza…`) and OAuth client secrets (`GOCSPX-…`), Brevo keys (`xkeysib-…`), generic `sk-…` keys, GitHub tokens, AWS access keys, PEM private keys, credential assignments (`password`/`secret`/`api_key`/`token` = value), `Authorization`/`x-api-key` headers with literal values, WordPress salt/`DB_PASSWORD` defines, and database connection strings.

**Result: no secret values found.** All credential handling in the code is runtime-only (WordPress options / variables); the security reports deliberately reference credentials by location, never by value.

## Redactions applied (defense in depth)

Credential *identifiers* (usernames that form half of a credential pair) were replaced with placeholders even though no password/key values were present:

| File | Pattern type | Occurrences |
|---|---|---|
| `docs/security-window2-2026-12-15.md` | Brevo SMTP login identifier | 1 |
| `docs/security-window2-2026-12-15.md` | MySQL usernames (live, staging, preview installs) | 8 |
| `docs/build-report-phase1.md` | MySQL username (staging) | 1 |

## Reviewed, intentionally not redacted

- **Key suffixes** (e.g. Paystack public key "ends 1133", `pk_live_...1133`): last-4 fingerprints only; the full keys never appear.
- **Malware file hashes** (SHA-256/MD5 of quarantined backdoors in the security sweep): forensic identifiers, not credentials.
- **cPanel username in filesystem paths** (`/home/elajremo/…`): path component throughout the docs; the password never appears.
- **Chris's own email address** (`izuchrisa@gmail.com`) and site mailboxes (`info@`, `postmaster@skillzversity.com`): the repo owner's own contact points in his private repo.
- **WordPress usernames listed in the security sweep** (suspicious-account review): usernames only, no passwords or emails.
- **Attacker IP** (`45.61.187.50`): exfiltration endpoint from the June 2026 compromise, kept for the forensic record.
- **UI strings** containing the word "password" (show/hide toggles, form field names): no values.
