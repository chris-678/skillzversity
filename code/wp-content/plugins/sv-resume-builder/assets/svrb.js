/* Skillzversity Resume Builder — client app.
   Files are extracted in the browser (pdf.js / JSZip) into the textarea for
   review; nothing is sent until Translate is pressed. */
(function () {
  'use strict';
  var app = document.getElementById('svrb-app');
  if (!app || typeof SVRB === 'undefined') return;

  var $ = function (id) { return document.getElementById(id); };
  var resumeEl = $('svrb-resume'), jobEl = $('svrb-job'), countEl = $('svrb-resume-count');
  var errEl = $('svrb-error'), noticeEl = $('svrb-notice'), translateBtn = $('svrb-translate');
  var state = { translations: [], current: null, view: 'translated', editing: false, draft: null, busy: false, jobsCache: {}, isGuest: !!SVRB.isGuest, guestToken: '', guestRemaining: null };
  try { state.guestToken = sessionStorage.getItem('svrb_guest_token') || ''; } catch (e) {}

  if (window.pdfjsLib) { pdfjsLib.GlobalWorkerOptions.workerSrc = SVRB.pdfWorker; }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function showError(msg) { errEl.textContent = msg; errEl.hidden = !msg; }
  function showNotice(msg) { noticeEl.textContent = msg; noticeEl.hidden = !msg; }

  function withClaim(url) {
    if (!state.guestToken) return url;
    try {
      var u = new URL(url, window.location.origin);
      var redirect = u.searchParams.get('redirect_to');
      if (redirect) {
        var r = new URL(redirect, window.location.origin);
        r.searchParams.set('svrb_claim', state.guestToken);
        u.searchParams.set('redirect_to', r.toString());
      }
      return u.toString();
    } catch (e) { return url; }
  }

  // Download gate: guests view everything; downloading needs a free login.
  function showGateModal(title, body) {
    var old = $('svrb-gate-modal');
    if (old) old.remove();
    var wrap = document.createElement('div');
    wrap.id = 'svrb-gate-modal';
    wrap.className = 'svrb-modal-backdrop';
    wrap.innerHTML = '<div class="svrb-modal" role="dialog" aria-modal="true" aria-label="' + esc(title) + '">'
      + '<button type="button" class="svrb-modal-close" aria-label="Close">×</button>'
      + '<h2>' + esc(title) + '</h2><p>' + body + '</p>'
      + '<p class="svrb-modal-actions"><a class="svrb-btn svrb-btn-primary" href="' + esc(withClaim(SVRB.registerUrl)) + '">Create free account</a>'
      + '<a class="svrb-btn" href="' + esc(withClaim(SVRB.loginUrl)) + '">Log in</a></p>'
      + '<p class="svrb-meta">Free forever for students — unlimited translations, saved versions, PDF/DOCX download. The result you just made will be waiting in your account.</p></div>';
    document.body.appendChild(wrap);
    wrap.querySelector('.svrb-modal-close').addEventListener('click', function () { wrap.remove(); });
    wrap.addEventListener('click', function (e) { if (e.target === wrap) wrap.remove(); });
    var first = wrap.querySelector('.svrb-btn-primary');
    if (first) first.focus();
  }

  function gateDownload() {
    showGateModal('Log in free to download', 'Your translated resume is ready. Downloading the PDF or DOCX — and copying the text — needs a free Skillzversity account, so your versions stay saved and private.');
  }

  function ajax(action, data) {
    var fd = new FormData();
    fd.append('action', action);
    fd.append('nonce', SVRB.nonce);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(SVRB.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.success) {
          throw new Error((j && j.data && j.data.message) || 'Something went wrong. Please try again.');
        }
        return j.data;
      });
  }

  function updateCount() {
    var t = resumeEl.value.trim();
    if (!t) { countEl.textContent = 'Nothing added yet'; return; }
    var words = t.split(/\s+/).length;
    countEl.textContent = words + ' words · ' + t.length + ' characters';
  }
  resumeEl.addEventListener('input', updateCount);

  // ---------------------------------------------------------- extraction
  function garbleRatio(text) {
    if (!text) return 1;
    var bad = 0;
    for (var i = 0; i < text.length; i++) {
      var c = text.charCodeAt(i);
      if (c === 0xFFFD || (c < 32 && c !== 10 && c !== 9 && c !== 13)) bad++;
    }
    return bad / text.length;
  }

  function extractPdf(file) {
    return file.arrayBuffer().then(function (buf) {
      return pdfjsLib.getDocument({ data: buf }).promise;
    }).then(function (pdf) {
      var pages = [];
      var chain = Promise.resolve();
      var _loop = function (p) {
        chain = chain.then(function () {
          return pdf.getPage(p).then(function (page) { return page.getTextContent(); }).then(function (tc) {
            var lines = [], lastY = null, line = '';
            tc.items.forEach(function (item) {
              var y = Math.round(item.transform[5]);
              if (lastY !== null && Math.abs(y - lastY) > 2) { lines.push(line); line = ''; }
              line += item.str + (item.hasEOL ? '\n' : ' ');
              lastY = y;
            });
            if (line.trim()) lines.push(line);
            pages.push(lines.join('\n'));
          });
        });
      };
      for (var p = 1; p <= pdf.numPages; p++) _loop(p);
      return chain.then(function () { return pages.join('\n\n'); });
    });
  }

  function extractDocx(file) {
    return file.arrayBuffer().then(function (buf) { return JSZip.loadAsync(buf); }).then(function (zip) {
      var entry = zip.file('word/document.xml');
      if (!entry) throw new Error('That DOCX could not be read. Paste your resume text instead.');
      return entry.async('string');
    }).then(function (xml) {
      var doc = new DOMParser().parseFromString(xml, 'application/xml');
      var paras = doc.getElementsByTagNameNS('*', 'p');
      var out = [];
      for (var i = 0; i < paras.length; i++) {
        var texts = paras[i].getElementsByTagNameNS('*', 't');
        var line = '';
        for (var j = 0; j < texts.length; j++) line += texts[j].textContent;
        out.push(line);
      }
      return out.join('\n');
    });
  }

  function handleFile(file) {
    if (!file) return;
    showError(''); showNotice('');
    var note = $('svrb-drop-note');
    note.textContent = 'Reading your file…';
    var name = (file.name || '').toLowerCase();
    var p;
    if (name.endsWith('.pdf')) p = extractPdf(file);
    else if (name.endsWith('.docx')) p = extractDocx(file);
    else if (name.endsWith('.txt')) p = file.text();
    else { note.textContent = 'Please choose a PDF, DOCX or TXT file — or paste your resume text below.'; return; }
    p.then(function (text) {
      text = (text || '').replace(/\n{3,}/g, '\n\n').trim().slice(0, 24000);
      if (text.length < 120 || garbleRatio(text) > 0.25) {
        note.textContent = 'We couldn\'t read that file cleanly — it may be a scan or image-based. Upload the DOCX version, or paste your resume text instead.';
        return;
      }
      resumeEl.value = text;
      updateCount();
      note.textContent = 'Loaded: ' + file.name + ' — review the text below, then press Translate.';
      showNotice('Your file was read on this device. Nothing has been sent yet — review the text, then press Translate.');
    }).catch(function () {
      note.textContent = 'We couldn\'t read that file cleanly. Upload the DOCX version, or paste your resume text instead.';
    });
  }

  var drop = $('svrb-drop'), fileInput = $('svrb-file');
  drop.addEventListener('click', function () { fileInput.click(); });
  drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.click(); } });
  fileInput.addEventListener('change', function () { handleFile(fileInput.files[0]); fileInput.value = ''; });
  ['dragover', 'dragleave', 'drop'].forEach(function (ev) {
    drop.addEventListener(ev, function (e) {
      e.preventDefault();
      drop.classList.toggle('svrb-drag', ev === 'dragover');
      if (ev === 'drop' && e.dataTransfer.files.length) handleFile(e.dataTransfer.files[0]);
    });
  });

  // ------------------------------------------------------------- example
  var EXAMPLE_RESUME = [
    'Adaeze Example',
    'Date of Birth: 12 March 1998',
    'Marital Status: Single',
    'Nationality: Nigerian',
    'Address: 14 Adeola Odeku Street, Victoria Island, Lagos, Nigeria',
    'Email: adaeze.example@email.com | Phone: +234 800 000 0000',
    '',
    'Career Objective: To obtain a challenging position in a reputable organisation where I can utilise my skills.',
    '',
    'Work Experience',
    'Data Entry / Reporting Assistant — BrightMart Retail Ltd, Lagos (2022 – Present)',
    '- Responsible for entering daily sales data into Excel spreadsheets',
    '- Responsible for preparing weekly sales reports for the manager',
    '- Responsible for cleaning data before reports are sent',
    '- Responsible for using PivotTables to summarise sales by region',
    '',
    'Intern — Lagos State Bureau of Statistics (2021 – 2022)',
    '- Assisted with data collection and entry',
    '- Helped prepare charts for monthly bulletins',
    '',
    'Education',
    'B.Sc. Statistics — University of Lagos (2017 – 2021)',
    '',
    'Skills: Microsoft Excel, Microsoft Word, PowerPoint, data entry, report writing',
    '',
    'Referees: Available on request'
  ].join('\n');
  var EXAMPLE_JOB = [
    'Data Analyst — Retail Insights Team',
    'We are hiring a Data Analyst to turn sales data into decisions.',
    'Must have: Microsoft Excel with PivotTables, data cleaning, SQL, Power BI dashboards, communication, attention to detail, problem solving.',
    'Nice to have: Python, Tableau, KPI reporting.',
    'You will clean and analyse sales data, build dashboards, and present findings to managers every week.'
  ].join('\n');
  $('svrb-example').addEventListener('click', function () {
    resumeEl.value = EXAMPLE_RESUME;
    jobEl.value = EXAMPLE_JOB;
    updateCount();
    showError('');
    showNotice('Example loaded (fictional person). Press Translate my resume to see it work.');
  });

  // ----------------------------------------------------------- translate
  translateBtn.addEventListener('click', function () {
    if (state.busy) return;
    showError(''); showNotice('');
    var resumeText = resumeEl.value.trim();
    var job = jobEl.value.trim();
    if (resumeText.length < 120) { showError('Your resume text is too short to translate. Paste your full resume first.'); return; }
    if (job && job.length < 80) { showError('That job description is too short to score against. Paste the full posting, or leave it blank.'); return; }
    state.busy = true;
    translateBtn.disabled = true;
    translateBtn.textContent = 'Translating honestly…';
    ajax('svrb_translate', { resumeText: resumeText, jobDescription: job })
      .then(function (data) {
        if (data.status === 'guest_limit') {
          showGateModal('Free guest limit reached for today', esc(data.message || 'You have used your free guest translations for today. Create a free account for unlimited translations and downloads.'));
          return;
        }
        if (data.status === 'free_limit') {
          showError('You have reached the current translation limit. Your saved versions stay editable and exportable.');
          return;
        }
        if (data.guestToken) {
          state.guestToken = data.guestToken;
          try { sessionStorage.setItem('svrb_guest_token', data.guestToken); } catch (e) {}
        }
        if (data.guest) state.guestRemaining = data.guest.remaining;
        state.current = data.translation;
        state.editing = false;
        state.view = 'translated';
        if (data.translation) {
          state.translations = [data.translation].concat(state.translations.filter(function (t) { return t.id !== data.translation.id; }));
        }
        renderAll();
        try { document.dispatchEvent(new CustomEvent('svrb:translated', { detail: data })); } catch (e) {}
        showNotice(state.isGuest
          ? 'Done. Review every line — then log in free to download it. Your result is kept for 2 hours.'
          : 'Done. Review every line before you send it.');
        var out = $('svrb-output');
        if (out) out.scrollIntoView({ behavior: 'smooth', block: 'start' });
      })
      .catch(function (e) { showError(e.message); })
      .finally(function () {
        state.busy = false;
        translateBtn.disabled = false;
        translateBtn.textContent = 'Translate my resume';
      });
  });

  // ------------------------------------------------------------ rendering
  function dial(score, label, color) {
    var pct = score == null ? 0 : Math.max(0, Math.min(100, score));
    var r = 30, c = 2 * Math.PI * r;
    var off = c - (pct / 100) * c;
    return '<div class="svrb-dial"><svg width="76" height="76" viewBox="0 0 76 76" role="img" aria-label="' + esc(label) + ' score ' + (score == null ? 'not available' : score) + '">'
      + '<circle cx="38" cy="38" r="' + r + '" fill="none" stroke="#e3e9f4" stroke-width="7"/>'
      + '<circle cx="38" cy="38" r="' + r + '" fill="none" stroke="' + color + '" stroke-width="7" stroke-linecap="round" stroke-dasharray="' + c.toFixed(1) + '" stroke-dashoffset="' + off.toFixed(1) + '" transform="rotate(-90 38 38)"/>'
      + '<text x="38" y="43" text-anchor="middle" font-size="17" font-weight="800" fill="#0a1f44">' + (score == null ? '—' : score) + '</text></svg>'
      + '<div class="svrb-dial-label">' + esc(label) + '</div></div>';
  }

  function resumeHtml(r) {
    var h = '<div class="svrb-paper">';
    h += '<p class="svrb-p-name">' + esc(r.name) + '</p>';
    if (r.headline) h += '<p class="svrb-p-headline">' + esc(r.headline) + '</p>';
    var contact = [r.location, r.email, r.phone].filter(Boolean).concat(r.links || []).join('  |  ');
    if (contact) h += '<p class="svrb-p-contact">' + esc(contact) + '</p>';
    if (r.summary) h += '<h3>Professional Summary</h3><p>' + esc(r.summary) + '</p>';
    if (r.skills && r.skills.length) h += '<h3>Skills</h3><p>' + esc(r.skills.join('  ·  ')) + '</p>';
    if (r.experience && r.experience.length) {
      h += '<h3>Experience</h3>';
      r.experience.forEach(function (job) {
        h += '<p class="svrb-p-job">' + esc(job.role) + (job.company ? ' — ' + esc(job.company) : '') + '</p>';
        var meta = [job.dates, job.location].filter(Boolean).join('  |  ');
        if (meta) h += '<p class="svrb-p-meta">' + esc(meta) + '</p>';
        if (job.bullets && job.bullets.length) {
          h += '<ul>' + job.bullets.map(function (b) { return '<li>' + esc(b) + '</li>'; }).join('') + '</ul>';
        }
      });
    }
    if (r.projects && r.projects.length) {
      h += '<h3>Projects</h3>';
      r.projects.forEach(function (pr) {
        h += '<p class="svrb-p-job">' + esc(pr.name) + '</p><p>' + esc(pr.description) + (pr.tools && pr.tools.length ? ' (' + esc(pr.tools.join(', ')) + ')' : '') + '</p>';
      });
    }
    if (r.education && r.education.length) {
      h += '<h3>Education</h3>';
      r.education.forEach(function (ed) {
        h += '<p class="svrb-p-job">' + esc(ed.credential) + (ed.school ? ' — ' + esc(ed.school) : '') + '</p>';
        var meta = [ed.dates, ed.details].filter(Boolean).join('  |  ');
        if (meta) h += '<p class="svrb-p-meta">' + esc(meta) + '</p>';
      });
    }
    if (r.certifications && r.certifications.length) {
      h += '<h3>Certifications</h3><ul>' + r.certifications.map(function (c) { return '<li>' + esc(c) + '</li>'; }).join('') + '</ul>';
    }
    if (r.languages && r.languages.length) h += '<h3>Languages</h3><p>' + esc(r.languages.join('  ·  ')) + '</p>';
    return h + '</div>';
  }

  function plainText(r) {
    var lines = [];
    lines.push(r.name || '');
    if (r.headline) lines.push(r.headline);
    var contact = [r.location, r.email, r.phone].filter(Boolean).concat(r.links || []).join('  |  ');
    if (contact) lines.push(contact);
    if (r.summary) { lines.push('', 'PROFESSIONAL SUMMARY', r.summary); }
    if (r.skills && r.skills.length) { lines.push('', 'SKILLS', r.skills.join('  ·  ')); }
    if (r.experience && r.experience.length) {
      lines.push('', 'EXPERIENCE');
      r.experience.forEach(function (job) {
        lines.push(job.role + (job.company ? ' — ' + job.company : ''));
        var meta = [job.dates, job.location].filter(Boolean).join('  |  ');
        if (meta) lines.push(meta);
        (job.bullets || []).forEach(function (b) { lines.push('• ' + b); });
      });
    }
    if (r.projects && r.projects.length) {
      lines.push('', 'PROJECTS');
      r.projects.forEach(function (pr) { lines.push(pr.name, pr.description + (pr.tools && pr.tools.length ? ' (' + pr.tools.join(', ') + ')' : '')); });
    }
    if (r.education && r.education.length) {
      lines.push('', 'EDUCATION');
      r.education.forEach(function (ed) {
        lines.push(ed.credential + (ed.school ? ' — ' + ed.school : ''));
        var meta = [ed.dates, ed.details].filter(Boolean).join('  |  ');
        if (meta) lines.push(meta);
      });
    }
    if (r.certifications && r.certifications.length) { lines.push('', 'CERTIFICATIONS'); r.certifications.forEach(function (c) { lines.push('• ' + c); }); }
    if (r.languages && r.languages.length) { lines.push('', 'LANGUAGES', r.languages.join('  ·  ')); }
    return lines.join('\n').trim() + '\n';
  }

  function exportFile(format) {
    if (state.isGuest) { gateDownload(); return; }
    var resume = state.editing && state.draft ? state.draft : state.current.result.resume;
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = SVRB.exportUrl;
    form.target = '_blank';
    form.style.display = 'none';
    [['action', 'svrb_export'], ['_wpnonce', SVRB.nonce], ['format', format], ['resume', JSON.stringify(resume)]].forEach(function (pair) {
      var input = document.createElement('input');
      input.type = 'hidden'; input.name = pair[0]; input.value = pair[1];
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
    form.remove();
  }

  function renderResult() {
    var out = $('svrb-output');
    var t = state.current;
    $('svrb-loading').hidden = true;
    if (!t) { $('svrb-empty').hidden = false; out.hidden = true; return; }
    $('svrb-empty').hidden = true;
    out.hidden = false;
    var r = t.result.resume;
    var h = '';

    if (t.hasJob) {
      var gain = (t.scoreAfter != null && t.scoreBefore != null) ? t.scoreAfter - t.scoreBefore : 0;
      var copy = gain > 0
        ? 'Up ' + gain + ' points by surfacing skills you already had.'
        : 'Same score: your original already named the matched skills — the gain here is format, clarity and stronger bullets.';
      h += '<div class="svrb-card svrb-ats-panel" id="svrb-ats-panel"><h2>Your ATS score' + (t.result.jobTitle ? ' — ' + esc(t.result.jobTitle) : '') + '</h2>'
        + '<p class="svrb-ats-headline">ATS keyword match: <strong>' + (t.scoreBefore == null ? '—' : t.scoreBefore) + ' → ' + (t.scoreAfter == null ? '—' : t.scoreAfter) + '</strong></p>'
        + '<div class="svrb-dials">' + dial(t.scoreBefore, 'Before', '#9fb0cc') + '<span class="svrb-arrow">→</span>' + dial(t.scoreAfter, 'After', '#1f9d55') + '</div>'
        + '<p>' + esc(copy) + ' The rest are real gaps — we do not fake those.</p>'
        + '<div class="svrb-chips">' + t.result.chips.map(function (c) {
            return '<span class="svrb-chip ' + (c.matched ? 'svrb-chip-ok' : 'svrb-chip-miss') + '">' + (c.matched ? '✓ ' : '✗ ') + esc(c.term) + (c.importance === 'must' ? ' <small>must</small>' : '') + '</span>';
          }).join('') + '</div></div>';
    } else {
      h += '<div class="svrb-card svrb-ats-panel svrb-ats-notice" id="svrb-ats-panel"><h2>Your ATS score</h2>'
        + '<p>Paste a job description to see your ATS score and gap report. The score measures this resume against that specific job posting — without a posting there is nothing honest to score against.</p>'
        + '<button type="button" class="svrb-btn svrb-btn-primary svrb-btn-small" id="svrb-goto-job">Add a job description (Step 2)</button></div>';
    }

    h += '<div class="svrb-card"><h2>Your translated resume</h2>'
      + '<div class="svrb-doc-actions">'
      + (state.editing
          ? '<button type="button" class="svrb-btn svrb-btn-primary svrb-btn-small" id="svrb-save">Save edits</button><button type="button" class="svrb-btn svrb-btn-small" id="svrb-cancel-edit">Cancel</button>'
          : '<button type="button" class="svrb-btn svrb-btn-small" id="svrb-edit">Edit</button>')
      + '<button type="button" class="svrb-btn svrb-btn-primary svrb-btn-small" id="svrb-pdf">PDF</button>'
      + '<button type="button" class="svrb-btn svrb-btn-small" id="svrb-docx">DOCX</button>'
      + '<button type="button" class="svrb-btn svrb-btn-small" id="svrb-copy">Copy text</button>'
      + '</div>'
      + (state.isGuest ? '<p class="svrb-meta svrb-guest-hint">You are viewing as a guest — everything is visible. <strong>Log in free to download</strong> the PDF/DOCX or copy the text; this result will be waiting in your account.</p>' : '')
      + '<div class="svrb-view-toggle" role="tablist">'
      + ['translated', 'compare', 'original'].map(function (v) {
          var label = v === 'translated' ? 'Translated' : (v === 'compare' ? 'Compare with original' : 'Your original');
          return '<button type="button" data-view="' + v + '" class="' + (state.view === v ? 'svrb-active' : '') + '">' + label + '</button>';
        }).join('')
      + '</div><p class="svrb-meta">Check every line against what you submitted.</p>';

    if (state.editing) {
      h += editFormHtml(state.draft);
    } else if (state.view === 'original') {
      h += '<div class="svrb-original">' + esc(t.originalText) + '</div>';
      if (t.jobDescription) h += '<details><summary>Job description used</summary><div class="svrb-original">' + esc(t.jobDescription) + '</div></details>';
    } else if (state.view === 'compare') {
      h += '<div class="svrb-compare"><div><p class="svrb-meta"><strong>Your original</strong></p><div class="svrb-original">' + esc(t.originalText) + '</div></div><div><p class="svrb-meta"><strong>Translated</strong></p>' + resumeHtml(r) + '</div></div>';
    } else {
      h += resumeHtml(r);
    }
    h += '</div>';

    if (!t.hasJob) {
      h += '<div class="svrb-card svrb-jobs" id="svrb-jobs"><h2>Jobs that fit you</h2><p class="svrb-meta">Finding real roles matched to your profile…</p></div>';
    }

    if (t.result.bulletUpgrades && t.result.bulletUpgrades.length) {
      h += '<div class="svrb-card"><h2>Stronger bullets</h2>' + t.result.bulletUpgrades.map(function (u) {
        return '<div class="svrb-upgrade"><p class="svrb-before">' + esc(u.before) + '</p><p class="svrb-after">→ ' + esc(u.after) + '</p></div>';
      }).join('') + '</div>';
    }

    if (t.hasJob) {
      var gaps = t.result.gaps;
      h += '<div class="svrb-card"><h2>Gap report — close them, don\'t fake them</h2>';
      if ((!gaps.groups || !gaps.groups.length) && (!gaps.uncovered || !gaps.uncovered.length)) {
        h += '<p>No gaps: your resume now evidences every keyword we extracted. Keep it that way — only add skills you can prove.</p>';
      } else {
        h += '<p>Learn the skill, add a project that proves it, save the edit — this report updates. Prices in USD; check the course page for current offers.</p>';
        (gaps.groups || []).forEach(function (g) {
          var c = g.course;
          h += '<div class="svrb-gap-group"><div class="svrb-chips">' + g.skills.map(function (s) {
              return '<span class="svrb-chip svrb-chip-miss">' + esc(s.term) + ' <small>' + (s.importance === 'must' ? 'must-have' : 'nice to have') + '</small></span>';
            }).join('') + '</div>'
            + '<h4>' + esc(c.title) + '</h4>'
            + '<p class="svrb-gap-meta">' + c.lessons + ' lessons' + (c.price ? ' · ' + esc(c.price) : '') + (g.skills.length > 1 ? ' · closes ' + g.skills.length + ' gaps' : '') + '</p>'
            + '<a class="svrb-btn svrb-btn-primary svrb-btn-small" href="' + esc(c.url) + '" target="_blank" rel="noopener">Close ' + (g.skills.length > 1 ? 'these gaps' : 'this gap') + ' →</a></div>';
        });
        if (gaps.uncovered && gaps.uncovered.length) {
          h += '<div class="svrb-gap-group svrb-gap-uncovered"><div class="svrb-chips">' + gaps.uncovered.map(function (s) {
              return '<span class="svrb-chip svrb-chip-miss">' + esc(s.term) + ' <small>' + (s.importance === 'must' ? 'must-have' : 'nice to have') + '</small></span>';
            }).join('') + '</div><h4>No Skillzversity course covers these yet</h4>'
            + '<p class="svrb-gap-meta">Honest answer: build these with practice and projects, and never claim them before you can prove them.</p>'
            + '<a class="svrb-btn svrb-btn-small" href="' + esc(gaps.catalogueUrl) + '" target="_blank" rel="noopener">Browse the catalogue</a></div>';
        }
      }
      h += '</div>';
      h += '<div class="svrb-card svrb-jobs" id="svrb-jobs"><h2>Jobs that fit you</h2><p class="svrb-meta">Finding real roles matched to your profile…</p></div>';
    }

    if (t.result.formatNotes && t.result.formatNotes.length) {
      h += '<div class="svrb-card"><h2>Format translation</h2><ul class="svrb-notes">' + t.result.formatNotes.map(function (n) { return '<li>✓ ' + esc(n) + '</li>'; }).join('') + '</ul></div>';
    }
    if (t.result.warnings && t.result.warnings.length) {
      h += '<div class="svrb-card"><h2>Make it stronger</h2><ul class="svrb-notes">' + t.result.warnings.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul></div>';
    }

    out.innerHTML = h;
    bindResultEvents();
    loadJobs(t);
  }

  // ------------------------------------------------------- jobs that fit
  function jobCardHtml(j) {
    var posted = j.ageDays === 0 ? 'today' : (j.ageDays === 1 ? 'yesterday' : j.ageDays + ' days ago');
    var eligChip = j.eligibilityLabel ? '<span class="svrb-chip svrb-chip-elig">' + esc(j.eligibilityLabel) + '</span>' : '';
    return '<div class="svrb-job">'
      + '<h4>' + esc(j.title) + '</h4>'
      + '<p class="svrb-job-meta">' + esc(j.company) + ' · ' + esc(j.location) + (j.jobType ? ' · ' + esc(j.jobType) : '') + '</p>'
      + '<p class="svrb-job-meta">Posted ' + esc(j.datePosted) + ' (' + posted + ') · via ' + esc(j.source) + '</p>'
      + '<div class="svrb-chips">' + eligChip + (j.reasons || []).map(function (r) { return '<span class="svrb-chip svrb-chip-job">' + esc(r) + '</span>'; }).join('') + '</div>'
      + '<a class="svrb-btn svrb-btn-primary svrb-btn-small" href="' + esc(j.url) + '" target="_blank" rel="noopener">View &amp; apply →</a>'
      + '</div>';
  }

  function jobsHtml(data) {
    var p = data.profile || {};
    var h = '<h2>Jobs that fit you</h2>';
    h += '<p class="svrb-meta">Based on your resume: <strong>' + esc(p.fieldLabel || 'General') + '</strong> · <strong>' + esc(p.levelLabel || '') + (/level$/.test(p.levelLabel || '') ? '' : ' level') + '</strong>'
      + (p.location ? ' · ' + esc(p.location) : '')
      + (p.skills && p.skills.length ? ' · ' + esc(p.skills.slice(0, 5).join(', ')) : '') + '. Real listings from public job boards — eligibility labels quote what each listing states; always check the posting itself before applying.</p>';
    var m = data.mismatch;
    if (m) {
      var line = '';
      if (m.levelGap) {
        line = 'This posting asks for ' + esc(m.targetLevelLabel) + '-level experience. Based on your resume, the roles below fit your current ' + esc(p.levelLabel) + (/level$/.test(p.levelLabel || '') ? '.' : ' level.');
      } else if (m.fieldGap) {
        line = 'This posting is in ' + esc(m.targetFieldLabel || 'a different field') + ', while your resume proves ' + esc(p.fieldLabel) + '. The roles below match the field you qualify for today.';
      } else {
        line = 'Your match to this posting is ' + (m.scoreAfter == null ? 'low' : m.scoreAfter + '/100') + ' — the roles below fit the skills your resume proves today.';
      }
      if (m.topGap && m.topGap.course) {
        line += ' To reach roles like the one you pasted, close your biggest gap first: <strong>' + esc(m.topGap.term) + '</strong> — <a href="' + esc(m.topGap.course.url) + '" target="_blank" rel="noopener">' + esc(m.topGap.course.title) + '</a>'
          + (m.topGap.course.price ? ' (' + esc(m.topGap.course.price) + ')' : '') + '.';
      }
      h += '<div class="svrb-jobs-mismatch"><p>' + line + '</p></div>';
    }
    if (data.fits && data.fits.length) {
      h += '<h3 class="svrb-jobs-sub">Fits you now</h3>' + data.fits.map(jobCardHtml).join('');
    }
    if (data.stretch && data.stretch.length) {
      h += '<h3 class="svrb-jobs-sub">Stretch — one level up</h3><p class="svrb-meta">These ask for more experience than your resume proves today. Worth a look after you close the gaps above — we label them honestly instead of calling them fits.</p>' + data.stretch.map(jobCardHtml).join('');
    }
    if (data.note) {
      h += '<p>' + esc(data.note) + '</p>';
    }
    h += '<p class="svrb-meta">Listings fetched ' + esc((data.fetchedAt || '').slice(0, 10)) + ' from Himalayas, MyJobMag, Arbeitnow and RemoteOK. Remote listings via <a href="https://himalayas.app" target="_blank" rel="noopener">Himalayas</a>; Nigeria listings via <a href="https://www.myjobmag.com" target="_blank" rel="noopener">MyJobMag</a> — apply links go to the source listing. An eligibility label describes what the listing states, not work authorization. Roles can close early; no outcome is guaranteed. Tailor this resume to each posting before you apply.</p>';
    return h;
  }

  function loadJobs(t) {
    var el = $('svrb-jobs');
    if (!el || !t) return;
    var key = (state.isGuest ? 'guest:' + state.guestToken : t.id) + ':' + (t.updatedAt || '');
    if (state.jobsCache[key]) {
      el.innerHTML = jobsHtml(state.jobsCache[key]);
      return;
    }
    ajax('svrb_jobs', state.isGuest ? { id: 0, guestToken: state.guestToken } : { id: t.id })
      .then(function (data) {
        state.jobsCache[key] = data;
        var el2 = $('svrb-jobs');
        if (el2 && state.current) el2.innerHTML = jobsHtml(data);
      })
      .catch(function () {
        var el3 = $('svrb-jobs');
        if (el3) el3.innerHTML = '<h2>Jobs that fit you</h2><p class="svrb-meta">Job suggestions are unavailable right now — your translation, score and exports are unaffected. Try again in a few minutes.</p>';
      });
  }

  function editFormHtml(r) {
    function field(label, id, value) {
      return '<div><label class="svrb-label" for="' + id + '">' + label + '</label><input type="text" id="' + id + '" value="' + esc(value || '') + '"></div>';
    }
    var h = '<div class="svrb-edit-grid">'
      + field('Name', 'svrb-e-name', r.name)
      + field('Headline', 'svrb-e-headline', r.headline)
      + field('Location (city, country)', 'svrb-e-location', r.location)
      + field('Email', 'svrb-e-email', r.email)
      + field('Phone', 'svrb-e-phone', r.phone)
      + '<div><label class="svrb-label" for="svrb-e-links">Links (one per line)</label><textarea id="svrb-e-links" rows="2">' + esc((r.links || []).join('\n')) + '</textarea></div>'
      + '</div>'
      + '<label class="svrb-label" for="svrb-e-summary">Professional summary</label><textarea id="svrb-e-summary" rows="3">' + esc(r.summary || '') + '</textarea>'
      + '<label class="svrb-label" for="svrb-e-skills">Skills (comma-separated)</label><input type="text" id="svrb-e-skills" value="' + esc((r.skills || []).join(', ')) + '">';
    (r.experience || []).forEach(function (job, i) {
      h += '<div class="svrb-edit-role"><strong>Role ' + (i + 1) + '</strong><div class="svrb-edit-grid">'
        + field('Role', 'svrb-e-role-' + i, job.role)
        + field('Company', 'svrb-e-company-' + i, job.company)
        + field('Dates', 'svrb-e-dates-' + i, job.dates)
        + field('Location', 'svrb-e-jloc-' + i, job.location)
        + '</div><label class="svrb-label" for="svrb-e-bullets-' + i + '">Bullets (one per line)</label><textarea id="svrb-e-bullets-' + i + '" rows="4">' + esc((job.bullets || []).join('\n')) + '</textarea></div>';
    });
    h += '<label class="svrb-label" for="svrb-e-certs">Certifications (one per line)</label><textarea id="svrb-e-certs" rows="2">' + esc((r.certifications || []).join('\n')) + '</textarea>'
      + '<label class="svrb-label" for="svrb-e-langs">Languages (comma-separated)</label><input type="text" id="svrb-e-langs" value="' + esc((r.languages || []).join(', ')) + '">'
      + '<p class="svrb-meta">Education and projects are kept as translated in this version — re-translate or edit the DOCX to change them. Only add skills you can prove; your score and gap report update when you save.</p>';
    return h;
  }

  function collectDraft() {
    var base = JSON.parse(JSON.stringify(state.current.result.resume));
    base.name = $('svrb-e-name').value.trim();
    base.headline = $('svrb-e-headline').value.trim();
    base.location = $('svrb-e-location').value.trim();
    base.email = $('svrb-e-email').value.trim();
    base.phone = $('svrb-e-phone').value.trim();
    base.links = $('svrb-e-links').value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
    base.summary = $('svrb-e-summary').value.trim();
    base.skills = $('svrb-e-skills').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
    base.experience = (base.experience || []).map(function (job, i) {
      return {
        role: $('svrb-e-role-' + i).value.trim(),
        company: $('svrb-e-company-' + i).value.trim(),
        dates: $('svrb-e-dates-' + i).value.trim(),
        location: $('svrb-e-jloc-' + i).value.trim(),
        bullets: $('svrb-e-bullets-' + i).value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean)
      };
    });
    base.certifications = $('svrb-e-certs').value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
    base.languages = $('svrb-e-langs').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
    return base;
  }

  function bindResultEvents() {
    document.querySelectorAll('.svrb-view-toggle button').forEach(function (btn) {
      btn.addEventListener('click', function () { state.view = btn.getAttribute('data-view'); state.editing = false; renderResult(); });
    });
    var pdfBtn = $('svrb-pdf'), docxBtn = $('svrb-docx'), copyBtn = $('svrb-copy');
    if (pdfBtn) pdfBtn.addEventListener('click', function () { if (state.editing) state.draft = collectDraft(); exportFile('pdf'); });
    if (docxBtn) docxBtn.addEventListener('click', function () { if (state.editing) state.draft = collectDraft(); exportFile('docx'); });
    if (copyBtn) copyBtn.addEventListener('click', function () {
      if (state.isGuest) { gateDownload(); return; }
      var resume = state.editing ? collectDraft() : state.current.result.resume;
      var text = plainText(resume);
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { showNotice('Resume text copied.'); }).catch(function () { showError('Copy failed — use the PDF or DOCX download instead.'); });
      } else {
        showError('Copy is not available in this browser — use the PDF or DOCX download instead.');
      }
    });
    var gotoJobBtn = $('svrb-goto-job');
    if (gotoJobBtn) gotoJobBtn.addEventListener('click', function () {
      if (jobEl) { jobEl.scrollIntoView({ behavior: 'smooth', block: 'center' }); jobEl.focus({ preventScroll: true }); }
    });
    var editBtn = $('svrb-edit');
    if (editBtn) editBtn.addEventListener('click', function () {
      state.draft = JSON.parse(JSON.stringify(state.current.result.resume));
      state.editing = true;
      renderResult();
    });
    var cancelBtn = $('svrb-cancel-edit');
    if (cancelBtn) cancelBtn.addEventListener('click', function () { state.editing = false; state.draft = null; renderResult(); });
    var saveBtn = $('svrb-save');
    if (saveBtn) saveBtn.addEventListener('click', function () {
      var draft = collectDraft();
      saveBtn.disabled = true;
      saveBtn.textContent = 'Saving…';
      ajax('svrb_update', state.isGuest ? { id: 0, guestToken: state.guestToken, resume: JSON.stringify(draft) } : { id: state.current.id, resume: JSON.stringify(draft) })
        .then(function (data) {
          state.current = data.translation;
          state.editing = false;
          state.draft = null;
          state.translations = state.isGuest ? [data.translation] : state.translations.map(function (t) { return t.id === data.translation.id ? data.translation : t; });
          renderAll();
          showNotice('Saved. Your ATS score, keyword chips and gap report now reflect your edits.');
        })
        .catch(function (e) { showError(e.message); saveBtn.disabled = false; saveBtn.textContent = 'Save edits'; });
    });
  }

  function renderSaved() {
    var card = $('svrb-saved-card');
    var wrap = $('svrb-saved');
    if (!card || !wrap) return;
    if (!state.translations.length) { card.hidden = true; return; }
    card.hidden = false;
    wrap.innerHTML = state.translations.map(function (t) {
      var score = (t.scoreBefore != null && t.scoreAfter != null) ? ' · ATS ' + t.scoreBefore + ' → ' + t.scoreAfter : '';
      var date = (t.createdAt || '').slice(0, 10);
      return '<div class="svrb-saved-row"><div class="svrb-saved-item' + (state.current && state.current.id === t.id ? ' svrb-active' : '') + '">'
        + '<button type="button" class="svrb-saved-open" data-open="' + t.id + '"><span class="svrb-saved-title">' + esc(t.title) + '</span><br><span class="svrb-saved-meta">' + esc(date) + score + '</span></button>'
        + '<button type="button" class="svrb-btn svrb-btn-small svrb-btn-danger-ghost" data-delete="' + t.id + '">Delete</button>'
        + '</div></div>';
    }).join('');
    wrap.querySelectorAll('[data-open]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = parseInt(btn.getAttribute('data-open'), 10);
        var found = state.translations.filter(function (t) { return t.id === id; })[0];
        if (found) { state.current = found; state.editing = false; state.view = 'translated'; renderAll(); }
      });
    });
    wrap.querySelectorAll('[data-delete]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var id = parseInt(btn.getAttribute('data-delete'), 10);
        if (btn.getAttribute('data-confirm') !== '1') {
          btn.setAttribute('data-confirm', '1');
          btn.textContent = 'Confirm delete';
          return;
        }
        ajax('svrb_delete', { id: id }).then(function () {
          state.translations = state.translations.filter(function (t) { return t.id !== id; });
          if (state.current && state.current.id === id) state.current = state.translations[0] || null;
          renderAll();
          showNotice('Version deleted, including its stored original.');
        }).catch(function (err) { showError(err.message); });
      });
    });
  }

  if ($('svrb-delete-all')) $('svrb-delete-all').addEventListener('click', function () {
    $('svrb-delete-all-text').textContent = 'This permanently deletes ' + state.translations.length + ' saved version(s) and every stored original CV. A bare usage count stays, with no content attached. This cannot be undone.';
    $('svrb-delete-all-confirm').hidden = false;
  });
  if ($('svrb-delete-all-no')) $('svrb-delete-all-no').addEventListener('click', function () { $('svrb-delete-all-confirm').hidden = true; });
  if ($('svrb-delete-all-yes')) $('svrb-delete-all-yes').addEventListener('click', function () {
    ajax('svrb_delete_all', {}).then(function (data) {
      state.translations = [];
      state.current = null;
      state.editing = false;
      $('svrb-delete-all-confirm').hidden = true;
      renderAll();
      showNotice('All your data was deleted: ' + data.deleted + ' version(s) and their originals are gone.');
    }).catch(function (e) { showError(e.message); });
  });

  function renderAll() {
    renderResult();
    renderSaved();
  }

  // ---------------------------------------------------------------- init
  updateCount();
  // Bootstrap a fresh session nonce (page-embedded nonces can go stale
  // behind caches), then load state.
  fetch(SVRB.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: (function () { var fd = new FormData(); fd.append('action', 'svrb_bootstrap'); return fd; })()
  }).then(function (r) { return r.json(); }).then(function (j) {
    if (!j || !j.success) throw new Error((j && j.data && j.data.message) || 'Could not load your builder.');
    SVRB.nonce = j.data.nonce;
    state.isGuest = !!j.data.isGuest;
    if (j.data.guestToken) {
      state.guestToken = j.data.guestToken;
      try { sessionStorage.setItem('svrb_guest_token', j.data.guestToken); } catch (e) {}
    }
    if (j.data.guest) state.guestRemaining = j.data.guest.remaining;
    state.translations = j.data.translations || [];
    state.current = state.translations[0] || null;
    renderAll();
  }).catch(function (e) {
    $('svrb-loading').hidden = true;
    $('svrb-empty').hidden = false;
    showError(e.message);
  });
})();
