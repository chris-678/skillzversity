# Skillzversity Theme

A from-scratch WordPress theme for the Skillzversity learning marketplace
(AI, Data Analytics and digital-skills courses). It pairs with the
Skillzversity LMS plugin and replaces the generic TutorStarter look with a
fast, premium, design-system-driven experience.

**Zero external requests. No jQuery. No page builders. One stylesheet,
one small deferred vanilla-JS file.**

---

## Design system

### Palette (from the Skillzversity logo)

| Token | Light | Dark | Use |
|---|---|---|---|
| `--sv-navy` | `#0A1F44` | `#0A1F44` | Brand navy, footer, player topbar |
| `--sv-blue` | `#0B3DFF` | `#5B82FF` | Primary actions, links |
| `--sv-orange` | `#FF7A00` | `#FF8A1F` | Key CTAs, accents |
| `--sv-bg` | `#FBFAF6` (warm paper) | `#050C22` (deep navy) | Page background |
| `--sv-surface` | `#FFFFFF` | `#0A1633` | Cards, panels |
| `--sv-text` | `#101828` | `#EDF1FA` | Body text |
| `--sv-muted` | `#57606E` | `#A3B0C9` | Secondary text |
| `--sv-border` | `#E8E3D8` | `#1B2A4E` | Hairlines |

The eight `--sv-*` variables are the **plugin contract**: the LMS plugin's
CSS reads them, so plugin components (player, quizzes, AI panel, dashboard)
inherit the theme palette automatically in both modes. The theme also
defines its own tokens (`--surface-2/3`, `--ink-2`, `--line-strong`,
gradients, shadows, radii, spacing) layered on top.

Gradients: `--grad-brand` (blue), `--grad-accent` (orange), `--grad-hero`
(CSS-only mesh of three radial washes), `--grad-text` (blue→cyan→orange).

### Typography

Self-hosted by construction — a tuned system stack, no font downloads:

- Display: `"Avenir Next", -apple-system, "Segoe UI", Roboto, …` at weight
  750 with −0.02em tracking
- Body: system sans, 1.65 line-height
- Serif accents (Georgia italic) for editorial flourishes in headlines
- Fluid scale `--step--2 … --step-5` built on `clamp()`, so type breathes
  smoothly from phone to widescreen

### Spacing & shape

8pt rhythm (`--s-1 … --s-8`), content width `78rem`, radii
`.625rem → 1.75rem` + pills, layered soft shadows (`--shadow-sm … -lift`),
hairline warm borders.

### Dark mode

- Toggle in the header (moon/sun), persisted in `localStorage` (`sv-theme`)
- Respects `prefers-color-scheme` until the visitor chooses
- A tiny inline script in `<head>` sets `[data-theme]` before first paint —
  no flash of wrong theme
- Dark surfaces are deep navy (`#050C22` / `#0A1633`), never pure black;
  both modes meet WCAG AA contrast for text

### Motion

CSS transitions throughout; `IntersectionObserver` reveal-on-scroll
(`data-reveal` attributes, staggered), card hover lifts with image zoom,
floating hero cards, glass sticky header. Everything is disabled under
`prefers-reduced-motion`.

### Components

Buttons (`.btn-primary` gradient blue with white text, `.btn-accent` orange
with navy text — chosen so both pass WCAG AA, `.btn-ghost`),
chips/pills, course cards (thumbnail, category chip, level badge, stars,
meta, price, instructor), filter bar, curriculum accordion, sticky price
card, FAQ (`<details>`), testimonials, AI band, stats strip, empty states,
pagination, toasts, back-to-top — plus generous styling for plugin markup:
`.sv-learn`, `.sv-sidebar`, `.sv-lesson-content`, `.sv-video`, `.sv-quiz`,
`.sv-ai-panel`, `.sv-dashboard`, `.sv-panel`, `.sv-table`, `.sv-certificate`,
`.sv-btn`, `.sv-courses`, `.sv-course-card`, and friends.

---

## Template map

| File | Purpose |
|---|---|
| `style.css` | Theme header + the full design system (13 sections) |
| `functions.php` | Setup, menus, image sizes, helpers, dark-mode head script, bloat trim |
| `header.php` | Glass sticky header, nav, search, toggle, CTA, mobile drawer |
| `footer.php` | Categories, company links, newsletter, copyright |
| `front-page.php` | Hero, live stats, categories, featured courses, why-us, AI band, testimonials, instructor CTA, FAQ, final CTA |
| `archive-sv_course.php` | Marketplace with client-side search + category filter |
| `taxonomy-sv_course_category.php` | Category marketplace (same shared body) |
| `template-parts/archive-courses.php` | Shared filter bar + grid + pagination |
| `single-sv_course.php` | Course landing: sticky price card, curriculum, outcomes, instructor, reviews, related |
| `template-parts/post-card.php` | Blog card |
| `page.php` / `single.php` / `index.php` / `archive.php` / `search.php` / `404.php` | Editorial layouts |
| `comments.php` | Comments + course reviews |
| `page-templates/template-dashboard.php` | Full-width `[sv_dashboard]` |
| `page-templates/template-learn.php` | Minimal-chrome player shell for `[sv_learn]` |
| `page-templates/template-instructor.php` | `[sv_instructor]` studio |
| `page-templates/template-auth.php` | Centered login/register card |
| `assets/js/theme.js` | Toggle, drawer, header state, reveal, filter, FAQ, newsletter, back-to-top |

### Helpers (functions.php)

- `svtheme_course_card( $id )` — the one card used everywhere; emits
  `data-title` / `data-category` for the client filter
- `svtheme_price_info( $id )` — WooCommerce product (`_sv_product_id`) →
  `_sv_price_type` / `_sv_price` → Free fallback (never invents a price)
- `svtheme_curriculum( $id )`, `svtheme_lesson_count( $id )` — parse the
  `_sv_curriculum` JSON (topic→lessons or flat list)
- `svtheme_stars( $id )` — reads `_sv_rating` / `_sv_rating_count`, hidden
  when absent
- `svtheme_stats()` — live course/lesson/student/instructor counts with
  honest fallbacks (no fabricated numbers)
- `svtheme_icon( $name )`, `svtheme_logo_mark()`, `svtheme_breadcrumb()`

### Plugin integration notes

- Enrol button: `[sv_enroll_button]` shortcode if it exists, else
  `[sv_course enroll_only="1"]`, else a `?sv_enroll=ID` link — the button
  area is designed either way.
- Dashboard / learn / instructor templates render their shortcodes and
  show a friendly "coming online" state if the plugin is inactive.
- Suggested pages: `/courses/` (archive, automatic), `/dashboard/`
  (Student Dashboard template), `/learn/` (Learning Player template),
  `/teach/` (Instructor Studio template), `/login/` (Auth template).

---

## Performance notes

- One CSS file, one deferred JS file (~9 KB), no jQuery, no webfonts,
  no external requests of any kind
- Emoji scripts/styles, generator tag and oEmbed discovery removed;
  Gutenberg global styles deliberately left intact (safe for block content)
- Images: `loading="lazy"` + `decoding="async"` by default; hero course
  images eager; custom sizes `sv-card` 800×450, `sv-hero` 1600×900
- Semantic HTML5, skip link, `focus-visible` rings, ARIA labels on icon
  buttons/drawer/filter, keyboard-dismissable drawer (Esc)
- Mobile-first responsive; nav collapses to a drawer under 64rem

## Accessibility

WCAG AA text contrast in both modes, visible focus states, labelled form
controls, `aria-live` for filter counts and newsletter feedback,
`prefers-reduced-motion` respected, star ratings exposed as `role="img"`
with text labels.

## Screenshot

`screenshot.png` (1200×900) is generated artwork mirroring the homepage
design; replace it with a live capture after launch if desired.
