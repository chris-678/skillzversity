# Unpublished draft-linked products — 2026-12-15

Chris approved 2026-12-15 (19:02 NST): "Unpublish the 7 products tonight".
Reason: these 7 WooCommerce products were published and purchasable while their linked Skillzversity courses were still in draft status (including a $1 placeholder price and a 0-lesson course).

## Products set to draft (2026-12-15 ~19:05 NST)

| Product ID | Product | Price (USD) | Linked course ID | Course status |
|---|---|---|---|---|
| 11756 | Mastering Emotional Intelligence & Effective Communication | $1.00 | 10609 | draft |
| 11757 | Mastering Digital Marketing & SEO: A Complete Guide for Success | $150 | 10630 | draft |
| 11758 | Mastering Mental Health: A Holistic Approach to Well-being | $100 | 10651 | draft |
| 11759 | Cyber Psychology: Mastering Social Media Resilience for Public Figures & Parents | $250 | 10671 | draft |
| 11760 | Mastering Video Editing & Animation: A Structured Guide for Creatives | $300 | 10692 | draft |
| 11770 | UI/UX Design Essentials for Beginners | $15 | 11051 | draft (0 lessons) |
| 11777 | Business Intelligence with Microsoft Excel | $14.90 | 11268 | draft |

Linkage used: product meta `_sv_course_id` → course `sv_course` post status.
No prices, courses, or other products were changed. Nothing was deleted.

## Verification (logged-out, 2026-12-15)
- All 7 product URLs return 404.
- WooCommerce: all 7 `purchasable=no`, `visible=no`; cart add rejected ("Sorry, this product cannot be purchased.").
- Courses page lists the 15 public courses; zero mentions of the draft courses.
- Shop page: zero mentions of the unpublished products.
- Public product page (Data Analysis with Microsoft Excel) 200; cart add works.
- /checkout/ redirects to login (login-before-checkout intact).
- Counts after change: 15 published courses, 28 published products, 7 draft products.
- Object cache flushed; transients cleared.

## Reversal instructions
To republish any product (e.g., after its course is published and price confirmed):

```
ssh root@104.207.66.94
cd /home/elajremo/www.skillzversity.com
wp post update <PRODUCT_ID> --post_status=publish --allow-root
wp cache flush --allow-root
```

Or in wp-admin: Products → find the product → Quick Edit → Status: Published → Update.

Note: before republishing 11756 (Emotional Intelligence), set a real price — it is currently $1.00, believed to be a placeholder. Before republishing 11770 (UI/UX), the linked course has 0 lessons.
