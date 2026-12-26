/* Skillzversity AI Job Match and Application Tracker */
(function () {
  'use strict';
  var app = document.getElementById('svjt-app');
  if (!app || typeof SVJT === 'undefined') return;
  var stage = document.getElementById('svjt-stage');
  var state = null;
  var view = 'board'; // board | add | report
  var addTab = 'paste'; // paste | link | fits
  var fitsData = null;
  var notice = '';
  var error = '';
  var busy = false;
  var expanded = {};

  var STATUSES = [
    ['saved', 'Saved'],
    ['applied', 'Applied'],
    ['interview', 'Interview'],
    ['offer', 'Offer'],
    ['closed', 'Closed']
  ];

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function ajax(action, data) {
    var body = new URLSearchParams();
    body.set('action', action);
    body.set('nonce', state && state.nonce ? state.nonce : SVJT.nonce);
    if (state && state.guestToken) body.set('guestToken', state.guestToken);
    Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
    return fetch(SVJT.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (r) {
      return r.text().then(function (text) {
        try { return JSON.parse(text); } catch (e) {
          throw new Error('That did not go through. It may contain code-like text, or your session refreshed. Your typing is still on this screen. Remove any code-like text, or reload and try again.');
        }
      });
    }).then(function (json) {
      if (!json || json.success !== true) {
        var msg = json && json.data && json.data.message ? json.data.message : 'Something went wrong. Please try again.';
        throw new Error(msg);
      }
      return json.data;
    });
  }

  function safeUrl(u) {
    return /^https?:\/\//i.test(String(u || '')) ? String(u) : '';
  }

  // Preserve typed form values and focus across re-renders so an
  // error or a chip tap never destroys work (JT-11, CA-1 pattern).
  function snapshotInputs(root) {
    var snap = { values: {}, focusId: '', selStart: null, selEnd: null };
    if (!root) return snap;
    root.querySelectorAll('input[id], textarea[id], select[id]').forEach(function (el) {
      if (el.type !== 'file') snap.values[el.id] = el.value;
    });
    var active = document.activeElement;
    if (active && active.id && root.contains(active)) {
      snap.focusId = active.id;
      try { snap.selStart = active.selectionStart; snap.selEnd = active.selectionEnd; } catch (e) {}
    }
    return snap;
  }

  function restoreInputs(root, snap, onlyIfEmpty) {
    if (!root || !snap) return;
    Object.keys(snap.values).forEach(function (id) {
      var el = document.getElementById(id);
      if (el && (!onlyIfEmpty || !el.value)) el.value = snap.values[id];
    });
    if (snap.focusId) {
      var f = document.getElementById(snap.focusId);
      if (f) {
        f.focus();
        try { if (snap.selStart !== null) f.setSelectionRange(snap.selStart, snap.selEnd); } catch (e) {}
      }
    }
  }

  function codeLike(text) {
    return /<\s*(script|svg|iframe|img|a)\b|onerror\s*=|onclick\s*=|javascript:/i.test(String(text || ''));
  }

  function applyState(data) {
    if (data && data.jobs) {
      state = data;
      if (data.notice) notice = data.notice;
    }
  }

  function statusLabel(s) {
    for (var i = 0; i < STATUSES.length; i++) if (STATUSES[i][0] === s) return STATUSES[i][1];
    return s;
  }

  function fmtDate(d) {
    if (!d) return '';
    var date = new Date(String(d).replace(' ', 'T'));
    if (isNaN(date.getTime())) return String(d).slice(0, 10);
    return date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
  }

  function deadlineSoon(job) {
    if (!job.deadline || job.status !== 'saved') return false;
    var today = new Date(); today.setHours(0, 0, 0, 0);
    var dl = new Date(job.deadline + 'T00:00:00');
    var days = Math.round((dl - today) / 86400000);
    return days >= 0 && days <= 3;
  }

  // ------------------------------------------------------------ resume card

  function resumeCard() {
    var p = state.profile;
    var h = '<section class="svjt-card"><h2>Your resume</h2>';
    if (p.hasResume) {
      h += '<p class="svjt-meta">Resume on file (' + esc(p.resumeChars) + ' characters'
        + (p.resumeSource === 'resume-builder' ? ', pulled from your Resume Builder' : '')
        + '). Every match score uses it. Replace it any time below.</p>';
    } else {
      h += '<p class="svjt-meta">Add your resume once, so every match score is honest. Upload a file, paste the text, or pull your saved Resume Builder version. Files are read on this device only.</p>';
    }
    h += '<label class="svjt-label" for="svjt-target-role">What job are you aiming for?</label>'
      + '<input type="search" id="svjt-target-role" placeholder="Type your target job, for example data analyst, nurse, cashier" value="' + esc(p.targetRole) + '" autocomplete="off">'
      + '<label class="svjt-label" for="svjt-location">Where are you based?</label>'
      + '<input type="text" id="svjt-location" placeholder="For example Toronto, Canada or Lagos, Nigeria" value="' + esc(p.location) + '">'
      + '<label class="svjt-label" for="svjt-resume-text">Resume text</label>'
      + '<textarea id="svjt-resume-text" rows="6" placeholder="Paste your resume text here"></textarea>'
      + '<div class="svjt-actions">'
      + '<button type="button" class="svjt-btn svjt-btn-primary" id="svjt-save-resume"' + (busy ? ' disabled' : '') + '>Save resume and target</button>'
      + '<label class="svjt-btn" for="svjt-resume-file" style="cursor:pointer">Upload resume file</label>'
      + '<input type="file" id="svjt-resume-file" accept=".pdf,.docx,.txt" hidden>'
      + (state.isGuest ? '' : '<button type="button" class="svjt-btn" id="svjt-pull-resume"' + (busy ? ' disabled' : '') + '>Use my saved Resume Builder version</button>')
      + '</div>'
      + '<p class="svjt-meta">No resume yet? Build one free with the <a href="/tools/resume-builder/">AI Resume Builder</a>, including the no-resume door.</p>'
      + '</section>';
    return h;
  }

  // --------------------------------------------------------------- add job

  function addCard() {
    var h = '<section class="svjt-card"><h2>Add a job</h2>'
      + '<div class="svjt-tabs" role="tablist" aria-label="Ways to add a job">'
      + [['paste', 'Paste posting'], ['link', 'Add by link'], ['fits', 'Jobs that fit me']].map(function (t) {
          return '<button type="button" role="tab" id="svjt-addtab-' + t[0] + '" aria-selected="' + (addTab === t[0]) + '" aria-controls="svjt-add-panel" tabindex="' + (addTab === t[0] ? '0' : '-1') + '" class="svjt-tab' + (addTab === t[0] ? ' svjt-active' : '') + '" data-add-tab="' + t[0] + '">' + t[1] + '</button>';
        }).join('')
      + '</div><div role="tabpanel" id="svjt-add-panel" aria-labelledby="svjt-addtab-' + addTab + '">';
    if (addTab === 'paste') {
      h += '<label class="svjt-label" for="svjt-posting">Job posting</label>'
        + '<textarea id="svjt-posting" rows="8" placeholder="Paste the full job posting here. We extract the title, company, deadline and requirements, then score your match."></textarea>'
        + '<button type="button" class="svjt-btn svjt-btn-primary svjt-cta" id="svjt-add-paste"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Matching…' : 'Add job and see my match') + '</button>';
    } else if (addTab === 'link') {
      h += '<label class="svjt-label" for="svjt-job-url">Job posting link</label>'
        + '<input type="url" id="svjt-job-url" placeholder="https://example.com/jobs/data-analyst">'
        + '<p class="svjt-meta">We read the page and extract the posting. Some job sites block readers; if that happens, paste the posting text instead.</p>'
        + '<button type="button" class="svjt-btn svjt-btn-primary svjt-cta" id="svjt-add-link"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Reading and matching…' : 'Add job and see my match') + '</button>';
    } else {
      h += '<p class="svjt-meta">Real listings matched to the skills your resume proves. Eligibility labels are based on what each listing states about location. Roles that state another country only are left out, never padded in.</p>'
        + '<button type="button" class="svjt-btn svjt-btn-primary" id="svjt-load-fits"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Searching four boards, this can take up to a minute…' : 'Find jobs that fit me') + '</button>'
        + (busy ? '<p class="svjt-meta" role="status">Checking Himalayas, MyJobMag, Arbeitnow and RemoteOK against your resume. Please keep this page open.</p>' : '')
        + '<div id="svjt-fits">' + fitsHtml() + '</div>';
    }
    h += '</div>';
    if (state.isGuest && state.guest) {
      h += '<p class="svjt-meta">Free guest matches left today: ' + esc(state.guest.remaining) + ' of ' + esc(state.guest.limit) + '.</p>';
    }
    if (state.partner) {
      h += '<p class="svjt-meta">Partner link: ' + esc(state.partner) + '. That partner sees aggregate counts only, never your jobs or resume.</p>';
    }
    h += '</section>';
    return h;
  }

  function fitItem(job, stretch) {
    var reasons = (job.reasons || []).join(' · ');
    return '<div class="svjt-fit">'
      + '<div class="svjt-job-title">' + esc(job.title) + (stretch ? ' <span class="svjt-tag">Stretch</span>' : '') + '</div>'
      + '<p class="svjt-job-meta">' + esc(job.company) + (job.location ? ' · ' + esc(job.location) : '') + (job.datePosted ? ' · Posted ' + esc(fmtDate(job.datePosted)) : '') + '</p>'
      + (job.eligibilityLabel ? '<p class="svjt-job-meta"><b>Eligibility:</b> ' + esc(job.eligibilityLabel) + '</p>' : '')
      + (reasons ? '<p class="svjt-job-meta">' + esc(reasons) + '</p>' : '')
      + '<div class="svjt-actions">'
      + '<button type="button" class="svjt-btn svjt-btn-primary" data-add-fit="' + esc(job.url) + '" data-fit-title="' + esc(job.title) + '" data-fit-company="' + esc(job.company) + '" data-fit-location="' + esc(job.location || '') + '" data-fit-eligibility="' + esc(job.eligibilityLabel || '') + '"' + (busy ? ' disabled' : '') + '>Track this job</button>'
      + (safeUrl(job.url) ? '<a class="svjt-btn" href="' + esc(safeUrl(job.url)) + '" target="_blank" rel="noopener">Read posting</a>' : '')
      + '</div></div>';
  }

  function fitsHtml() {
    if (!fitsData) return '';
    var h = '';
    if (fitsData.note) h += '<p class="svjt-meta">' + esc(fitsData.note) + '</p>';
    if (fitsData.profile) {
      h += '<p class="svjt-meta">Matched to your profile: ' + esc(fitsData.profile.fieldLabel || '') + ', ' + esc(fitsData.profile.levelLabel || '') + ' level'
        + (fitsData.profile.skills && fitsData.profile.skills.length ? ' · ' + esc(fitsData.profile.skills.slice(0, 5).join(', ')) : '') + '.</p>';
    }
    (fitsData.fits || []).forEach(function (j) { h += fitItem(j, false); });
    (fitsData.stretch || []).forEach(function (j) { h += fitItem(j, true); });
    if (!(fitsData.fits || []).length && !(fitsData.stretch || []).length) {
      h += '<p class="svjt-empty">No honest matches right now. Add a job by paste or link, and check back as new listings appear daily.</p>';
    }
    return h;
  }

  // -------------------------------------------------------------- job card

  function matchHtml(job) {
    var m = job.match || {};
    if (m.score === null || m.score === undefined) {
      return '<p class="svjt-meta">Add your resume above to see an honest match score for this job. The requirements and checklist below are ready either way.</p>';
    }
    var cls = m.score >= 70 ? '' : (m.score >= 45 ? ' svjt-weak' : ' svjt-low');
    var h = '<div class="svjt-match-row"><div class="svjt-match-big">' + esc(m.score) + '<small> / 100 match</small></div>'
      + '<div class="svjt-match-bar"><div class="svjt-match-fill' + cls + '" style="width:' + esc(m.score) + '%"></div></div></div>'
      + '<p class="svjt-meta">How this score works: the weighted share of this posting requirements your resume proves'
      + (m.explain && m.explain.totalWeight ? ' (' + esc(m.explain.matchedWeight) + ' of ' + esc(m.explain.totalWeight) + ' points, must-haves count double, ' + esc(m.explain.mustMatched) + ' of ' + esc(m.explain.mustTotal) + ' must-haves proven)' : ', must-haves count double')
      + '. Skills your resume says you do not have are never counted as proven. Nothing is guessed.</p>';
    if ((m.matched || []).length) {
      h += '<p class="svjt-meta"><b>Your resume proves:</b></p><div class="svjt-chips-row">'
        + m.matched.map(function (r) { return '<span class="svjt-kw svjt-kw-hit">' + esc(r.term) + '</span>'; }).join('') + '</div>';
    }
    if ((m.missing || []).length) {
      h += '<p class="svjt-meta"><b>Not proven yet:</b></p><div class="svjt-chips-row">'
        + m.missing.map(function (r) { return '<span class="svjt-kw svjt-kw-miss">' + esc(r.term) + (r.importance === 'must' ? ' (must-have)' : '') + '</span>'; }).join('') + '</div>';
    }
    return h;
  }

  function jobDetails(job) {
    var m = job.match || {};
    var h = matchHtml(job);
    if ((m.checklist || []).length) {
      h += '<h3>Tailor checklist</h3><ol class="svjt-list">'
        + m.checklist.map(function (c) { return '<li>' + esc(c) + '</li>'; }).join('') + '</ol>';
    }
    (m.gaps || []).forEach(function (g) {
      h += '<div class="svjt-gap"><b>Close this gap: ' + esc(g.topic) + '</b>';
      if (g.course) {
        h += '<p>' + esc(g.course.courseTitle) + ' — <a href="' + esc(g.course.courseUrl) + '">view course</a>'
          + (g.course.lessonUrl ? '<br>Start with this lesson: <a href="' + esc(g.course.lessonUrl) + '">' + esc(g.course.lessonTitle) + '</a>' : '') + '</p>';
      } else {
        h += '<p>No Skillzversity course covers this yet. <a href="' + esc(g.catalogueUrl) + '">Browse courses</a> for the closest next step.</p>';
      }
      h += '</div>';
    });
    if (job.postingNote) {
      h += '<p class="svjt-meta">' + esc(job.postingNote) + '</p>';
    }
    if (m.coverLetter) {
      h += '<h3>Cover letter draft</h3>'
        + '<p class="svjt-meta">Drafted only from your real history. Fill every square-bracket placeholder with your own true detail before you send it.</p>'
        + '<div class="svjt-letter" id="svjt-letter-' + esc(job.id) + '">' + esc(m.coverLetter) + '</div>'
        + '<div class="svjt-actions"><button type="button" class="svjt-btn" data-copy-letter="' + esc(job.id) + '">Copy cover letter</button></div>';
    } else {
      h += '<h3>Cover letter draft</h3><p class="svjt-meta">Add your resume above and a cover letter draft will be written from your real history. We never invent a work history for you.</p>';
    }
    h += '<div class="svjt-actions">'
      + '<button type="button" class="svjt-btn" data-handoff="resume" data-job-id="' + esc(job.id) + '">Fix my resume for this job</button>'
      + '<button type="button" class="svjt-btn" data-handoff="interview" data-job-id="' + esc(job.id) + '">Practise the interview for this job</button>'
      + (safeUrl(job.url) ? '<a class="svjt-btn" href="' + esc(safeUrl(job.url)) + '" target="_blank" rel="noopener">Open posting</a>' : '')
      + '</div>'
      + '<label class="svjt-label" for="svjt-deadline-' + esc(job.id) + '">Deadline</label>'
      + '<input type="date" id="svjt-deadline-' + esc(job.id) + '" value="' + esc(job.deadline || '') + '">'
      + '<label class="svjt-label" for="svjt-notes-' + esc(job.id) + '">Your notes</label>'
      + '<textarea id="svjt-notes-' + esc(job.id) + '" rows="3" placeholder="Recruiter name, referral, what you sent, next step">' + esc(job.notes || '') + '</textarea>'
      + '<div class="svjt-actions">'
      + '<button type="button" class="svjt-btn" data-save-job="' + esc(job.id) + '">Save deadline and notes</button>'
      + '<button type="button" class="svjt-btn" data-delete-job="' + esc(job.id) + '">Remove job</button>'
      + '</div>'
      + '<details class="svjt-details"><summary>Posting text used</summary><div class="svjt-letter">' + esc(job.posting || '') + '</div></details>';
    return h;
  }

  function jobCard(job) {
    var open = !!expanded[job.id];
    var h = '<article class="svjt-job">'
      + '<div class="svjt-job-title">' + esc(job.title || 'Untitled job')
      + (job.approvedAt ? ' <span class="svjt-tag">Approved from your agent queue</span>' : (job.laterAt ? ' <span class="svjt-tag">Saved for later from your agent</span>' : ''))
      + '</div>'
      + '<p class="svjt-job-meta">' + esc(job.company || 'Company not stated')
      + (job.location ? ' · ' + esc(job.location) : '')
      + (job.eligibility ? '<br><b>Eligibility:</b> ' + esc(job.eligibility) : '')
      + (job.deadline ? '<br><span class="' + (deadlineSoon(job) ? 'svjt-deadline-soon' : '') + '">Deadline: ' + esc(fmtDate(job.deadline)) + (deadlineSoon(job) ? ' — apply soon' : '') + '</span>' : '')
      + (job.appliedAt ? '<br>Applied: ' + esc(fmtDate(job.appliedAt)) : '')
      + '</p>';
    if (job.match && job.match.score !== null && job.match.score !== undefined) {
      var cls = job.match.score >= 70 ? '' : (job.match.score >= 45 ? ' svjt-weak' : ' svjt-low');
      h += '<div class="svjt-match-row"><div class="svjt-match-big">' + esc(job.match.score) + '<small> / 100</small></div>'
        + '<div class="svjt-match-bar"><div class="svjt-match-fill' + cls + '" style="width:' + esc(job.match.score) + '%"></div></div></div>';
    }
    h += '<div class="svjt-move-row" role="group" aria-label="Move ' + esc(job.title || 'job') + ' to a stage">'
      + STATUSES.map(function (s) {
        return '<button type="button" class="svjt-move-btn' + (job.status === s[0] ? ' svjt-current' : '') + '" data-move="' + esc(job.id) + '" data-status="' + s[0] + '" aria-pressed="' + (job.status === s[0]) + '">' + s[1] + '</button>';
      }).join('')
      + '</div>'
      + '<div class="svjt-actions"><button type="button" class="svjt-btn" data-toggle-job="' + esc(job.id) + '" aria-expanded="' + open + '">' + (open ? 'Hide match, checklist and cover letter' : 'See match, checklist and cover letter') + '</button></div>'
      + (open ? jobDetails(job) : '')
      + '</article>';
    return h;
  }

  function boardCard() {
    var h = '<section class="svjt-card"><h2>Your pipeline</h2>';
    if (!state.jobs.length) {
      h += '<p class="svjt-empty">No jobs tracked yet. Add your first job above by paste, link, or from jobs that fit you. Your pipeline will grow here: Saved, Applied, Interview, Offer.</p></section>';
      return h;
    }
    h += '<div class="svjt-board">';
    STATUSES.forEach(function (s) {
      var jobs = state.jobs.filter(function (j) { return j.status === s[0]; });
      if (!jobs.length && s[0] === 'closed') return;
      h += '<div class="svjt-col"><h3>' + s[1] + ' <span class="svjt-count">' + jobs.length + '</span></h3>';
      if (!jobs.length) {
        h += '<p class="svjt-empty">Nothing here yet.</p>';
      } else {
        jobs.forEach(function (j) { h += jobCard(j); });
      }
      h += '</div>';
    });
    h += '</div></section>';
    return h;
  }

  // ------------------------------------------------------------ report card

  function reportCard() {
    var r = state.report;
    var h = '<section class="svjt-card"><h2>Your week in review</h2>'
      + '<div class="svjt-stat-grid">'
      + '<div class="svjt-stat"><b>' + esc(r.appliedThisWeek) + '</b><span>applications sent in the last 7 days</span></div>'
      + '<div class="svjt-stat"><b>' + esc(r.appliedTotal) + '</b><span>total applications tracked</span></div>'
      + '<div class="svjt-stat"><b>' + (r.responseRate === null ? '—' : esc(r.responseRate) + '%') + '</b><span>response rate, interview or offer' + (r.responseRate === null ? ' (shown after 3 applications)' : '') + '</span></div>'
      + '<div class="svjt-stat"><b>' + (r.avgMatch === null ? '—' : esc(r.avgMatch)) + '</b><span>average match score of 100</span></div>'
      + '</div>';
    if ((r.trend || []).length > 1) {
      h += '<h3>Match trend</h3><div class="svjt-bars">'
        + r.trend.map(function (t) {
          return '<div class="svjt-bar-row"><span>' + esc(String(t.title || 'Job').slice(0, 22)) + '</span>'
            + '<span class="svjt-bar-track"><span class="svjt-bar-fill' + (t.score < 70 ? ' svjt-weak' : '') + '" style="display:block;width:' + esc(t.score) + '%"></span></span>'
            + '<span>' + esc(t.score) + ' / 100</span></div>';
        }).join('') + '</div>';
    }
    if ((r.nextActions || []).length) {
      h += '<h3>Your next three actions</h3><ol class="svjt-list">'
        + r.nextActions.map(function (a) { return '<li>' + esc(a) + '</li>'; }).join('') + '</ol>';
    }
    h += '</section>';
    return h;
  }

  // ---------------------------------------------------------- settings card

  function settingsCard() {
    var p = state.profile;
    var h = '<section class="svjt-card"><h2>Reminders and your data</h2>';
    if (state.isGuest) {
      h += '<p class="svjt-meta">Your guest tracker is kept for 2 hours so you can claim it. Create a free account to keep your jobs across visits, turn on deadline reminders and download your tracker.</p>'
        + '<div class="svjt-actions"><a class="svjt-btn svjt-btn-primary" href="' + esc(SVJT.registerUrl) + '">Create free account</a>'
        + '<a class="svjt-btn" href="' + esc(SVJT.loginUrl) + '">Log in</a></div>';
    } else {
      h += '<div class="svjt-switch-row"><p><b>Deadline and follow-up reminders</b><br>Email me before a saved deadline and when a follow-up is due.</p>'
        + '<button type="button" class="svjt-switch' + (p.reminders ? ' svjt-on' : '') + '" id="svjt-pref-reminders" role="switch" aria-checked="' + !!p.reminders + '" aria-label="Deadline and follow-up reminders" aria-pressed="' + !!p.reminders + '">' + (p.reminders ? 'On' : 'Off') + '</button></div>'
        + '<div class="svjt-switch-row"><p><b>Weekly progress digest</b><br>One email each Monday with applications, response rate and next actions.</p>'
        + '<button type="button" class="svjt-switch' + (p.digest ? ' svjt-on' : '') + '" id="svjt-pref-digest" role="switch" aria-checked="' + !!p.digest + '" aria-label="Weekly progress digest" aria-pressed="' + !!p.digest + '">' + (p.digest ? 'On' : 'Off') + '</button></div>'
        + '<p class="svjt-meta">Plain text emails, only for jobs in your tracker, unsubscribe in every message.</p>'
        + '<div class="svjt-actions">'
        + '<button type="button" class="svjt-btn" id="svjt-test-reminder">Send me a test reminder</button>'
        + '<form method="post" action="' + esc(SVJT.exportUrl) + '" style="display:inline">'
        + '<input type="hidden" name="action" value="svjt_export">'
        + '<input type="hidden" name="_wpnonce" value="' + esc(state.nonce) + '">'
        + '<button type="submit" class="svjt-btn">Download my tracker (CSV)</button></form>'
        + '</div>';
    }
    h += '<div class="svjt-privacy-compact"><p>Your tracker is private. Partners only ever see aggregate counts, never your jobs or resume.</p>'
      + '<details class="svjt-privacy-details"><summary>What is stored, and how to delete it</summary><ul>'
      + '<li>Your resume text, target role, tracked jobs, match results, cover letter drafts and notes.</li>'
      + '<li>Guest trackers auto-delete after 2 hours unless claimed into a free account.</li>'
      + '<li>Reminder emails are opt-in only, with unsubscribe in every message.</li>'
      + '<li>Delete everything below at any time. Full details are in the <a href="/privacy-policy-2/">privacy policy</a>.</li>'
      + '</ul></details></div>'
      + '<div class="svjt-actions"><button type="button" class="svjt-btn" id="svjt-delete-all">Delete all my tracker data</button>'
      + (state.isGuest ? '' : '<button type="button" class="svjt-btn" id="svjt-delete-account">Delete my account</button>')
      + '</div>'
      + '</section>';
    return h;
  }

  // ---------------------------------------------------------------- render

  function render() {
    if (!state) return;
    var snap = snapshotInputs(stage);
    var h = '';
    if (state.guestExpired && !notice) h += '<p class="svjt-alert" role="alert">Your earlier guest tracker was not found. Guest trackers are kept for 2 hours, then deleted, unless claimed into a free account. This is a fresh tracker.</p>';
    if (notice) h += '<p class="svjt-notice" role="status">' + esc(notice) + '</p>';
    if (error) h += '<p class="svjt-alert" role="alert">' + esc(error) + '</p>';
    h += '<div class="svjt-tabs" role="tablist" aria-label="Tracker views">'
      + [['board', 'Pipeline (' + state.jobs.length + ')'], ['add', 'Add a job'], ['report', 'Week in review']].map(function (t) {
          return '<button type="button" role="tab" id="svjt-viewtab-' + t[0] + '" aria-selected="' + (view === t[0]) + '" aria-controls="svjt-view-panel" tabindex="' + (view === t[0] ? '0' : '-1') + '" class="svjt-tab' + (view === t[0] ? ' svjt-active' : '') + '" data-view="' + t[0] + '">' + t[1] + '</button>';
        }).join('')
      + '</div><div role="tabpanel" id="svjt-view-panel" aria-labelledby="svjt-viewtab-' + view + '">';
    if (view === 'add') {
      h += resumeCard() + addCard();
    } else if (view === 'report') {
      h += reportCard() + settingsCard();
    } else {
      if (!state.profile.hasResume) h += resumeCard();
      h += boardCard() + settingsCard();
    }
    h += '</div>';
    stage.innerHTML = h;
    bind();
    restoreInputs(stage, snap, true);
  }

  function run(promise, after) {
    busy = true; error = ''; render();
    return promise.then(function (data) {
      busy = false;
      applyState(data);
      if (data && data.status === 'guest_limit') { error = data.message; }
      if (data && data.status === 'guest_full') { error = data.message; }
      if (data && data.status === 'duplicate') { notice = data.message; }
      if (after) after(data);
      render();
      return data;
    }).catch(function (e) {
      busy = false;
      error = e.message || 'Something went wrong. Please try again.';
      render();
    });
  }

  // ---------------------------------------------------------- file reading

  function readResumeFile(file) {
    var name = (file.name || '').toLowerCase();
    if (name.endsWith('.txt')) {
      return file.text();
    }
    if (name.endsWith('.docx') && typeof JSZip !== 'undefined') {
      return file.arrayBuffer().then(function (buf) { return JSZip.loadAsync(buf); })
        .then(function (zip) { return zip.file('word/document.xml').async('string'); })
        .then(function (xml) {
          return xml.replace(/<\/w:p>/g, '\n').replace(/<[^>]+>/g, ' ')
            .replace(/[ \t]+/g, ' ').replace(/\n\s*\n+/g, '\n\n').trim();
        });
    }
    if (name.endsWith('.pdf') && typeof pdfjsLib !== 'undefined') {
      if (typeof SVJT_PDF_WORKER !== 'undefined') {
        pdfjsLib.GlobalWorkerOptions.workerSrc = SVJT_PDF_WORKER;
      }
      return file.arrayBuffer().then(function (buf) { return pdfjsLib.getDocument({ data: buf }).promise; })
        .then(function (pdf) {
          var pages = [];
          var chain = Promise.resolve();
          for (var i = 1; i <= Math.min(pdf.numPages, 12); i++) {
            (function (n) {
              chain = chain.then(function () { return pdf.getPage(n); })
                .then(function (page) { return page.getTextContent(); })
                .then(function (tc) {
                  pages.push(tc.items.map(function (it) { return it.str; }).join(' '));
                });
            })(i);
          }
          return chain.then(function () { return pages.join('\n\n'); });
        });
    }
    return Promise.reject(new Error('That file type could not be read here. Paste your resume text instead.'));
  }

  // ------------------------------------------------------------------ bind

  function bind() {
    stage.querySelectorAll('[data-view]').forEach(function (btn) {
      btn.addEventListener('click', function () { view = btn.getAttribute('data-view'); notice = ''; error = ''; render(); });
    });
    stage.querySelectorAll('[data-add-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () { addTab = btn.getAttribute('data-add-tab'); render(); });
    });
    stage.querySelectorAll('[role="tab"]').forEach(function (btn) {
      btn.addEventListener('keydown', function (ev) {
        if (ev.key !== 'ArrowRight' && ev.key !== 'ArrowLeft' && ev.key !== 'Home' && ev.key !== 'End') return;
        ev.preventDefault();
        var tabs = Array.prototype.slice.call(btn.closest('[role="tablist"]').querySelectorAll('[role="tab"]'));
        var i = tabs.indexOf(btn);
        var next = ev.key === 'Home' ? 0 : ev.key === 'End' ? tabs.length - 1
          : (i + (ev.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
        tabs[next].focus();
        tabs[next].click();
        var id = tabs[next].id;
        var again = document.getElementById(id);
        if (again) again.focus();
      });
    });

    var saveResume = document.getElementById('svjt-save-resume');
    if (saveResume) saveResume.addEventListener('click', function () {
      var text = document.getElementById('svjt-resume-text').value;
      var data = {
        targetRole: document.getElementById('svjt-target-role').value,
        location: document.getElementById('svjt-location').value,
        partner: SVJT.partner || ''
      };
      if (text.trim().length >= 80) {
        data.resumeText = text;
        data.resumeSource = 'paste';
      } else if (text.trim().length > 0) {
        error = 'That resume text is very short. Paste your full resume so match scores are honest.';
        render();
        return;
      }
      run(ajax('svjt_save_profile', data), function () {
        notice = 'Saved. Add a job to see your match.';
        view = 'add';
      });
    });

    var fileInput = document.getElementById('svjt-resume-file');
    if (fileInput) fileInput.addEventListener('change', function () {
      if (!fileInput.files || !fileInput.files[0]) return;
      busy = true; error = ''; render();
      readResumeFile(fileInput.files[0]).then(function (text) {
        busy = false;
        if (!text || text.trim().length < 80) {
          error = 'We could not read enough text from that file. Paste your resume text instead.';
          render();
          return;
        }
        return run(ajax('svjt_save_profile', {
          resumeText: text,
          resumeSource: 'upload',
          targetRole: (document.getElementById('svjt-target-role') || {}).value || '',
          location: (document.getElementById('svjt-location') || {}).value || '',
          partner: SVJT.partner || ''
        }), function () {
          notice = 'Resume read on this device and saved. Add a job to see your match.';
          view = 'add';
        });
      }).catch(function (e) {
        busy = false;
        error = e.message || 'That file could not be read. Paste your resume text instead.';
        render();
      });
    });

    var pull = document.getElementById('svjt-pull-resume');
    if (pull) pull.addEventListener('click', function () {
      run(ajax('svjt_pull_saved_resume', {}), function () { view = 'add'; });
    });

    var addPaste = document.getElementById('svjt-add-paste');
    if (addPaste) addPaste.addEventListener('click', function () {
      var posting = document.getElementById('svjt-posting').value;
      if (codeLike(posting)) {
        error = 'That posting text contains code-like text. Remove any script or HTML tags and paste the plain posting words. Your text is still here.';
        render();
        return;
      }
      if (posting.trim().length < 80) {
        error = 'Paste the full job posting so the match is honest.';
        render();
        return;
      }
      run(ajax('svjt_add_job', { posting: posting, source: 'paste', partner: SVJT.partner || '' }), function (data) {
        if (data.addedId) expanded[data.addedId] = true;
        view = 'board';
        if (data.status === 'ok') notice = 'Job added. Here is your honest match.';
      });
    });

    var addLink = document.getElementById('svjt-add-link');
    if (addLink) addLink.addEventListener('click', function () {
      var url = document.getElementById('svjt-job-url').value.trim();
      if (!/^https?:\/\//i.test(url)) {
        error = 'Paste a full job posting link starting with https.';
        render();
        return;
      }
      run(ajax('svjt_add_job', { url: url, source: 'link', partner: SVJT.partner || '' }), function (data) {
        if (data.addedId) expanded[data.addedId] = true;
        view = 'board';
        if (data.status === 'ok') notice = 'Job added from your link. Here is your honest match.';
      });
    });

    var loadFits = document.getElementById('svjt-load-fits');
    if (loadFits) loadFits.addEventListener('click', function () {
      busy = true; error = ''; render();
      ajax('svjt_jobs_fit', {}).then(function (data) {
        busy = false;
        fitsData = data;
        render();
      }).catch(function (e) {
        busy = false;
        error = e.message;
        render();
      });
    });

    stage.querySelectorAll('[data-add-fit]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        run(ajax('svjt_add_job', {
          url: btn.getAttribute('data-add-fit'),
          source: 'fits',
          fitTitle: btn.getAttribute('data-fit-title') || '',
          fitCompany: btn.getAttribute('data-fit-company') || '',
          fitLocation: btn.getAttribute('data-fit-location') || '',
          fitEligibility: btn.getAttribute('data-fit-eligibility') || '',
          partner: SVJT.partner || ''
        }), function (data) {
          if (data.addedId) expanded[data.addedId] = true;
          view = 'board';
          if (data.status === 'ok') notice = 'Job tracked. Here is your honest match.';
        });
      });
    });

    stage.querySelectorAll('[data-move]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-move');
        var status = btn.getAttribute('data-status');
        run(ajax('svjt_move', { id: id, status: status }), function () {
          notice = 'Moved to ' + statusLabel(status) + '.';
        });
      });
    });

    stage.querySelectorAll('[data-toggle-job]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-toggle-job');
        expanded[id] = !expanded[id];
        render();
      });
    });

    stage.querySelectorAll('[data-save-job]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-save-job');
        var notesVal = (document.getElementById('svjt-notes-' + id) || {}).value || '';
        if (codeLike(notesVal)) {
          error = 'Your notes contain code-like text. Remove any script or HTML tags and save again. Your notes are still here.';
          render();
          return;
        }
        run(ajax('svjt_update_job', {
          id: id,
          deadline: (document.getElementById('svjt-deadline-' + id) || {}).value || '',
          notes: (document.getElementById('svjt-notes-' + id) || {}).value || ''
        }), function () { notice = 'Deadline and notes saved.'; });
      });
    });

    stage.querySelectorAll('[data-delete-job]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (!window.confirm('Remove this job from your tracker?')) return;
        run(ajax('svjt_delete_job', { id: btn.getAttribute('data-delete-job') }), function () {
          notice = 'Job removed.';
        });
      });
    });

    stage.querySelectorAll('[data-copy-letter]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var el = document.getElementById('svjt-letter-' + btn.getAttribute('data-copy-letter'));
        if (!el) return;
        var text = el.textContent;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () {
            notice = 'Cover letter copied. Fill the placeholders, then make it yours.';
            render();
          });
        } else {
          notice = 'Select the cover letter text and copy it.';
          render();
        }
      });
    });

    stage.querySelectorAll('[data-handoff]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = String(btn.getAttribute('data-job-id'));
        var job = state.jobs.filter(function (j) { return String(j.id) === id; })[0];
        if (job) {
          try {
            localStorage.setItem('svjt_handoff', JSON.stringify({
              posting: job.posting || '',
              title: job.title || '',
              at: Date.now()
            }));
          } catch (e) { /* handoff is best effort */ }
        }
        window.location.href = btn.getAttribute('data-handoff') === 'resume' ? SVJT.resumeBuilderUrl : SVJT.interviewUrl;
      });
    });

    var prefReminders = document.getElementById('svjt-pref-reminders');
    if (prefReminders) prefReminders.addEventListener('click', function () {
      run(ajax('svjt_prefs', { reminders: state.profile.reminders ? 0 : 1 }), function () {
        notice = state.profile.reminders ? 'Reminders on. We will email you before deadlines and follow-ups.' : 'Reminders off.';
      });
    });
    var prefDigest = document.getElementById('svjt-pref-digest');
    if (prefDigest) prefDigest.addEventListener('click', function () {
      run(ajax('svjt_prefs', { digest: state.profile.digest ? 0 : 1 }), function () {
        notice = state.profile.digest ? 'Weekly digest on. First one lands Monday.' : 'Weekly digest off.';
      });
    });
    var testBtn = document.getElementById('svjt-test-reminder');
    if (testBtn) testBtn.addEventListener('click', function () {
      run(ajax('svjt_test_reminder', {}));
    });
    var deleteAccount = document.getElementById('svjt-delete-account');
    if (deleteAccount) deleteAccount.addEventListener('click', function () {
      var typed = window.prompt('This deletes your whole Skillzversity account, tracker and agent. Type DELETE to confirm.');
      if (typed !== 'DELETE') return;
      ajax('svjt_delete_account', { confirm: 'DELETE' }).then(function (data) {
        window.location.href = data.redirect || '/';
      }).catch(function (e) { error = e.message; render(); });
    });
    var deleteAll = document.getElementById('svjt-delete-all');
    if (deleteAll) deleteAll.addEventListener('click', function () {
      if (!window.confirm('Delete all your tracker data, including your resume and every tracked job? This cannot be undone.')) return;
      run(ajax('svjt_delete_all', {}), function () {
        expanded = {};
        fitsData = null;
        view = 'board';
        notice = 'All tracker data deleted.';
      });
    });
  }

  var largeBtn = document.getElementById('svjt-large-text');
  function applyLarge(on) {
    app.classList.toggle('svjt-large', on);
    if (largeBtn) {
      largeBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      largeBtn.textContent = on ? 'Normal text' : 'Larger text';
    }
    try { localStorage.setItem('svjt_large_text', on ? '1' : '0'); } catch (e) {}
  }
  try { if (localStorage.getItem('svjt_large_text') === '1') applyLarge(true); } catch (e) {}
  if (largeBtn) largeBtn.addEventListener('click', function () {
    applyLarge(!app.classList.contains('svjt-large'));
  });

  ajax('svjt_bootstrap', { partner: SVJT.partner || '' }).then(function (data) {
    applyState(data);
    if (!state.jobs.length) view = 'add';
    render();
  }).catch(function (e) {
    stage.innerHTML = '<section class="svjt-card"><p class="svjt-alert" role="alert">' + esc(e.message) + '</p></section>';
  });
})();
