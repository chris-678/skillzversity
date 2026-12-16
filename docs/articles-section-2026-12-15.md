# Skillzversity Articles Section — 2026-12-15

Chris approved an Articles menu section with category dropdown and featured guides. Built and verified live the same day. Backup: `/home/elajremo/recovery-2026-12-15-articles/` (theme, sv-seo, redirects mu-plugin, menus, posts page, categories, post-category map).

## URLs

- Articles hub: https://skillzversity.com/articles/ (200)
- https://skillzversity.com/blog/ → 301 → /articles/ (pagination and feed paths preserved: /blog/page/2/ → /articles/page/2/, /blog/feed/ → /articles/feed/)
- Categories (new base `/articles/category/<slug>/`, old `/category/<slug>/` 301s to the new URL):
  - Career Guides — https://skillzversity.com/articles/category/career-guides/ (11 indexable articles)
  - Data Analytics — https://skillzversity.com/articles/category/data-analytics/ (10)
  - AI & Productivity — https://skillzversity.com/articles/category/ai-productivity/ (4, new category)
  - Company News — https://skillzversity.com/articles/category/company-news/ (1 indexable: Meet the CEO; new category)
- Individual post URLs unchanged (`/%postname%/`).
- Non-curated legacy category archives (e.g. /category/tech-skills/) 301 to the hub.

## What was built

1. **Menu:** Primary nav is now Courses · **Articles ▾** · About · Instructors · Contact. The Articles dropdown lists Career Guides, Data Analytics, AI & Productivity, All Articles. Desktop: hover, keyboard focus, and a click toggle (aria-expanded, Escape/outside-click close). Mobile drawer: Articles row with an expandable chevron toggle revealing the four links. Articles is highlighted as current across the hub, category archives, and single articles. Footer menu Blog → Articles, and the footer gained an Articles column (All Articles + 4 categories); the course column heading now reads "Course categories".
2. **Hub (/articles/):** hero ("Articles & Career Guides — practical guides to build the skills the future pays for" framing, careers-led), a "Start here" featured strip with the 5 new career guides in editorial order plus a careers CTA card (Explore courses / Create free account), category filter chips with live counts (All Articles / Career Guides 11 / Data Analytics 10 / AI & Productivity 4 / Company News 1), article cards (featured image, category chip, title, excerpt, date, read time), and pagination (page 2 holds the CEO post). Featured guides are excluded from the Latest grid to avoid duplication.
3. **Categorization:** all 23 published posts recategorized into the four curated categories (messy legacy category stacks replaced); zero posts remain in Uncategorized. The 5 guides sit in Career Guides + Data Analytics (AI Skills also in AI & Productivity); roadmap/online-learners/last-quarter/Top-10 posts in Career Guides (Top-10 and Last Quarter also AI & Productivity); Power BI/SQL/HR analytics guides in Data Analytics; AI Learning Path in AI & Productivity + Career Guides; Meet the CEO in Company News. The 8 legacy noindex demo posts were assigned to Company News so nothing is Uncategorized, but they are excluded from all Articles archives by an `_sv_seo_noindex` query filter (Company News shows only the CEO post). Only post categories were touched — no post content edits (the concurrent legacy-cleanup agent's Top-10 refresh to "Top 10 Tech Skills to Learn in 2026" kept its categories and its own 301).
4. **Single article:** breadcrumb Home / Articles / Category / Title (visible and BreadcrumbList schema match), curated category chips linking to archives, author byline (Izuchukwu Christian), date + read time, "Related guides" (3 same-primary-category articles, filled with latest if needed), and a careers CTA block added only where the article body lacks one (the 5 guides keep their in-content CTA untouched).
5. **SEO:** hub title "Articles & Career Guides | Skillzversity" with a careers-led meta description and self-canonical; the four category pages are indexable (sv-seo whitelist overrides the archives-noindex setting for these only) with unique descriptions; sitemap now 43 URLs — /articles/ and the 4 category URLs in, /blog/ out; Article + BreadcrumbList schema verified on singles. Category base changed to `articles/category` with 301s from the old `/category/` base.
6. **Speed:** no new libraries; one small vanilla JS addition (submenu toggles) in the existing deferred theme script, CSS in the existing stylesheet, server-side filtering via category links.

## Verification (2026-12-15)

- /articles/ 200; /blog/ 301 → /articles/; /blog/page/2/ 301 → /articles/page/2/; /category/career-guides/ 301 → /articles/category/career-guides/; all 4 category archives 200 with correct titles/descriptions/canonicals and no noindex.
- All 5 featured guide links 200; hub Latest grid shows the other 10 real articles with working pagination.
- Category archives list the correct posts (Career Guides 11, Data Analytics 10, AI & Productivity 4, Company News 1 indexable).
- Single article (data-analyst roadmap): breadcrumb Home / Articles / Career Guides / title, chips, byline, 6 min read, Related guides ×3, Article + BreadcrumbList JSON-LD valid.
- Sitemap: 43 URLs, contains /articles/ + 4 category URLs, no /blog/.
- Mobile 390px + desktop rendering checked with headless screenshots (local snapshot render because the sandbox browser could not tunnel to the live site; layout/CSS/JS identical): hero CTAs stack full-width, cards stack in one column, drawer Articles submenu expands with chevron toggle, desktop dropdown opens cleanly under the nav. Screenshots: `articles-section-2026-12-15/` (articles-mobile.png, articles-desktop-dropdown.png, articles-drawer-expanded.png, single-mobile.png). Note: logo/thumbnail images appear blank in these local snapshots only (file:// render); they load normally live.
- PHP lint clean on all changed files; no new fatals in the error log; caches purged (object cache, sitemap transient, anonymous page cache).
- Code synced to staging (`/home/elajremo/public_html/staging`) and `src/` (skillzversity-theme, sv-plugins/sv-seo, mu-plugins). Staging DB menus/categories were not changed (code mirror only, as with prior syncs).

## Notes / follow-ups for Chris

- Ask Google to index /articles/ and the 4 category pages in Search Console (the 5 guide indexing requests were already submitted earlier today).
- Future articles: assign one of the four curated categories and they appear in the hub, chips, and Related guides automatically. New categories outside the curated four will redirect to the hub until whitelisted in the theme + sv-seo.
- In-content links to /blog/ inside older posts still work via the 301; no content rewrite was done.
