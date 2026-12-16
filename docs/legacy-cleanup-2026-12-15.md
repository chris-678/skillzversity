# Skillzversity Legacy-Page Cleanup — 2026-12-15

Approved by Chris 2026-12-15. Backup: `/home/elajremo/recovery-2026-12-15-legacy-cleanup/` (page/post/course JSON exports + .bak copies of `sv-legacy-redirects.php`, `class-sitemap.php`, `class-output.php`, `front-page.php`). Note: course originals are also preserved in WordPress revisions and in the legacy Tutor source posts.

## ⚠️ Security finding (urgent, found during cleanup)
A hidden file `wp-content/mu-plugins/.cache.php` (dated 2026-06-14, present on live **and** staging) hooked `wp_login` and sent the login name **and plaintext password** to an external server. WordPress loads dot-prefixed mu-plugins via scandir, so it was likely active. It has been **quarantined** (moved to `/home/elajremo/recovery-2026-12-15-legacy-cleanup/quarantine/`, chmod 000, both copies) and the site verified healthy (home 200). **Action needed:** treat every WordPress password used since ~June 2026 as compromised — the already-pending WP admin password changes (Chris, Eberechi, Susan) are now urgent; rotate salts again and run a full malware scan (Wordfence) for siblings.

## 1. Subscription / membership pricing
- `/subscription/` (1237) and `/membership-pricing/` (8468): unpublished (draft) + 301 → `/courses/`.
- No live internal links pointed to them (DB content, menus, postmeta checked; footer "Membership" menu item is a `#` placeholder).

## 2. Instructors page rebuilt — https://skillzversity.com/instructors/
Demo names (Devon Lane, Courtney Henry, Jane Cooper, Esther Howard) removed. Now lists the 3 real instructors tied to published courses:
- **Izuchukwu Christian** — Co-Founder, CEO & CTO (real photo, bio from his profile/About; teaches the 2026 Data Analytics Bootcamp).
- **Awesome Emmanuel** — Senior Instructor, Data Analysis & BI (real photo `Awesome-II.jpeg`, bio from his instructor profile; 13 courses listed with lesson counts).
- **Pawrat Technologies** — Graphic Design instructor (no photo on file → initials block, no generated face; honest course-derived bio; 1 course).
Each card links every course taught. Person JSON-LD schema for Chris added (jobTitle, worksFor, photo, sameAs FB/X/LinkedIn). Page is indexable again (removed `_sv_seo_noindex` + `'instructors'` from sv-seo's hardcoded noindex slug list), SEO title/description set, Elementor meta removed, template reset to default. Primary menu already linked here.

## 3. Legacy redirects (all verified 301 → final 200)
| From | To |
|---|---|
| /subscription/ | /courses/ |
| /membership-pricing/ | /courses/ |
| /our-team/ | /about-us/ (task said /about/; /about/ itself 301s to /about-us/, so direct target avoids a chain) |
| /about-us-2/ | /about-us/ |
| /hilltop-registration/ | /register/ |
| /instructor-registration/ | /teach/ (was 200 before; page drafted, redirect added) |
| /top-10-tech-skills-to-learn-and-monetize-in-2025/ | /top-10-tech-skills-to-learn-in-2026/ |
All six legacy pages are now drafts. Redirects live in `sv-legacy-redirects` mu-plugin (synced to staging).

## 4. Course body boilerplate removed
7 courses rewritten with specific 217–247-word descriptions (what you'll learn from the actual curriculum, projects, who it's for; careers framing; no invented outcomes; the old Excel "internship placement" claim removed):
- Data Analysis with Microsoft Excel (243w, 78 lessons/9 modules incl. Power Query, macros+AI, sales capstone)
- Business Intelligence with Power BI (247w, 21 lessons, real report projects, DAX, publishing)
- Business Intelligence with Tableau Desktop (222w, 27 lessons, 3 dashboard projects)
- Data Analysis with Python Programming (242w, 26 lessons, Pandas, 3 project works)
- Database Management with MySQL (233w, 46 lessons, joins/views/procedures/triggers)
- Financial Analysis & Reporting with SQL (227w, 42 lessons, P&L/balance sheet/ratios)
- Database Management Internship with SQL (217w, 17 internship-style tasks)
Legacy Tutor course/lesson posts scrubbed too. **Grep proof:** 0 "Teck" hits anywhere in wp_posts (any status); 0 case-sensitive "About Course" hits in published content.
- Bonus fix: 6 lessons linked downloads on the old `teck-skills.com` domain. Excel materials now point to the real migrated zip (200). PowerPoint materials + 5 Project-21 zips do not exist on the server (pre-existing loss) — dead links replaced with an honest note to email support@skillzversity.com; Chris may want to re-upload those files.

## 5. Homepage internal links
Added one contextual sentence in the Featured Courses section: "New here? Start with Data Analysis with Microsoft Excel… or Business Intelligence with Power BI…" (theme `front-page.php`, links resolve by slug lookup). Homepage link sweep: all internal links 200 (only `xmlrpc.php?rsd` 404s — pre-existing RSD endpoint, not a page link).

## 6. CEO post
"Meet the CEO and Co-Founder of Skillzversity" now links naturally to the Excel course + course catalogue (new paragraph after the Skillzversity-vision section). Verified live.

## 7. Top 10 Tech Skills refreshed to 2026
https://skillzversity.com/top-10-tech-skills-to-learn-in-2026/ (836 words, dated 2026-12-15; old slug 301s). Rewritten around AI productivity + data: AI workflows, Excel, Power BI/Tableau, SQL, Python, financial analytics, marketing analytics, no-code, cybersecurity, content/teaching. Removed unverifiable claims ("highest-paying", fake course offers like "Cloud for Beginners"); links only real courses (Excel, Power BI, DAX Projects, MySQL, SQL Internship, Python, Financial SQL, Excel Finance, Bootcamp, /teach/). SEO title/description/keyphrase updated to 2026.

## 8. Sitemap & caches
Sitemap now 43 URLs: `/instructors/` and the new Top-10 slug included; subscription/membership-pricing/our-team absent (drafted). Sitemap transient + object cache flushed; anonymous page cache (`cache/sv-page`) purged after each change.

## Concurrency note
Another agent's same-day "Articles section" work (/blog/ → /articles/, category sitemap entries) overwrote `sv-legacy-redirects.php` and `class-sitemap.php` mid-task; my redirect/sitemap entries were re-applied on top of their versions and re-verified. Both changes coexist.

## Verification summary
- All 7 redirect rules: 301 → final 200, single hop.
- /instructors/: 200, real people only (0 demo names), photos 200, 3 "Courses taught" lists (15 course links), Person schema present, robots indexable, in sitemap.
- 7 course pages: 200, new copy rendered, 0 "Teck", 0 "About Course".
- Homepage: new Excel/Power BI links live; internal-link sweep clean.
- CEO post + Top-10 2026 post live with course links (all targets 200).
