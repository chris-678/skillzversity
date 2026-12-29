# Eden, Skillzversity AI Mentor

Chris directed 2026-12-29: build Eden. Every Skillzversity signup gets an instant
AI mentor who guides learning, resume, portfolio, job search and interview prep.

## Proof slice (this build)
- Private preview: https://skillzversity.com/eden/ (WordPress admin only, noindex)
- Students do NOT see Eden until Chris verdict on the proof.
- One student journey: Excel path, real progress from sv_progress, next lesson real.
- Mentor card, journey stages (Learn, Resume, Portfolio, Job search, Interview prep),
  chat, voice talk button (browser speech recognition where available).
- Extremely knowledgeable, grounded: full published catalogue loaded every chat
  (14 courses, lesson counts), Excel lesson titles in order, keyword lesson search
  across every course, cites exact lesson title and course. Says plainly when a
  topic is outside the courses.
- Never invents jobs, salaries, completion, certificates or outcomes.
  Progress means lessons actually completed.
- Brain: Gemini free tier, retry plus fallback models like Amara. Plain text,
  no asterisks, server stripper enforces it.
- Isolated in /eden/ on the server, read-only on LMS data, main site untouched.
  QA requests carry X-SV-Internal-Check: 1 and sv_internal=1.

## Eden email
- eden@skillzversity.com mailbox on Chris server.
- Signature: Warm regards, Eden, Your Skillzversity Mentor, eden@skillzversity.com,
  skillzversity.com. Reply to Eden, she answers with student context after approval rules.
- Opt-in only at signup, unsubscribe honoured (opt-out list), spam check on every
  send (score 50+ blocks), sensitive topics escalate to Chris, nothing blasts
  without Chris exact approval.
- Reply monitor: /home/elajremo/eden/eden-mail-monitor.php, cron every 15 minutes.
  Queues reply drafts approval-first, escalates sensitive mail, records opt-outs.
  Nothing sends automatically.

## After Chris verdict (not built yet)
- Eden card inside student dashboard for every signup, welcome email from Eden,
  goal question and personal plan, lesson-side help, quiet-student check-ins
  opt-in only, Telegram/WhatsApp later with permission.
- Native app later if students prove usage; web first.

## Files
- app/index.php, app/api.php deployed to /home/elajremo/www.skillzversity.com/eden/
- server/eden-mail-monitor.php deployed to /home/elajremo/eden/
- Mailbox password server-side only, 0600, never in GitHub.

## v2 per Chris brief, 2026-12-29
- Full brief implemented pilot-ready: system prompt, memory controls, adaptive
  quick actions, project feedback, skill evidence states, goal plan, 3-day
  follow-up, weekly recap, simulations, handoff previews, guardrails.
- Feature flag /home/elajremo/eden/config.json (enabled, pilot_only).
  Rollback: set enabled false, or restore api/index v1 backups beside config.
- Tests M01-M16 synthetic suite in tests/run.php, 18 passed. Live rollback
  rehearsed. Detail: IMPLEMENTATION-REPORT-2026-12-29.md.
- Students see Eden only after Chris verdict / pilot opt-in (sv_eden_pilot=1).
- Contrast fix 2026-12-29 (Chris screenshot): top Light / dark, Resume and
  Close buttons now solid high-contrast pills in both themes (light 15.8:1,
  dark 12.9:1; was 1.1:1 dark-on-dark in light mode). Mode chip reads
  "Admin preview" for admins only and is hidden for students (API mode null).
  Verified 390px phone render light/dark, admin/student, in
  verification-2026-12-29/ (screenshots local, not pushed as binaries).
