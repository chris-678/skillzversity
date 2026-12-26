/* Skillzversity AI Career Agent */
(function () {
  'use strict';
  var panel = document.getElementById('svca-panel');
  if (!panel || typeof SVCA === 'undefined') return;
  var state = null;
  var notice = '';
  var error = '';
  var busy = false;
  var showSetup = false;
  var expanded = {};
  var picked = null; // {key,label,group}
  var suggestions = [];
  var activeIdx = -1;

  var SYNONYMS = {
    'data-analyst': 'data analysis analytics reporting dashboards insights',
    'excel': 'spreadsheet spreadsheets microsoft excel pivot',
    'sql': 'database query mysql postgres',
    'power-bi': 'powerbi dashboard dashboards business intelligence bi',
    'business-analyst': 'business analysis requirements process analyst',
    'software-developer': 'coder programmer developer software engineer coding web developer',
    'it-support': 'help desk helpdesk technical support it technician desktop support',
    'cybersecurity': 'security analyst soc cyber information security',
    'ai-machine-learning': 'artificial intelligence ml data science machine learning ai engineer prompt',
    'project-manager': 'pm agile scrum delivery programme program manager coordinator',
    'product-manager': 'pm product owner roadmap product management',
    'admin-office-assistant': 'secretary office clerk administration administrative assistant pa personal assistant',
    'virtual-assistant': 'remote assistant va online assistant work from home',
    'finance-accounting': 'accountant bookkeeper bookkeeping payroll audit accounts finance officer',
    'human-resources': 'hr recruiter recruitment hiring people officer talent',
    'banking-financial-services': 'bank teller loans mortgage banker financial advisor insurance',
    'data-entry': 'typing clerk typist data capture',
    'receptionist': 'front desk reception front office',
    'digital-marketing': 'marketing seo ads advertising google ads meta ads email marketing growth',
    'social-media-manager': 'instagram tiktok facebook content creator community manager social media',
    'graphic-designer': 'design photoshop illustrator canva graphics ui ux designer',
    'content-writer': 'copywriter blogger writing writer editor content',
    'customer-service': 'call centre call center support agent customer care client service representative csr',
    'sales': 'selling business development account executive sales rep representative',
    'retail-store-associate': 'cashier shop store sales assistant retail associate shelf stocker merchandiser',
    'warehouse-logistics': 'driver forklift picker packer shipping delivery storekeeper logistics warehouse operative dispatch',
    'healthcare-support': 'nurse nursing care worker psw personal support worker hospital clinic patient caregiver health aide midwife',
    'teaching-education': 'teacher tutor school classroom lecturer educator instructor',
    'hospitality-food-service': 'waiter waitress server chef cook restaurant hotel barista kitchen hospitality',
    'security-guard': 'security officer guard patrol bouncer watchman',
    'general': 'any job general other not sure'
  };

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function safeUrl(u) {
    return /^https?:\/\//i.test(String(u || '')) ? String(u) : '';
  }

  // CA-1: typed setup values survive every re-render. Snapshot all
  // inputs before render, restore after, keep focus where it was.
  var draft = null;
  function snapshotInputs() {
    var snap = { values: {}, focusId: '', selStart: null, selEnd: null };
    panel.querySelectorAll('input[id], textarea[id], select[id]').forEach(function (el) {
      snap.values[el.id] = el.value;
    });
    var active = document.activeElement;
    if (active && active.id && panel.contains(active)) {
      snap.focusId = active.id;
      try { snap.selStart = active.selectionStart; snap.selEnd = active.selectionEnd; } catch (e) {}
    }
    return snap;
  }
  function restoreInputs(snap) {
    if (!snap) return;
    Object.keys(snap.values).forEach(function (id) {
      var el = document.getElementById(id);
      if (el && snap.values[id] !== '') el.value = snap.values[id];
    });
    var slider = document.getElementById('svca-threshold');
    var out = document.getElementById('svca-threshold-value');
    if (slider && out) out.textContent = slider.value + ' of 100';
    if (snap.focusId) {
      var f = document.getElementById(snap.focusId);
      if (f) {
        f.focus();
        try { if (snap.selStart !== null) f.setSelectionRange(snap.selStart, snap.selEnd); } catch (e) {}
      }
    }
  }

  // CA-5: guest setup draft lives on this device only, restored
  // after registration or login, cleared once the agent is saved.
  function saveDraft() {
    if (!state || !state.isGuest) return;
    var data = {
      picked: picked,
      choices: choices,
      location: (document.getElementById('svca-location') || {}).value || '',
      salary: (document.getElementById('svca-salary') || {}).value || '',
      salaryCurrency: (document.getElementById('svca-salary-currency') || {}).value || 'USD',
      threshold: (document.getElementById('svca-threshold') || {}).value || 60,
      resume: (document.getElementById('svca-resume') || {}).value || '',
      partner: SVCA.partner || ''
    };
    try { localStorage.setItem('svca_guest_setup', JSON.stringify(data)); } catch (e) {}
  }
  function loadDraft() {
    try {
      var raw = localStorage.getItem('svca_guest_setup');
      return raw ? JSON.parse(raw) : null;
    } catch (e) { return null; }
  }
  function clearDraft() {
    try { localStorage.removeItem('svca_guest_setup'); } catch (e) {}
  }

  function catalogue() {
    var list = [];
    var groups = SVCA.trackGroups || {};
    Object.keys(groups).forEach(function (g) {
      Object.keys(groups[g]).forEach(function (key) {
        list.push({ key: key, label: groups[g][key], group: g });
      });
    });
    return list;
  }

  function ajax(action, data) {
    var body = new URLSearchParams();
    body.set('action', action);
    body.set('nonce', state && state.nonce ? state.nonce : SVCA.nonce);
    Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
    return fetch(SVCA.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (r) {
      return r.text().then(function (text) {
        try { return JSON.parse(text); } catch (e) {
          throw new Error('That did not go through. Your typing is still on this screen. Please reload and try again.');
        }
      });
    }).then(function (json) {
      if (!json || json.success !== true) {
        throw new Error(json && json.data && json.data.message ? json.data.message : 'Something went wrong. Please try again.');
      }
      return json.data;
    });
  }

  function fmtDate(d) {
    if (!d) return '';
    var date = new Date(String(d).replace(' ', 'T'));
    if (isNaN(date.getTime())) return String(d).slice(0, 10);
    return date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
  }

  function fmtDateTime(d) {
    if (!d) return '';
    var date = new Date(String(d).replace(' ', 'T'));
    if (isNaN(date.getTime())) return String(d);
    return date.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }

  // ------------------------------------------------------------ queue item

  function queueItem(job) {
    var m = job.match || {};
    var open = !!expanded[job.id];
    var cls = m.score >= 70 ? '' : (m.score >= 45 ? ' svjt-weak' : ' svjt-low');
    var h = '<article class="svca-queue-item">'
      + '<div class="svjt-job-title">' + esc(job.title || 'Untitled job')
      + (job.sample ? ' <span class="svca-sample-tag">Sample</span>' : '') + '</div>'
      + '<p class="svjt-job-meta">' + esc(job.company || 'Company not stated')
      + (job.location ? ' · ' + esc(job.location) : '')
      + (job.boardSource ? '<br>' + (job.sample ? esc(job.boardSource) : 'Found on ' + esc(job.boardSource)) + (job.datePosted ? ' · Posted ' + esc(fmtDate(job.datePosted)) : '') : '')
      + (job.eligibility ? '<br><b>Eligibility:</b> ' + esc(job.eligibility) : '')
      + (job.deadline ? '<br>Deadline: ' + esc(fmtDate(job.deadline)) : '')
      + '</p>';
    if (m.score !== null && m.score !== undefined) {
      h += '<div class="svjt-match-row"><div class="svjt-match-big">' + esc(m.score) + '<small> / 100 match</small></div>'
        + '<div class="svjt-match-bar"><div class="svjt-match-fill' + cls + '" style="width:' + esc(m.score) + '%"></div></div></div>';
    }
    if ((job.reasons || []).length) {
      h += '<p class="svjt-job-meta">' + esc(job.reasons.join(' · ')) + '</p>';
    }
    if ((m.matched || []).length) {
      h += '<p class="svjt-meta"><b>' + (job.sample ? 'Sample matched skills:' : 'Your resume proves:') + '</b></p><div class="svjt-chips-row">'
        + m.matched.map(function (r) { return '<span class="svjt-kw svjt-kw-hit">' + esc(r.term) + '</span>'; }).join('') + '</div>';
    }
    if ((m.missing || []).length) {
      h += '<p class="svjt-meta"><b>Not proven yet:</b></p><div class="svjt-chips-row">'
        + m.missing.map(function (r) { return '<span class="svjt-kw svjt-kw-miss">' + esc(r.term) + (r.importance === 'must' ? ' (must-have)' : '') + '</span>'; }).join('') + '</div>';
    }
    if (job.postingNote) h += '<p class="svjt-meta">' + esc(job.postingNote) + '</p>';
    h += '<div class="svjt-actions"><button type="button" class="svjt-btn" data-svca-toggle="' + esc(job.id) + '" aria-expanded="' + open + '">' + (open ? 'Hide tailor pack' : 'See tailor checklist and cover letter') + '</button>'
      + (safeUrl(job.url) ? '<a class="svjt-btn" href="' + esc(safeUrl(job.url)) + '" target="_blank" rel="noopener">Read posting</a>' : '')
      + '</div>';
    if (open) {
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
      if (m.coverLetter) {
        h += '<h3>Cover letter draft</h3>'
          + '<p class="svjt-meta">' + (job.sample ? 'Sample draft showing the format. Your real draft comes only from your resume.' : 'Drafted only from your real history. Fill every square-bracket placeholder with your own true detail before you send it.') + '</p>'
          + '<div class="svjt-letter" id="svca-letter-' + esc(job.id) + '">' + esc(m.coverLetter) + '</div>'
          + '<div class="svjt-actions"><button type="button" class="svjt-btn" data-svca-copy="' + esc(job.id) + '">Copy cover letter</button></div>';
      }
      if (!job.sample) {
        h += '<div class="svjt-actions">'
          + '<button type="button" class="svjt-btn" data-svca-handoff="resume" data-job-id="' + esc(job.id) + '">Fix my resume for this job</button>'
          + '<button type="button" class="svjt-btn" data-svca-handoff="interview" data-job-id="' + esc(job.id) + '">Practise the interview for this job</button>'
          + '</div>';
      }
    }
    if (job.sample) {
      h += '<p class="svjt-meta">This is a labelled sample so you can see the queue. Your real queue fills with jobs matched to your resume.</p>';
    } else {
      h += '<div class="svca-queue-actions">'
        + '<button type="button" class="svjt-btn svjt-btn-primary" data-svca-action="approve" data-job-id="' + esc(job.id) + '"' + (busy ? ' disabled' : '') + '>Approve — prepare my application</button>'
        + '<button type="button" class="svjt-btn" data-svca-action="later" data-job-id="' + esc(job.id) + '"' + (busy ? ' disabled' : '') + '>Save for later</button>'
        + '</div>'
        + '<div class="svca-skip-row"><label for="svca-skip-reason-' + esc(job.id) + '">Skip reason, optional:</label>'
        + '<select id="svca-skip-reason-' + esc(job.id) + '">'
        + '<option value="">No reason</option>'
        + '<option value="not_my_role">Not my role</option>'
        + '<option value="location">Location does not work</option>'
        + '<option value="pay">Pay too low</option>'
        + '<option value="level">Wrong level</option>'
        + '<option value="company">Not this company</option>'
        + '<option value="already_applied">Already applied</option>'
        + '<option value="other">Other</option>'
        + '</select>'
        + '<button type="button" class="svjt-btn" data-svca-action="skip" data-job-id="' + esc(job.id) + '"' + (busy ? ' disabled' : '') + '>Skip this job</button></div>';
    }
    h += '</article>';
    return h;
  }

  // ---------------------------------------------------------------- setup

  function choiceRow(name, options, current) {
    return '<div class="svca-choice-row" role="group" aria-label="' + esc(name) + '">'
      + options.map(function (o) {
        return '<button type="button" class="svjt-chipbtn' + (current === o[0] ? ' svjt-active' : '') + '" data-svca-choice="' + esc(name) + '" data-value="' + esc(o[0]) + '" aria-pressed="' + (current === o[0]) + '">' + esc(o[1]) + '</button>';
      }).join('') + '</div>';
  }

  var choices = {};

  function setupCard() {
    var a = state.agent;
    if (!draft) draft = loadDraft();
    if (!choices.remotePref) {
      choices = draft && draft.choices ? draft.choices
        : { remotePref: a.remotePref || 'any', level: a.level || 'entry', frequency: a.frequency || 'daily', alerts: a.alerts !== false };
    }
    if (!picked && draft && draft.picked) picked = draft.picked;
    if (!picked && a.track) {
      var found = catalogue().filter(function (t) { return t.key === a.track; })[0];
      if (found) picked = found;
    }
    var h = '<section class="svjt-card"><h2>' + (a.enabled ? 'Agent settings' : 'Set up your agent in minutes') + '</h2>'
      + '<label class="svjt-label" for="svca-track-search">What job should your agent watch for?</label>'
      + '<div class="svjt-combobox">'
      + '<input type="search" class="svjt-search" id="svca-track-search" role="combobox" aria-expanded="false" aria-controls="svca-suggestions" aria-autocomplete="list" placeholder="Type your job, for example nurse, cashier, data analyst" autocomplete="off" value="' + esc(picked ? '' : '') + '">'
      + '<ul class="svjt-suggestions" id="svca-suggestions" role="listbox" hidden></ul>'
      + '</div>'
      + '<p class="svjt-try">Try: '
      + ['nurse', 'cashier', 'warehouse', 'teacher'].map(function (w) {
        return '<button type="button" class="svjt-try-btn" data-svca-try="' + w + '">' + w + '</button>';
      }).join('') + '</p>'
      + '<div id="svca-picked">' + pickedHtml() + '</div>'
      + '<label class="svjt-label" for="svca-location">Where are you based?</label>'
      + '<input type="text" id="svca-location" placeholder="For example Toronto, Canada or Lagos, Nigeria" value="' + esc((draft && draft.location) || a.location || state.profileLocation || '') + '">'
      + '<p class="svjt-label">Work style</p>'
      + choiceRow('remotePref', [['any', 'Any'], ['remote', 'Remote'], ['hybrid', 'Hybrid'], ['onsite', 'On-site']], choices.remotePref)
      + '<p class="svjt-label">Your level</p>'
      + choiceRow('level', [['entry', 'Entry level'], ['mid', 'Mid level'], ['senior', 'Senior level']], choices.level)
      + '<label class="svjt-label" for="svca-salary">Salary floor per year, optional</label>'
      + '<div class="svca-salary-row"><input type="text" inputmode="numeric" id="svca-salary" placeholder="For example 45000 or 45k" value="' + esc((draft && draft.salary) || a.salaryFloor || '') + '">'
      + '<label class="svjt-sr-only" for="svca-salary-currency">Salary currency</label>'
      + '<select id="svca-salary-currency">' + ['USD', 'CAD', 'NGN', 'GBP', 'EUR'].map(function (c) {
          var cur = (draft && draft.salaryCurrency) || a.salaryCurrency || 'USD';
          return '<option value="' + c + '"' + (cur === c ? ' selected' : '') + '>' + c + ' per year</option>';
        }).join('') + '</select></div>'
      + '<p class="svjt-meta">Checked only when a listing states yearly pay in the same currency. Listings with no stated pay, or pay in another currency, are never guessed at.</p>'
      + '<label class="svjt-label" for="svca-threshold">Only queue matches scoring at least</label>'
      + '<div class="svca-slider-row"><input type="range" id="svca-threshold" min="30" max="100" step="5" value="' + esc((draft && draft.threshold) || a.threshold || 60) + '">'
      + '<span class="svca-slider-value" id="svca-threshold-value">' + esc((draft && draft.threshold) || a.threshold || 60) + ' of 100</span></div>'
      + '<p class="svjt-meta">Higher means fewer, stronger matches. Lower means more to review. Nothing below your line is queued.</p>'
      + '<p class="svjt-label">Alert me</p>'
      + choiceRow('frequency', [['instant', 'As found'], ['daily', 'Daily digest'], ['weekly', 'Weekly digest']], choices.frequency)
      + '<div class="svjt-switch-row"><p><b>Email alerts</b><br>Only when new matches are waiting. No empty digests.</p>'
      + '<button type="button" class="svjt-switch' + (choices.alerts ? ' svjt-on' : '') + '" id="svca-alerts" role="switch" aria-checked="' + !!choices.alerts + '" aria-label="Email alerts" aria-pressed="' + !!choices.alerts + '">' + (choices.alerts ? 'On' : 'Off') + '</button></div>';
    if (SVCA.partner || a.partner) {
      h += '<p class="svjt-meta">Partner link: ' + esc(a.partner || SVCA.partner) + '. That partner sees aggregate counts only, never your name, resume or jobs.</p>';
    }
    if (!state.hasResume) {
      h += '<label class="svjt-label" for="svca-resume">Your resume</label>'
        + '<textarea id="svca-resume" rows="6" placeholder="Paste your resume text here, so every match score is honest">' + esc(draft && draft.resume ? draft.resume : '') + '</textarea>'
        + '<p class="svjt-meta">No resume yet? Build one free with the <a href="/tools/resume-builder/">AI Resume Builder</a>, including the no-resume door, then come back.</p>';
    } else {
      h += '<p class="svjt-meta">Your saved resume is on file. Every match is scored against it. Update it any time in the <a href="' + esc(SVCA.trackerUrl) + '">Job Tracker</a>.</p>';
    }
    if (state.isGuest) {
      h += '<div class="svjt-actions"><a class="svjt-btn svjt-btn-primary" href="' + esc(SVCA.registerUrl) + '">Create free account and turn my agent on</a>'
        + '<a class="svjt-btn" href="' + esc(SVCA.loginUrl) + '">Log in</a></div>'
        + '<p class="svjt-meta">Your agent works while you sleep, so it runs from your free account. Your setup on this screen is saved on this device only and restored after you register or log in, so you do not start again.</p>';
    } else {
      h += '<button type="button" class="svjt-btn svjt-btn-primary svjt-cta" id="svca-save"' + (busy ? ' disabled' : '') + '>'
        + (busy ? 'Saving…' : (a.enabled ? 'Save agent settings' : 'Turn my agent on')) + '</button>';
    }
    h += '</section>';
    return h;
  }

  function pickedHtml() {
    if (!picked) return '';
    return '<div class="svjt-selected-track"><span class="svjt-selected-text">Watching for: <b>' + esc(picked.label) + '</b> '
      + '<span class="svjt-selected-group">(' + esc(picked.group) + ')</span></span>'
      + '<button type="button" class="svjt-change-track" id="svca-change">Change</button></div>';
  }

  // ---------------------------------------------------------------- cards

  function howCard() {
    return '<section class="svjt-card"><h2>How your agent works</h2><div class="svca-how">'
      + '<div class="svca-how-item"><b>1. It watches</b><span>Scheduled scans check Himalayas, MyJobMag, Arbeitnow and RemoteOK. Those boards only, not every job on the internet, and we say so plainly.</span></div>'
      + '<div class="svca-how-item"><b>2. It scores honestly</b><span>Every found job is scored against your resume. Matched and missing requirements are named. Roles that state another country only are excluded, never padded in.</span></div>'
      + '<div class="svca-how-item"><b>3. You approve</b><span>Matches wait in your approval queue with a tailor checklist and cover letter draft. You approve, skip or save for later, then submit yourself on the employer site.</span></div>'
      + '</div>'
      + '<p class="svjt-meta">Limits that keep matching careful: up to 4 scans a day, 2 of them manual, 5 jobs scored per scan, queue holds 20 matches, digest lists up to 5. Free for students.</p>'
      + '</section>';
  }

  function statusCard() {
    var a = state.agent;
    var pill = !a.enabled
      ? '<span class="svca-pill svca-off">Agent not set up yet</span>'
      : (a.paused ? '<span class="svca-pill svca-paused">Agent paused</span>' : '<span class="svca-pill">Agent watching</span>');
    var h = '<section class="svjt-card"><h2>Your Career Agent</h2>'
      + '<div class="svca-status">' + pill
      + (a.enabled ? '<span class="svjt-meta">Watching for <b>' + esc(a.trackLabel) + '</b> · threshold ' + esc(a.threshold) + ' of 100 · '
        + esc(a.frequency === 'instant' ? 'alerts as found' : (a.frequency === 'weekly' ? 'weekly digest' : 'daily digest'))
        + ' · email alerts ' + (a.alerts ? 'on' : 'off')
        + (a.partner ? ' · partner ' + esc(a.partner) : '')
        + (a.lastScanAt ? ' · last scan ' + esc(fmtDateTime(a.lastScanAt)) : ' · no scan yet') + '</span>' : '')
      + '</div>';
    if (a.enabled && !state.isGuest) {
      h += '<div class="svjt-actions">'
        + '<button type="button" class="svjt-btn svjt-btn-primary" id="svca-scan"' + (busy || a.paused ? ' disabled' : '') + '>' + (busy ? 'Scanning…' : 'Scan now') + '</button>'
        + '<button type="button" class="svjt-btn" id="svca-toggle-setup"' + (busy ? ' disabled' : '') + '>' + (showSetup ? 'Hide settings' : 'Agent settings') + '</button>'
        + '<button type="button" class="svjt-btn" id="svca-pause"' + (busy ? ' disabled' : '') + '>' + (a.paused ? 'Resume agent' : 'Pause agent') + '</button>'
        + '<button type="button" class="svjt-btn" id="svca-test-digest"' + (busy ? ' disabled' : '') + '>Email me my queue digest</button>'
        + '</div>';
    }
    h += '</section>';
    return h;
  }

  function queueCard() {
    var q = state.queue || [];
    var h = '<section class="svjt-card"><h2>Your agent found these'
      + (state.sample ? ' <span class="svca-sample-tag">Sample queue</span>' : ' <span class="svjt-count">' + q.length + '</span>')
      + '</h2>';
    if (!q.length) {
      h += '<p class="svjt-empty">Nothing waiting right now. When a scan finds a match at or above your threshold, it lands here for your approval. '
        + 'If scans keep coming back empty, lower your threshold a little or check your resume names the skills your target jobs ask for.</p>';
    } else {
      q.forEach(function (job) { h += queueItem(job); });
    }
    h += '</section>';
    return h;
  }

  function logCard() {
    var log = state.agent.log || [];
    var h = '<section class="svjt-card"><h2>Agent activity</h2>';
    if (!log.length) {
      h += '<p class="svjt-empty">No scans yet. Every scan is logged here honestly: boards checked, roles considered, matches queued. If a board is down, the log says so.</p>';
    } else {
      h += '<ul class="svca-log">' + log.map(function (entry) {
        return '<li><time>' + esc(fmtDateTime(entry.at)) + (state.agent.timezone ? ' (' + esc(state.agent.timezone) + ')' : '') + '</time>' + esc(entry.message) + '</li>';
      }).join('') + '</ul>';
    }
    h += '<p class="svjt-meta">Boards watched: ' + esc((state.agent.sources || []).join(', ')) + '. Your agent checks these boards only. '
      + 'Eligibility labels are based on what each listing states about location, and roles that state another country only are excluded.</p></section>';
    return h;
  }

  function dataCard() {
    if (state.isGuest) return '';
    return '<section class="svjt-card"><h2>Your agent data</h2>'
      + '<div class="svjt-privacy-compact"><p>Your agent settings and queue are private. Partners only ever see aggregate counts.</p>'
      + '<details class="svjt-privacy-details"><summary>What is stored, and how to delete it</summary><ul>'
      + '<li>Your target job, location, preferences, threshold, scan log, approval queue and skipped jobs.</li>'
      + '<li>Pausing stops scans and emails and deletes nothing. Deleting the agent removes settings, queue and skipped list. Tracker jobs stay.</li>'
      + '<li>Alert emails are opt-in, only when matches wait, with pause and unsubscribe in every message.</li>'
      + '<li>Full details are in the <a href="/privacy-policy-2/">privacy policy</a>.</li>'
      + '</ul></details></div>'
      + '<div class="svjt-actions">'
      + '<form method="post" action="' + esc(SVCA.exportUrl) + '" style="display:inline">'
      + '<input type="hidden" name="action" value="svca_export">'
      + '<input type="hidden" name="_wpnonce" value="' + esc(state.nonce) + '">'
      + '<button type="submit" class="svjt-btn">Download my agent data</button></form>'
      + '<button type="button" class="svjt-btn" id="svca-delete">Delete my agent</button>'
      + '<button type="button" class="svjt-btn" id="svca-delete-account">Delete my account</button>'
      + '</div></section>';
  }

  function render() {
    if (!state) return;
    var snap = snapshotInputs();
    var h = '<div class="svca-panel-wrap">';
    if (!state.isGuest && !state.agent.enabled && loadDraft() && !notice) {
      h += '<p class="svjt-notice" role="status">Your guest setup was restored from this device. Check it, then turn your agent on.</p>';
    }
    if (notice) h += '<p class="svjt-notice" role="status">' + esc(notice) + '</p>';
    if (error) h += '<p class="svjt-alert" role="alert">' + esc(error) + '</p>';
    if (SVCA.onTrackerPage && !state.agent.enabled && !state.isGuest) {
      h += '<section class="svjt-card"><h2>Your Career Agent</h2>'
        + '<p class="svjt-meta">Let an agent watch job boards for matches while you sleep. Found jobs land here in your tracker for approval, with tailor packs ready.</p>'
        + '<div class="svjt-actions"><button type="button" class="svjt-btn svjt-btn-primary" id="svca-toggle-setup">' + (showSetup ? 'Hide setup' : 'Set up my agent') + '</button>'
        + '<a class="svjt-btn" href="/tools/career-agent/">How it works</a></div></section>';
      if (showSetup) h += setupCard();
    } else if (state.isGuest) {
      h += howCard() + setupCard() + queueCard();
    } else {
      h += statusCard();
      if (!state.agent.enabled || showSetup) h += setupCard();
      h += queueCard() + logCard() + dataCard();
    }
    h += '</div>';
    panel.innerHTML = h;
    bind();
    restoreInputs(snap);
  }

  function run(promise, after) {
    busy = true; error = ''; render();
    return promise.then(function (data) {
      busy = false;
      state = data;
      if (data.notice) notice = data.notice;
      if (after) after(data);
      render();
      return data;
    }).catch(function (e) {
      busy = false;
      error = e.message || 'Something went wrong. Please try again.';
      render();
    });
  }

  // ------------------------------------------------------------- combobox

  function findSuggestions(q) {
    q = q.trim().toLowerCase();
    if (!q) return [];
    var scored = [];
    catalogue().forEach(function (t) {
      var label = t.label.toLowerCase();
      var syn = SYNONYMS[t.key] || '';
      var score = 0;
      if (label.indexOf(q) === 0) score = 100;
      else if (label.indexOf(q) !== -1) score = 80;
      else if (syn.split(' ').some(function (w) { return q.length >= 3 ? w.indexOf(q) === 0 : w === q; })) score = 60;
      else if (q.length >= 3 && syn.split(' ').some(function (w) { return w.indexOf(q) !== -1; })) score = 40;
      else if (t.group.toLowerCase().indexOf(q) !== -1) score = 20;
      if (score) scored.push({ t: t, score: score });
    });
    scored.sort(function (a, b) { return b.score - a.score; });
    return scored.slice(0, 8).map(function (s) { return s.t; });
  }

  function showSuggestions() {
    var list = document.getElementById('svca-suggestions');
    var input = document.getElementById('svca-track-search');
    if (!list || !input) return;
    if (!suggestions.length) {
      list.innerHTML = '<li class="svjt-no-match">No role matches that yet. Try a plain job title like nurse or cashier, or pick General Interview and your agent watches broadly.</li>';
    } else {
      list.innerHTML = suggestions.map(function (t, i) {
        return '<li class="svjt-suggestion' + (i === activeIdx ? ' svjt-suggestion-active' : '') + '" role="option" id="svca-option-' + i + '" aria-selected="' + (i === activeIdx) + '" data-svca-pick="' + esc(t.key) + '">'
          + '<span class="svjt-suggestion-name">' + esc(t.label) + '</span>'
          + '<span class="svjt-suggestion-group">' + esc(t.group) + '</span></li>';
      }).join('');
    }
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    if (activeIdx >= 0 && suggestions.length) {
      input.setAttribute('aria-activedescendant', 'svca-option-' + activeIdx);
    } else {
      input.removeAttribute('aria-activedescendant');
    }
    list.querySelectorAll('[data-svca-pick]').forEach(function (el) {
      el.addEventListener('mousedown', function (ev) {
        ev.preventDefault();
        pick(el.getAttribute('data-svca-pick'));
      });
    });
  }

  function hideSuggestions() {
    var list = document.getElementById('svca-suggestions');
    var input = document.getElementById('svca-track-search');
    if (list) list.hidden = true;
    if (input) {
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    }
    activeIdx = -1;
  }

  function pick(key) {
    var found = catalogue().filter(function (t) { return t.key === key; })[0];
    if (!found) return;
    picked = found;
    saveDraft();
    hideSuggestions();
    var box = document.getElementById('svca-picked');
    if (box) box.innerHTML = pickedHtml();
    var input = document.getElementById('svca-track-search');
    if (input) input.value = '';
    bindPicked();
  }

  function bindPicked() {
    var change = document.getElementById('svca-change');
    if (change) change.addEventListener('click', function () {
      picked = null;
      var box = document.getElementById('svca-picked');
      if (box) box.innerHTML = '';
      var input = document.getElementById('svca-track-search');
      if (input) input.focus();
    });
  }

  // ------------------------------------------------------------------ bind

  function bind() {
    bindPicked();
    var toggle = document.getElementById('svca-toggle-setup');
    if (toggle) toggle.addEventListener('click', function () { showSetup = !showSetup; render(); });

    var input = document.getElementById('svca-track-search');
    if (input) {
      input.addEventListener('input', function () {
        suggestions = findSuggestions(input.value);
        activeIdx = suggestions.length ? 0 : -1;
        if (input.value.trim()) showSuggestions(); else hideSuggestions();
      });
      input.addEventListener('keydown', function (ev) {
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
          ev.preventDefault();
          if (!suggestions.length) return;
          activeIdx = ev.key === 'ArrowDown'
            ? Math.min(suggestions.length - 1, activeIdx + 1)
            : Math.max(0, activeIdx - 1);
          showSuggestions();
        } else if (ev.key === 'Enter') {
          if (suggestions.length && activeIdx >= 0) {
            ev.preventDefault();
            pick(suggestions[activeIdx].key);
          }
        } else if (ev.key === 'Escape') {
          hideSuggestions();
        }
      });
      input.addEventListener('blur', function () { setTimeout(hideSuggestions, 150); });
    }
    panel.querySelectorAll('[data-svca-try]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var el = document.getElementById('svca-track-search');
        if (!el) return;
        el.value = btn.getAttribute('data-svca-try');
        suggestions = findSuggestions(el.value);
        activeIdx = suggestions.length ? 0 : -1;
        showSuggestions();
        el.focus();
      });
    });
    panel.querySelectorAll('[data-svca-choice]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var name = btn.getAttribute('data-svca-choice');
        choices[name] = btn.getAttribute('data-value');
        panel.querySelectorAll('[data-svca-choice="' + name + '"]').forEach(function (b) {
          var on = b === btn;
          b.classList.toggle('svjt-active', on);
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        saveDraft();
      });
    });
    ['svca-location', 'svca-salary', 'svca-salary-currency', 'svca-threshold', 'svca-resume'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('input', saveDraft);
      if (el) el.addEventListener('change', saveDraft);
    });
    var slider = document.getElementById('svca-threshold');
    if (slider) slider.addEventListener('input', function () {
      var out = document.getElementById('svca-threshold-value');
      if (out) out.textContent = slider.value + ' of 100';
    });
    var alertsBtn = document.getElementById('svca-alerts');
    if (alertsBtn) alertsBtn.addEventListener('click', function () {
      choices.alerts = !choices.alerts;
      alertsBtn.classList.toggle('svjt-on', choices.alerts);
      alertsBtn.textContent = choices.alerts ? 'On' : 'Off';
      alertsBtn.setAttribute('aria-pressed', choices.alerts ? 'true' : 'false');
      alertsBtn.setAttribute('aria-checked', choices.alerts ? 'true' : 'false');
      saveDraft();
    });

    var save = document.getElementById('svca-save');
    if (save) save.addEventListener('click', function () {
      if (!picked) {
        error = 'Pick your target job from the suggestions first, so your agent knows what to watch for.';
        render();
        return;
      }
      var resumeEl = document.getElementById('svca-resume');
      var data = {
        track: picked.key,
        location: (document.getElementById('svca-location') || {}).value || '',
        remotePref: choices.remotePref,
        level: choices.level,
        salaryFloor: (document.getElementById('svca-salary') || {}).value || '',
        salaryCurrency: (document.getElementById('svca-salary-currency') || {}).value || 'USD',
        threshold: (document.getElementById('svca-threshold') || {}).value || 60,
        frequency: choices.frequency,
        alerts: choices.alerts ? 1 : 0,
        partner: SVCA.partner || ''
      };
      if (resumeEl && resumeEl.value.trim()) data.resumeText = resumeEl.value;
      run(ajax('svca_save_setup', data), function () { showSetup = false; clearDraft(); draft = null; });
    });

    var scan = document.getElementById('svca-scan');
    if (scan) scan.addEventListener('click', function () {
      notice = 'Scanning the boards and scoring matches against your resume. This can take a minute.';
      run(ajax('svca_scan_now', {}));
    });
    var pause = document.getElementById('svca-pause');
    if (pause) pause.addEventListener('click', function () {
      run(ajax('svca_pause', { paused: state.agent.paused ? 0 : 1 }));
    });
    var testDigest = document.getElementById('svca-test-digest');
    if (testDigest) testDigest.addEventListener('click', function () {
      run(ajax('svca_test_digest', {}));
    });
    var delAccount = document.getElementById('svca-delete-account');
    if (delAccount) delAccount.addEventListener('click', function () {
      var typed = window.prompt('This deletes your whole Skillzversity account, agent and tracker. Type DELETE to confirm.');
      if (typed !== 'DELETE') return;
      ajax('svjt_delete_account', { confirm: 'DELETE' }).then(function (data) {
        window.location.href = data.redirect || '/';
      }).catch(function (e) { error = e.message; render(); });
    });
    var del = document.getElementById('svca-delete');
    if (del) del.addEventListener('click', function () {
      if (!window.confirm('Delete your agent, its settings, queue and skipped list? Your tracker jobs stay.')) return;
      choices = {};
      picked = null;
      run(ajax('svca_delete_agent', {}));
    });

    panel.querySelectorAll('[data-svca-action]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-job-id');
        var action = btn.getAttribute('data-svca-action');
        var reasonEl = document.getElementById('svca-skip-reason-' + id);
        run(ajax('svca_queue_action', {
          id: id,
          queueAction: action,
          reason: reasonEl ? reasonEl.value : ''
        }), function () {
          if (action === 'approve' && SVCA.onTrackerPage) {
            setTimeout(function () { window.location.reload(); }, 1200);
          }
        });
      });
    });
    panel.querySelectorAll('[data-svca-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-svca-toggle');
        expanded[id] = !expanded[id];
        render();
      });
    });
    panel.querySelectorAll('[data-svca-copy]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var el = document.getElementById('svca-letter-' + btn.getAttribute('data-svca-copy'));
        if (!el) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(el.textContent).then(function () {
            notice = 'Cover letter copied. Fill the placeholders, then make it yours.';
            render();
          });
        }
      });
    });
    panel.querySelectorAll('[data-svca-handoff]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = String(btn.getAttribute('data-job-id'));
        var job = (state.queue || []).filter(function (j) { return String(j.id) === id; })[0];
        if (job) {
          try {
            localStorage.setItem('svjt_handoff', JSON.stringify({
              posting: job.posting || '',
              title: job.title || '',
              at: Date.now()
            }));
          } catch (e) { /* handoff is best effort */ }
        }
        window.location.href = btn.getAttribute('data-svca-handoff') === 'resume' ? SVCA.resumeBuilderUrl : SVCA.interviewUrl;
      });
    });
  }

  var largeBtn = document.getElementById('svca-large-text');
  function applyLarge(on) {
    var app = document.getElementById('svca-app');
    if (!app) return;
    app.classList.toggle('svjt-large', on);
    if (largeBtn) {
      largeBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      largeBtn.textContent = on ? 'Normal text' : 'Larger text';
    }
    try { localStorage.setItem('svjt_large_text', on ? '1' : '0'); } catch (e) {}
  }
  try { if (localStorage.getItem('svjt_large_text') === '1') applyLarge(true); } catch (e) {}
  if (largeBtn) largeBtn.addEventListener('click', function () {
    var app = document.getElementById('svca-app');
    applyLarge(!(app && app.classList.contains('svjt-large')));
  });

  ajax('svca_bootstrap', {}).then(function (data) {
    state = data;
    render();
  }).catch(function (e) {
    panel.innerHTML = '<section class="svjt-card"><p class="svjt-alert" role="alert">' + esc(e.message) + '</p></section>';
  });
})();
