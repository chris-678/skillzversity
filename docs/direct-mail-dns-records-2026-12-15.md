# Skillzversity direct-mail DNS records — 2026-12-15

DNS authority: Cloudflare (lakas.ns.cloudflare.com / sneh.ns.cloudflare.com). No Cloudflare API token was found on the server, so apply these in Chris's Cloudflare dashboard (or via a later browser task with his login). All records below are additive/corrective; none breaks Brevo sending.

## Already correct (verified 2026-12-15 via 8.8.8.8)
- PTR for 104.207.66.94 → `mail.skillzversity.com` (provider-set; now matches HELO)
- A `mail.skillzversity.com` → 104.207.66.94; A `server1.skillzversity.com` → 104.207.66.94
- MX `skillzversity.com` → 10 mail.skillzversity.com
- SPF `skillzversity.com`: `v=spf1 +mx +a +ip4:104.207.66.94 include:spf.brevo.com include:_spf.google.com ~all`
- DKIM `default._domainkey.skillzversity.com`: 2048-bit RSA (cPanel key, matches server private key)
- Brevo DKIM CNAMEs `brevo1._domainkey` / `brevo2._domainkey` present

## Records to add / fix in Cloudflare

### 1. SPF for the bounce/HELO subdomain (verify exact value)
Gmail reported `spf=none` for `bounces@mail.skillzversity.com` on the 2026-12-15 test even though a TXT was visible via 8.8.8.8 — re-save it cleanly as a single TXT string:
- Type: TXT · Name: `mail` · Content: `v=spf1 ip4:104.207.66.94 -all` · TTL: Auto · Proxy: DNS only (TXT is never proxied)

### 2. SPF for the server hostname (HELO fallback / Message-ID domain)
- Type: TXT · Name: `server1` · Content: `v=spf1 ip4:104.207.66.94 -all`

### 3. DMARC — add reporting to your own monitored mailbox (keep p=none for now)
Replace the current `_dmarc` TXT (`v=DMARC1; p=none; rua=mailto:rua@dmarc.brevo.com`) with:
- Type: TXT · Name: `_dmarc` · Content: `v=DMARC1; p=none; rua=mailto:postmaster@skillzversity.com,mailto:rua@dmarc.brevo.com; ruf=mailto:postmaster@skillzversity.com; fo=1; adkim=r; aspf=r`
- After 2–4 weeks of clean alignment reports (DKIM pass + SPF pass on direct mail), step up to `p=quarantine; pct=25`, then `p=quarantine`, then consider `p=reject`.

### 4. Google Postmaster Tools verification (Chris action)
1. Go to postmaster.google.com signed in as izuchrisa@gmail.com → Add domain `skillzversity.com`.
2. Google shows a TXT value like `google-site-verification=XXXX`. Add it in Cloudflare:
   - Type: TXT · Name: `@` · Content: the exact value Google shows.
3. Click Verify in Postmaster Tools. Then monitor: spam rate (keep <0.1%), domain/IP reputation, authentication pass rates, TLS encryption %.

### 5. Optional hardening (after warmup proves out)
- TLS-RPT: TXT `_smtp._tls` → `v=TLSRPTv1; rua=mailto:postmaster@skillzversity.com`
- MTA-STS: TXT `_mta-sts` → `v=STSv1; id=20261215` plus an HTTPS policy file at https://mta-sts.skillzversity.com/.well-known/mta-sts.txt (needs a small subdomain vhost — add it server-side once the TXT is live).
- BIMI (logo in Gmail): requires DMARC p=quarantine/reject + a VMC/CMC certificate (paid) — skip until DMARC enforcement.

## Notes
- No PTR change is needed: HELO was aligned to `mail.skillzversity.com` server-side (/etc/mailhelo + warmup transport), matching the existing PTR.
- Keep the Brevo SPF include and Brevo DKIM CNAMEs — Brevo remains the primary route for student-critical mail until direct placement is proven.
