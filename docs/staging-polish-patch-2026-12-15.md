# Staging Polish Patch — 2026-12-15 (prepared, not yet deployed)

A read-only browser re-verification of https://staging.skillzversity.com/ at 03:07 NST on 2026-12-15 confirmed the homepage and courses page load fully styled over HTTPS with no certificate warning and no sign-in gate (title "Skillzversity | Learn. Evolve. Earn.", hero "Learn the skills the future pays for.", 8 category cards, 6 featured courses, 12 catalogue cards on page 1). It also caught four defects Chris would see in his first review. Fixes for the first two are already made in source; the third is a one-command data change; the fourth needs a data check, not a guess.

**Status: source fixes prepared and locally checked (CSS braces balanced, markup reviewed). NOT deployed — this background session has no SSH egress to the server (connection reset by the egress proxy). Deploy from the main chat via the verified SSH key, then browser-verify before telling Chris staging is polished.**

## Defect 1 — Category badges overlap on course cards (FIXED IN SOURCE)

Root cause: `.course-thumb .thumb-chip` was `position:absolute;top:.8rem;left:.8rem`, so every category chip on a card (up to 2 + "+N more") stacked at the same coordinates.

Fix:
- `src/skillzversity-theme/functions.php` (`svtheme_course_card`): chips now wrapped in `<span class="thumb-chips">…</span>`.
- `src/skillzversity-theme/style.css`: new `.course-thumb .thumb-chips` flex container (absolute, wraps, gap, right offset clears the level chip); `.thumb-chip` is now static inside it with ellipsis for long names.

## Defect 2 — Courses breadcrumb prints raw HTML (FIXED IN SOURCE)

Visible text was `Home · Archives: <span>Courses</span>`. Root cause: `esc_html( get_the_archive_title() )` escapes the `<span>` WordPress wraps around the archive name, printing the tags literally.

Fix in `svtheme_breadcrumb()` (`functions.php`, `is_archive()` branch): course archive uses `post_type_archive_title( '', false )` ("Courses"); other archives use `wp_strip_all_tags( get_the_archive_title() )` before escaping.

## Defect 3 — Test course publicly listed (DEPLOY-TIME DATA FIX)

"SV Test Course — AI Basics" ("Test course for verification.") appears first in Featured Courses and the catalogue. Draft it on staging only (keeps the test student, enrollments and certificate SV-FWWGOD intact for future journey tests):

```
wp --path=/home/elajremo/public_html/staging post list --post_type=sv_course --s="SV Test Course" --field=ID
wp --path=/home/elajremo/public_html/staging post update <ID> --post_status=draft
```

## Defect 4 — Bootcamp shows "1 lesson" (CHECK, DON'T GUESS)

"2026 Data Analytics Bootcamp (Certificate Access)" ($145.00, was $999.00) shows 1 lesson. Card counts come from the migrated curriculum JSON (`svtheme_lesson_count`). At deploy time, compare against the Tutor source on staging: count Tutor `lesson` posts whose course parent is the Tutor original of this course. If Tutor also has 1 (plausible for a certificate-access product), leave it and flag it to Chris as a content question. If Tutor has more, the migration curriculum for this course needs a rebuild — report before changing data.

## Deploy + verify steps (main chat, SSH key ~/workspace/proactivity/skillzversity-access/id_ed25519)

1. Back up staging `wp-content/themes/skillzversity-theme/functions.php` and `style.css` with a `-2026-12-15-polish` suffix.
2. Copy the two edited source files to staging theme dir. Use rsync with `--no-perms --no-owner --no-group` (the plugin-overhaul incident: a plain `rsync -a` broke plugins-dir permissions). Then `chown elajremo:elajremo`, dirs 755, files 644.
3. `php -l` the deployed functions.php on the server (no local PHP in the prep environment).
4. Draft the test course (commands above); run the bootcamp lesson-count comparison and record both numbers.
5. `wp cache flush` on staging.
6. Browser-verify as a visitor: homepage + /courses/ — category badges sit side by side without overlap, breadcrumb reads "Home / Courses", test course no longer in Featured or catalogue, prices still render cleanly. Screenshot both pages.
7. Only then tell Chris staging is polished, with the screenshots. Live site is not touched by any of this; the same theme files ride along at live-swap time.

## Also confirmed in the 03:07 check

- Homepage stats render: 16+ courses, 539+ lessons, 1,100+ learners, 3+ instructors (note: 16 published courses shown vs 26 migrated — the rest are draft/pending as in Tutor source; the test-course draft will make it 15 published).
- Prices render cleanly ($20.00 was $100.00; $145.00 was $999.00) — the earlier price bug fix holds.
