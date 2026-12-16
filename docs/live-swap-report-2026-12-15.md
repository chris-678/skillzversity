# Skillzversity live swap report — 2026-12-15

Tutor LMS Pro/TutorStarter → custom skillzversity-lms + skillzversity-theme on live skillzversity.com. Chris approved 2026-12-15 ("carefully"). Swap completed; maintenance off; new theme live.

## Result
- Live now runs skillzversity-theme + skillzversity-lms + sv-social-auth + sv-* plugins + WooCommerce + Paystack + Wordfence.
- Tutor stack, Elementor, ElementsKit Lite deleted; TutorStarter theme deleted. Tutor DB tables left in place for rollback safety.
- Rollback backup: `/home/elajremo/recovery-2026-12-15-live-swap/` (DB dump 271M, wp-content tarball 3.1G, active lists, migration scripts/logs). Keep until Chris confirms first real sale.

## Reconciliation (live actuals)
- Users: 1,206 wp_users rows (1,096 with roles; 110 pre-existing no-role accounts).
- Courses: 26 sv_course (15 published), lessons 667, quizzes 24.
- Enrollments 840; progress 6,395; certificates issued 66.
- Woo orders: 407 total, 323 completed = $15,811.59 (matches Tutor completed exactly). 38 trashed Tutor orders excluded pending Chris's decision.
- Earnings parity: user 1 = 225.00; user 4239 = 45,515.00.
- Reviews: 23 total, all 23 pending moderation.
- Products: 22 paid-course Woo products created on live at original Tutor prices/sale prices; all 15 published paid courses purchasable.

## Commerce
- Woo currency USD (matches Tutor prices).
- Paystack gateway enabled, live keys set, testmode off (masked check only). Nonzero checkout shows Paystack ("Debit/Credit Cards"). COD was enabled only for the test order and disabled after; available gateway now Paystack only.
- Cart/checkout/my-account/shop page IDs verified (cart 12, checkout 13, my-account 49, shop 46) with shortcodes restored.

## Verification
- HTTP 200: /, /courses/, course pages, /cart/, /login/, /register/, /dashboard/, /settings/, /teach/, /instructors/, /contact/, /my-account/, /shop/, /izuchrisa/, /sitemap.xml (16 course URLs), /certificate/SV-096JQH/. /checkout/ 302 with empty cart (normal). /about/ 301 → /about-us/ (pre-existing).
- Registration E2E: test user registered via /register/, verification link completed, verified flag set, auto-login to dashboard, header chip showed test user. Test user + test mailbox deleted after.
- Paid journey: 100% test coupon + COD test order completed ($0.00), auto-enrollment created (source woocommerce), course page showed Enrolled/Go to course, learn player loaded. Test order/coupon deleted, COD disabled.
- Free enroll: temporary free course enrolled via REST (200, enrolled=true), then deleted.
- AI: POST /wp-json/sv-lms/v1/ai/summarize returned 200 with real Gemini summary text for Power BI DAX lesson.
- Social: /login/ shows Continue with Google + Continue with Facebook + Create an account (OAuth not completed).
- Redirects: legacy lesson URL 301 → /learn/.../?item=...; /tutor-login/ → /login/; /student-registration/ → /register/. All 15 published Tutor course slugs match sv_course slugs.
- GA4: single gtag script + single config for G-TJZCJG3GDP on homepage. Hero verified: "Learn the skills the future pays for." with instructor subhead.
- Speed: origin TTFB ~1.50–1.79s homepage (5 runs) after Tutor/Elementor retirement, down from ~2.25–2.35s measured while they were still active; staging baseline was 0.58s. Autoload 244,901 bytes (pre-swap 263,169). No debug.log / no new fatals.
- Note: while Tutor was still active it hijacked the cart shortcode with its own empty-cart template; deactivating/deleting Tutor restored the Woo cart. Elementor footer markup also gone after retirement.

## Email side-effects (honest disclosure)
Migration + certificate backfill sent real mail through Brevo: 994 logged today (992 sent, 2 failed), including 842 "You are enrolled" emails to existing students, 66 certificate emails, 66 course-completed emails, 7 new-order admin emails, 3 verification emails (test). The test verification email was accepted by Brevo but had not arrived in the local test mailbox after ~40+ minutes (local Exim delivery itself works instantly); with ~994 sends today, Brevo's free-plan daily quota is the likely cause of delay. New registrants' verification emails may be delayed until the quota resets; watch the first real registration.

## Chris's remaining items
1. Change WP admin passwords (Chris, Eberechi, Susan) — still owed since the 2026-12-15 backdoor quarantine.
2. Moderate 23 pending reviews in the new admin.
3. Decide on the 38 trashed Tutor orders (excluded from migration).
4. Coupon decision: live migrated coupon is WORKSHOP2.0; sv-efsigwgm exists only on staging (rename/revive call).
5. Wordfence WAF timing decision.
6. Zoom/Meet/Classroom credentials if live classes are wanted.
7. Confirm first real sale, then the rollback backup can be retired.
8. Brevo: watch first new registration's verification delivery; consider a paid Brevo plan if volume stays high.
9. Optional: apply the same settings-leftover cleanup to staging (live was fixed; staging still carries the zeros).
