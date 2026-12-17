# Email footer upgrade + order-complete dedupe verification — 2026-12-16

## Task A — Rich professional footer (live)

**Footer contents (every transactional email):**
- Skillzversity — "Learn the skills the future pays for."
- Online — serving learners worldwide (from the Contact page; no street address is published, so none invented)
- Student support: support@skillzversity.com
- General enquiries: info@skillzversity.com · Partnerships: sales@skillzversity.com (both from Contact page)
- Phone: 647-876-6350 (Chris-confirmed public support number) · skillzversity.com · Browse courses
- Centred row of 7 coloured brand icons on white discs (visible on navy), each linked, with alt text:
  - Facebook https://www.facebook.com/skillzversity
  - Instagram https://www.instagram.com/skillzversity_/
  - X https://x.com/SKILLZVERS36774
  - LinkedIn https://www.linkedin.com/company/skillzversity/
  - YouTube https://www.youtube.com/@skillzversity-on
  - Telegram https://t.me/+BQioNHPw1a03ZDM0
  - Discord https://discord.gg/GhXTtCu7x
  - **TikTok: URL missing** — no TikTok link exists in site settings, theme footer, or homepage HTML (TikTok posting was still pending login). Icon omitted rather than guessing a URL; add the handle and it drops straight into the SOCIALS list.
- "Follow Skillzversity and join the community" caption, why-line, copyright small-print.
- Plain-text part lists the same contacts + all URLs as text.

**Icons:** Simple Icons brand artwork (Facebook #0866FF, Instagram full gradient, X black brand mark, LinkedIn #0A66C2, YouTube #FF0000, Telegram #26A5E4, Discord #5865F2), rendered 96×96 PNGs on white discs, hosted locally at `wp-content/uploads/email-icons/` (https://skillzversity.com/wp-content/uploads/email-icons/{facebook,instagram,x,linkedin,youtube,telegram,discord}.png) — no third-party CDN dependency in sent mail.

**Implementation:** `EmailDesign::footer_html()` / `footer_text()` / `SOCIALS` in sv-mailer design class; shell + plain part + `woo_footer_text` use them; theme `woocommerce/emails/email-footer.php` calls `footer_html()`. Also forced https on icon + logo URLs (CLI-generated mail had produced http:// image URLs). php -l clean, cache flushed.

**Verification:** test sends to Chris's Gmail only (izuchrisa+svfootertest@gmail.com plus-alias of his inbox; bare address already belonged to his `chuks` account so a test user needed the alias). Mail log ids 1124–1131 all `sent`; Exim log shows direct-route 250 OK deliveries to Gmail. Screenshot renders of the exact sent HTML inspected — icons coloured/clickable, footer complete (screenshots: ~/workspace/email-footer/shots/reset-footer.png, order-footer.png; note: local render inlined icon data-URIs for the screenshot only because the sandbox browser couldn't fetch remote images — production mail uses the hosted https URLs, verified 200 via curl). Test user/order deleted.

## Task B — Order-complete dedupe (verified)

`email_student_order_completed=0` confirmed effective. Test order #11869 → processing → completed produced exactly ONE order-complete email to the customer: Woo's "Your order is complete — #11869" (mail log id 1130). No SV "Order Completed" notice fired. Mail-log sequence for the test: verification (1124), enrolment (1125), instructor notice (1126, inherent to enrolment test), SV admin new-course-order (1127), Woo admin new order (1128), Woo processing (1129), Woo completed (1130), password reset (1131). Test order/user cleaned up.

## Rollback
Backups: `/home/elajremo/recovery-email-footer-20261216/` (class-sv-email-design.php, email-footer.php). Restore + `wp cache flush`. Icons can stay (harmless) or delete `wp-content/uploads/email-icons/`. Dedupe rollback: set `email_student_order_completed` back to 1 in sv_lms_settings.
