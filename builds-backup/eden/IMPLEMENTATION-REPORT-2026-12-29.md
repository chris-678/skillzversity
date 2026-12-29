# Eden implementation report, 2026-12-29

Chris brief: Skillzversity AI Mentor Deployment Brief, adapted: one Eden for all
students, personalized per student. Deployment state: PILOT (opt-in), not open to
all students until Chris verdict. Feature flag enabled, pilot_only true.

## Architecture inspected
- WordPress, custom theme skillzversity-theme, custom plugins: skillzversity-lms
  (sv_course/sv_lesson, wp_sv_enrollments, wp_sv_progress, quiz attempts,
  certificates), sv-resume-builder, sv-portfolio-builder, sv-job-tracker,
  sv-interview-practice, sv-linkedin-optimizer, sv-mailer, sv-social-auth,
  WooCommerce + Stripe/Paystack untouched.
- Eden isolated in /eden/ (index.php, api.php, eden-core.php), config and mail
  monitor outside webroot in /home/elajremo/eden/. No theme/plugin/core edits.
- Brain Gemini free tier server-side key, retry + fallback models. Plain text,
  asterisks stripped server-side.

## Implemented
- Brief section 4 system prompt verbatim in eden-core.php plus Eden adaptation.
- Goal without delaying help; editable plan (goal, next task, minutes, finish
  condition); goal change keeps evidence.
- Adaptive teaching quick actions: Explain differently, Give me a hint, Check my
  work, Challenge me, I only have 10 minutes. Each changes strategy.
- Deterministic guardrails before model: restricted assessment, grade change,
  simulation-as-paid-work, prompt injection, unreadable file, twice-confused
  (change approach + instructor handoff preview), reference weighted-average flow.
- Project feedback from pasted text/formula/query/excerpt only, inspected content
  stated, practice-feedback label, strength / highest-impact issue / one revision
  / standard for success.
- Skill evidence states unchecked, practising, demonstrated, retained; attempts
  table with task, answer, assistance, state, date; hinted correct cannot earn
  demonstrated; retained needs later independent success; poor attempt preserves
  earlier evidence. Course completion kept distinct from competence.
- What my mentor remembers: goal, plan, notes, preferences, memory-off, delete
  note; formal records unchanged. Resume recap + per-user draft.
- Follow-up: 3-day in-app reminder on independent success, schedule/cancel,
  idempotent, external messages opt-in only, no sent claim without evidence.
- Weekly recap from real attempts only.
- Workplace simulations Excel, SQL, Design, Project management, labelled.
- Career/instructor handoffs: preview smallest summary, confirm required,
  idempotent queue, tool links, nothing published/submitted/sent automatically.
- Guest sample endpoint, labelled, no learner records.
- Auth server-side, pilot/admin gate, nonce CSRF on POST, ownership user_id on
  every read/write, no-store cache, model key server-only, output escaped in UI.
- Mobile-first, light/dark toggle, aria-live, focus visible, close/resume.
- Email eden@skillzversity.com (existing): opt-in, unsubscribe, spam check,
  approval-first reply drafts, sensitive escalation.
- Tables: wp_sv_eden_memory, attempts, reminders, handoffs.
- Feature flag /home/elajremo/eden/config.json; rollback = enabled false
  (Eden 503/paused, site unaffected) or restore v1 backups in /home/elajremo/eden/.

## Acceptance tests M01-M16
Synthetic deterministic suite tests/run.php: 18 passed, 0 failed (M01-M16 + X1/X2).
Live: unauthenticated API 403 login_required; guest sample labelled correct;
homepage 200, courses 200 (internal header); Eden unauthenticated 302 login.
Rollback rehearsed live: flag off API 503 eden_paused, homepage 200, checkout
302 as expected; flag restored, API back to 403 unauthenticated.
Synthetic DB: attempt demonstrated, other account 0 rows, note delete verified,
synthetic rows cleaned.
One syntax bug found and fixed before deploy, suite repeated green.

## Limitations, honest
- Pilot only: admin + users with sv_eden_pilot=1. Dashboard/lesson-player embed
  for all signups waits Chris verdict; Eden currently at /eden/.
- File/image/workbook reading not live: text paste only, stated in UI and replies.
- Instructor handoff queues for review; no instructor inbox integration claimed.
- External reminders (email/Telegram/WhatsApp) not sending; in-app only.
- Practice task bank is small (4 deterministic tasks); expand per course with
  instructor rubrics. Model coaching quality needs instructor-reviewed sample.
- Voice is browser speech recognition where available; no transcript storage.

## Next, Chris decision
Judge Eden at https://skillzversity.com/eden/ as a student. Then: open pilot to
a small opt-in group, embed in dashboard/lesson, welcome email at signup.

## v3 Career Studio + dashboard, 2026-12-29

Ability matrix:
- Resume: embedded fully (real Resume Builder in Eden: upload/paste/no-resume,
  ATS, gaps, jobs fit, rewrites, download, voice, OCR per plugin) plus Eden-led
  conversational intake producing a saved downloadable draft in Eden.
- Portfolio: embedded fully (real Portfolio Builder: projects, templates,
  GitHub import, Power BI/Tableau/Looker embeds, certificates, bio, contact,
  analytics, publish by student tap) plus Eden-led intake draft in Eden.
  Limitation inherited: zero real portfolio users before this build; first
  real publish is the true test. Eden never publishes for the student.
- Jobs + Career Agent: embedded fully (tracker, matching, agent approval
  queue, never auto-apply) plus Eden-led job-search intake plan in Eden.
- Interview: embedded fully (tracks, questions, voice practice, rubric
  feedback) plus Eden-led prep pack and in-chat practice invitation.
- LinkedIn: embedded fully (guided/paste/OCR/PDF/saved-resume routes per
  plugin, rubric, rewrites, checklist) plus Eden-led copy-ready draft.
  Eden never asks for LinkedIn login, student applies changes themselves.
- Dashboard: real mentor card in real dashboard, pilot/admin gated, feature
  flag rollback rehearsed (flag off: Eden paused, card gone, homepage 200).

Tests 2026-12-29 (synthetic pilot users, cleaned up after):
- Embedded panels resume/portfolio/jobs/agent/interview/linkedin all render
  in Eden with real assets; resume AJAX bootstrap success, unlimited student.
- Intake conversation quality: resume (6 questions), portfolio (5), jobs (5),
  interview (4), LinkedIn (4) all led by Eden, specific acknowledgement each
  answer, preview before build, result produced in Eden, download works,
  other account download not_found (isolation).
- Chat career request: Eden takes task up herself, no referral, asks next
  question, uses real progress and student name.
- Non-pilot: dashboard card absent, Eden 403. Unauthenticated: login redirect.
- M01-M16 regression 18 passed. Homepage/courses/tools 200, checkout 302.
- Dashboard pictorials: phone light, phone dark, desktop in
  verification-2026-12-29/.

Next exploration (Chris, after this build): automatic warm Eden welcome on
student signup. Not implemented or activated in v3.
