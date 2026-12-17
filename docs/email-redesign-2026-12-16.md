# Skillzversity transactional email redesign — 2026-12-16

Chris's brief: "our email looks extremely dry" → genuinely professional transactional mail.

## What changed

**New shared design system** — `sv-mailer/includes/class-sv-email-design.php` (`Skillzversity\Mailer\EmailDesign`), registered from `sv-mailer.php`:
- One branded shell for every transactional email: navy header band (`#0A1F44`) with the Skillzversity logo (light-text lockup, alt text), orange accent rule, white card on warm `#FBFAF6`, clean sans-serif hierarchy, short left-aligned lines, one primary blue CTA button with copy-paste fallback link, support line, "Warm regards, Team Skillzversity" sign-off, navy footer (tagline "Learn the skills the future pays for.", website/courses/Telegram/support links, "why you received this" line, copyright).
- Every HTML email ships a professional plain-text alternative (AltBody), preheader text, 600px max width, inline CSS, dark-mode tolerant colours.
- From identity: "Skillzversity" (sv-mailer already forced this; WooCommerce sender corrected from `SKILLZVERSITY <izuchrisa@gmail.com>` to `Skillzversity <info@skillzversity.com>` for DKIM alignment).

**Templates redesigned (subjects):**
- Password reset → "Reset your Skillzversity password" (reassuring copy, real 24-hour expiry stated, "if this wasn't you" line; reset URL extracted from core message so keys/links render identically).
- New account (user) → "Welcome to Skillzversity — your route starts here" with account details table + set-password CTA; admin notice → "New Skillzversity account: {name}".
- Email verification → "Confirm your Skillzversity email address".
- Registration welcome (student + instructor variants) → same welcome subject/heading, career-framed copy.
- Course enrolment → "Enrolment confirmed: {course}" with course/access/certificate details table and "Start lesson one" CTA.
- All other SV notifications (completion, certificates, Q&A, etc.) inherit the new shell + plain-text part automatically via `SV_P2_Notifications::template()`/`send()`.
- WooCommerce (theme overrides in `skillzversity-theme/woocommerce/emails/` + `plain/`): customer processing → "Your order is confirmed — #{n}"; completed → "Your order is complete — #{n}"; admin new order → "New order #{n} — {total}"; refunded → "Your refund for order #{n}". Professional intro copy, one CTA each (dashboard / view order), tidy navy-headed order tables with totals, support + sign-off, branded footer. Email type set to multipart for all Woo emails; brand colours/logo set in Woo email options; stock "Thanks for using…" additional content removed.

## Verification (against Chris's professional checklist)
- Test sends delivered and logged `sent` in `wp_sv_mail_log` via the direct-primary route: password reset, verification, welcome, new-account (user+admin), enrolment, Woo processing/completed/new-order/refunded (test orders #11853–#11864, all deleted after; temp user deleted).
- Rendered screenshots inspected (headless Chromium of the exact sent HTML): logo header with proper spacing ✓, headline hierarchy ✓, short left-aligned body ✓, one primary CTA ✓, tidy order table with totals ✓, support line ✓, complete footer with why-line ✓, no emoji ✓, consistent capitalisation/formatting ✓.
- Plain-text parts inspected: structured, branded, descriptive links ✓ (Woo plain templates overridden to match; footer filter replaces "Built with WooCommerce").
- Reset link verified end-to-end: lands on the "Reset Password" form (HTTP 200) ✓. Order/dashboard links absolute https ✓.
- Subjects clean and specific ✓; From name "Skillzversity" throughout ✓.

## Test-scope honesty notes
- The real password-reset trigger for account `chuks` delivered to that account's own email (chrisaham2@gmail.com, Chris's account) — inherent to testing the real flow.
- The enrolment test also fired the instructor "New enrolment" notice to the course instructor's inbox (awesome8emmanuel@gmail.com). The test enrolment was for a since-deleted temp user; no students/customers were mailed. Flagging so Chris can reassure the instructor if asked.
- SV's own order-completed notification ("Order #{n} complete — your courses are ready") also fires alongside Woo's completed email (pre-existing behaviour, now in the new shell). Chris may later choose to disable one via Settings → Email toggles.

## Rollback
Backups: `/home/elajremo/recovery-email-redesign-20261216/` (original sv-mailer.php, notifications, registration, verification + Woo options before). Rollback: restore those files, delete `sv-mailer/includes/class-sv-email-design.php` + the theme `woocommerce/emails/` overrides, restore Woo email options from `woo-options-before.txt`, `wp cache flush` (Woo caches template paths — flush required for overrides to take effect).
