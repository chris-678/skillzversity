(function () {
  'use strict';
  var cfg = window.SVLO_CFG || {};
  var app = document.getElementById('svlo-app');
  if (!app) return;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function readJson(r) {
    return r.text().then(function (text) {
      try { return JSON.parse(text); } catch (e) {
        if (r.status === 403 || r.status === 406) {
          return { success: false, data: { message: 'That file or text was blocked by site security. Try a smaller screenshot, or use guided questions.' } };
        }
        return { success: false, data: { message: 'The server sent an unreadable reply. Please try again.' } };
      }
    });
  }
  function post(action, payload) {
    var body = new FormData();
    body.append('action', 'svlo_' + action);
    body.append('nonce', cfg.nonce || '');
    body.append('payload', JSON.stringify(payload || {}));
    return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' }).then(readJson);
  }

  var larger = el('svlo-larger');
  if (larger) larger.addEventListener('click', function () {
    var on = app.classList.toggle('svlo-large');
    larger.setAttribute('aria-pressed', on ? 'true' : 'false');
    larger.textContent = on ? 'Normal text' : 'Larger text';
  });

  /* Tabs */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.svlo-tab'));
  function activateTab(tab, focus) {
    tabs.forEach(function (t) {
      var active = t === tab;
      t.classList.toggle('svlo-active', active);
      t.setAttribute('aria-selected', active ? 'true' : 'false');
      t.tabIndex = active ? 0 : -1;
      el('svlo-pane-' + t.dataset.tab).hidden = !active;
    });
    if (focus) tab.focus();
  }
  tabs.forEach(function (tab, index) {
    tab.addEventListener('click', function () { activateTab(tab, false); });
    tab.addEventListener('keydown', function (e) {
      var next = null;
      if (e.key === 'ArrowRight') next = tabs[(index + 1) % tabs.length];
      if (e.key === 'ArrowLeft') next = tabs[(index - 1 + tabs.length) % tabs.length];
      if (e.key === 'Home') next = tabs[0];
      if (e.key === 'End') next = tabs[tabs.length - 1];
      if (next) { e.preventDefault(); activateTab(next, true); }
    });
  });

  function updateHeadlineCount() {
    var field = el('svlo-headline');
    var counter = el('svlo-headline-count');
    if (field && counter) counter.textContent = field.value.length + ' of 220 characters';
  }
  el('svlo-headline').addEventListener('input', updateHeadlineCount);

  function fillProfile(p) {
    if (!p) return;
    // A new import fully replaces the old profile. Nothing mixes.
    el('svlo-name').value = p.name || '';
    el('svlo-headline').value = p.headline || '';
    el('svlo-about').value = p.about || '';
    el('svlo-experience').value = p.experience || '';
    el('svlo-skills').value = p.skills || '';
    el('svlo-education').value = p.education || '';
    el('svlo-proof').value = p.proof || cfg.portfolioUrl || '';
    updateHeadlineCount();
    var review = el('svlo-review-card');
    if (review) review.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  if (cfg.portfolioUrl && !el('svlo-proof').value) el('svlo-proof').value = cfg.portfolioUrl;
  updateHeadlineCount();

  /* Guided entry: no copying needed */
  el('svlo-guided-build').addEventListener('click', function () {
    var role = el('svlo-g-role').value.trim();
    var headline = el('svlo-g-headline').value.trim();
    fillProfile({
      name: el('svlo-g-name').value.trim(),
      headline: headline || role,
      about: el('svlo-g-about').value.trim(),
      experience: el('svlo-g-experience').value.trim(),
      skills: el('svlo-g-skills').value.trim(),
      education: el('svlo-g-education').value.trim(),
      proof: el('svlo-proof').value
    });
    el('svlo-source-status').textContent = 'Done. Review your profile sections below and fix anything before you score.';
  });

  /* Voice answers, typing fallback, no audio stored */
  document.querySelectorAll('.svlo-voice').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = el(btn.dataset.voice);
      var status = el('svlo-source-status');
      var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!Recognition) {
        status.textContent = 'Voice is not supported in this browser. Type your answer instead, it works the same.';
        target.focus();
        return;
      }
      var rec = new Recognition();
      rec.lang = navigator.language || 'en-US';
      rec.interimResults = false;
      btn.disabled = true;
      btn.textContent = 'Listening... tap your answer out loud';
      rec.onresult = function (event) {
        var text = '';
        for (var i = 0; i < event.results.length; i++) text += event.results[i][0].transcript;
        target.value = (target.value ? target.value.replace(/\s+$/, '') + '\n' : '') + text.trim();
        status.textContent = 'Voice answer added. Review it before you build.';
      };
      rec.onerror = function () { status.textContent = 'Voice did not work. Type your answer instead.'; };
      rec.onend = function () { btn.disabled = false; btn.textContent = 'Answer by voice'; };
      rec.start();
    });
  });

  el('svlo-parse').addEventListener('click', function () {
    var status = el('svlo-source-status');
    status.textContent = 'Splitting into sections...';
    post('parse', { raw: el('svlo-raw').value }).then(function (res) {
      if (res.success) {
        fillProfile(res.data.profile);
        status.textContent = 'Done. Review each section below and fix anything we split wrongly.';
      } else {
        status.textContent = (res.data && res.data.message) || 'Could not split that text.';
      }
    }).catch(function () { status.textContent = 'Network problem. Please try again.'; });
  });

  el('svlo-ocr').addEventListener('click', function () {
    var status = el('svlo-source-status');
    var files = el('svlo-file').files;
    if (!files.length) { status.textContent = 'Choose one or more screenshots, or a PDF first.'; return; }
    if (files.length > 5) { status.textContent = 'Upload up to 5 screenshots at a time.'; return; }
    status.textContent = 'Reading your file...';
    var body = new FormData();
    body.append('action', 'svlo_ocr');
    body.append('nonce', cfg.nonce || '');
    for (var i = 0; i < files.length; i++) body.append('files[]', files[i]);
    fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' }).then(readJson)
      .then(function (res) {
        if (res.success) {
          fillProfile(res.data.profile);
          status.textContent = 'Read ' + (res.data.filesRead || 1) + ' file(s) and merged them. Review each section below and correct anything misread.';
        } else {
          status.textContent = (res.data && res.data.message) || 'Could not read that file.';
        }
      }).catch(function () { status.textContent = 'Network problem. Please try again.'; });
  });

  el('svlo-pull').addEventListener('click', function () {
    var status = el('svlo-source-status');
    status.textContent = 'Pulling your saved data...';
    post('pull', {}).then(function (res) {
      if (res.success) {
        fillProfile(res.data.profile);
        status.textContent = 'Pulled from your ' + (res.data.found || []).join(' and ') + '. Review below.';
      } else {
        status.textContent = (res.data && res.data.message) || 'Nothing to pull yet.';
      }
    }).catch(function () { status.textContent = 'Network problem. Please try again.'; });
  });

  /* Track search */
  var trackSearchWords = {
    'data-analyst': 'data analysis analytics analyst reporting dashboard insights statistics data donnees datos',
    'excel': 'spreadsheet spreadsheets pivot vlookup sheets microsoft office',
    'sql': 'database databases query queries mysql postgres',
    'power-bi': 'powerbi dashboard dashboards dax reporting business intelligence bi',
    'business-analyst': 'ba requirements process systems analyst',
    'software-developer': 'programmer coder coding web developer engineer software engineering frontend backend full stack javascript php python java',
    'it-support': 'help desk helpdesk technician computer support desktop network systems admin',
    'cybersecurity': 'security analyst soc infosec cyber information security network security',
    'ai-machine-learning': 'artificial intelligence ml data science machine learning ai engineer prompt',
    'project-manager': 'pm agile scrum delivery programme program manager coordinator',
    'product-manager': 'pm product owner roadmap product management',
    'admin-office-assistant': 'secretary office clerk administration administrative assistant pa personal assistant',
    'virtual-assistant': 'remote assistant va online assistant work from home',
    'finance-accounting': 'accountant bookkeeper bookkeeping payroll audit accounts finance officer',
    'human-resources': 'hr recruiter recruitment hiring people officer talent',
    'banking-financial-services': 'bank teller loan loans loan officer mortgage banker financial advisor insurance',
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
    'healthcare-support': 'nurse nursing care worker psw personal support worker hospital clinic patient caregiver health aide midwife infirmiere enfermera soignant cuidador',
    'teaching-education': 'teacher tutor school classroom lecturer educator instructor enseignante enseignant professeur maestra maestro profesora profesor',
    'hospitality-food-service': 'waiter waitress server chef cook restaurant hotel barista kitchen hospitality',
    'security-guard': 'security officer guard patrol bouncer watchman',
    'trades-construction': 'electrician plumber carpenter welder mechanic construction builder painter mason trades artisan plombier electricien fontanero electricista',
    'transport-driving': 'driver truck delivery chauffeur taxi courier conducteur chauffeur conductor',
    'cleaning-services': 'cleaner janitor housekeeper custodian cleaning femme de menage limpiadora limpiador conserje',
    'childcare': 'nanny babysitter childcare child minder nounou ninera cuidadora',
    'beauty-personal-care': 'hairdresser barber esthetician makeup nail tailor seamstress coiffeur coiffeuse barbero peluquera sastre',
    'agriculture': 'farmer farm gardener landscaper agriculture agriculteur agricultor jardinero',
    'photography-video': 'photographer videographer video editor filmmaker photographe fotografo camarografo',
    'translation-languages': 'translator interpreter linguist traducteur interprete traductor interprete',
    'legal': 'lawyer attorney paralegal solicitor avocat abogado juriste',
    'medical-healthcare': 'doctor physician surgeon dentist midwife clinician medecin docteur medico doctor dentiste dentista infirmiere enfermera',
    'pharmacy': 'pharmacist pharmacy dispenser pharmacien farmaceutico farmaceutica',
    'social-work-community': 'social worker community case worker youth worker travailleur social trabajador social',
    'real-estate': 'real estate agent realtor property estate agent agent immobilier agente inmobiliario',
    'ministry-faith': 'pastor minister chaplain missionary church pasteur pastor iglesia eglise',
    'student-newcomer': 'student graduate newcomer intern trainee etudiant estudiante recien llegado',
    'general': 'any job general other not sure'
  };
  var catalogue = [];
  Object.keys(cfg.trackGroups || {}).forEach(function (group) {
    Object.keys(cfg.trackGroups[group]).forEach(function (key) {
      catalogue.push({ key: key, label: cfg.trackGroups[group][key], group: group });
    });
  });
  var state = { track: '', picked: false, activeIndex: -1, suggestions: [] };

  var pickerExtras = document.createElement('div');
  pickerExtras.innerHTML =
    '<p class="svlo-try">Try: ' +
    '<button type="button" class="svlo-try-btn" data-try="nurse">nurse</button>' +
    '<button type="button" class="svlo-try-btn" data-try="electrician">electrician</button>' +
    '<button type="button" class="svlo-try-btn" data-try="teacher">teacher</button>' +
    '<button type="button" class="svlo-try-btn" data-try="data analyst">data analyst</button></p>' +
    '<p class="svlo-sr-only" id="svlo-track-status" aria-live="polite"></p>' +
    '<div id="svlo-selected-track"></div>';
  el('svlo-track-picker').appendChild(pickerExtras);

  function searchTracks(term) {
    var tokens = term.toLowerCase().split(/\s+/).filter(Boolean);
    if (!tokens.length || (tokens.length === 1 && tokens[0].length < 2)) return [];
    var scored = [];
    catalogue.forEach(function (t, order) {
      var label = t.label.toLowerCase();
      var words = (trackSearchWords[t.key] || '').split(/\s+/);
      var score = 0, all = true;
      tokens.forEach(function (tok) {
        var best = 0;
        if (label.split(/[^a-z0-9]+/).indexOf(tok) !== -1) best = 100;
        else if (words.indexOf(tok) !== -1) best = 95;
        else if (tok.length >= 3 && label.indexOf(tok) === 0) best = 90;
        else if (tok.length >= 3 && words.some(function (w) { return w.indexOf(tok) === 0; })) best = 75;
        else if (tok.length >= 5 && label.indexOf(tok) !== -1) best = 70;
        else if (tok.length >= 5 && words.concat(label.split(/[^a-z0-9]+/)).some(function (w) {
          if (Math.abs(w.length - tok.length) > 1) return false;
          var diff = 0, i = 0, j = 0;
          while (i < w.length && j < tok.length) {
            if (w[i] === tok[j]) { i++; j++; }
            else { diff++; if (w.length > tok.length) i++; else if (tok.length > w.length) j++; else { i++; j++; } }
            if (diff > 1) return false;
          }
          return diff + (w.length - i) + (tok.length - j) <= 1;
        })) best = 60;
        if (!best) all = false;
        score += best;
      });
      if (all) scored.push({ track: t, score: score, order: order });
    });
    scored.sort(function (a, b) { return b.score - a.score || a.order - b.order; });
    return scored.slice(0, 8).map(function (x) { return x.track; });
  }

  function renderSelected() {
    var box = el('svlo-selected-track');
    if (!state.picked) {
      box.innerHTML = '<p class="svlo-hint">Type your job above and tap the matching role.</p>';
      return;
    }
    var t = catalogue.filter(function (x) { return x.key === state.track; })[0];
    box.innerHTML = '<div class="svlo-selected">You picked: <strong>' + esc(t ? t.label : state.track) + '</strong>' +
      (t ? ' (' + esc(t.group) + ')' : '') +
      ' <button type="button" class="svlo-textbtn" id="svlo-change-track">Change</button></div>';
    el('svlo-change-track').addEventListener('click', function () {
      state.picked = false; state.track = '';
      el('svlo-track-search').value = '';
      renderSelected();
      el('svlo-track-search').focus();
    });
  }
  renderSelected();

  function pickTrack(t) {
    state.track = t.key;
    state.picked = true;
    el('svlo-track-search').value = t.label;
    hideSuggestions();
    renderSelected();
    el('svlo-track-status').textContent = 'Selected ' + t.label;
  }
  function hideSuggestions() {
    var list = el('svlo-track-listbox');
    list.hidden = true;
    el('svlo-track-search').setAttribute('aria-expanded', 'false');
    el('svlo-track-search').removeAttribute('aria-activedescendant');
    state.activeIndex = -1;
  }
  function showSuggestions() {
    var term = el('svlo-track-search').value;
    state.suggestions = searchTracks(term);
    var list = el('svlo-track-listbox');
    if (!term.trim()) { hideSuggestions(); return; }
    if (!state.suggestions.length) {
      list.innerHTML = '<li role="option" id="svlo-option-0" aria-selected="false" data-key="general">No exact match. Use General and paste a job posting below.<small>Any Job</small></li>';
    } else {
      list.innerHTML = state.suggestions.map(function (t, i) {
        return '<li role="option" id="svlo-option-' + i + '" aria-selected="' + (i === state.activeIndex) + '" data-key="' + esc(t.key) + '">' + esc(t.label) + '<small>' + esc(t.group) + '</small></li>';
      }).join('');
    }
    list.hidden = false;
    el('svlo-track-search').setAttribute('aria-expanded', 'true');
    el('svlo-track-status').textContent = state.suggestions.length + (state.suggestions.length === 1 ? ' matching role' : ' matching roles');
    list.querySelectorAll('li').forEach(function (li) {
      li.addEventListener('click', function () {
        var t = catalogue.filter(function (x) { return x.key === li.dataset.key; })[0];
        if (t) pickTrack(t);
      });
    });
  }
  var searchInput = el('svlo-track-search');
  searchInput.addEventListener('input', function () { state.activeIndex = -1; showSuggestions(); });
  searchInput.addEventListener('keydown', function (e) {
    var items = el('svlo-track-listbox').querySelectorAll('li');
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (!items.length) return;
      state.activeIndex = e.key === 'ArrowDown'
        ? Math.min(items.length - 1, state.activeIndex + 1)
        : Math.max(0, state.activeIndex - 1);
      items.forEach(function (li, i) { li.setAttribute('aria-selected', i === state.activeIndex ? 'true' : 'false'); });
      if (items[state.activeIndex]) searchInput.setAttribute('aria-activedescendant', items[state.activeIndex].id);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      var li = items[state.activeIndex] || items[0];
      if (li) {
        var t = catalogue.filter(function (x) { return x.key === li.dataset.key; })[0];
        if (t) pickTrack(t);
      }
    } else if (e.key === 'Escape') {
      hideSuggestions();
    }
  });
  document.querySelectorAll('.svlo-try-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      searchInput.value = btn.dataset.try;
      showSuggestions();
      searchInput.focus();
    });
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest || !e.target.closest('.svlo-combobox')) hideSuggestions();
  });
  searchInput.addEventListener('blur', function () { setTimeout(hideSuggestions, 150); });

  /* Rubric is server-rendered so it exists without JavaScript. */
  /* Results */
  function copyBtn(text, label) {
    return '<button type="button" class="svlo-btn svlo-copy" data-copy="' + esc(text) + '">' + esc(label || 'Copy') + '</button>';
  }
  function bindCopy(scope) {
    scope.querySelectorAll('.svlo-copy').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var text = btn.dataset.copy;
        var originalLabel = btn.textContent;
        function done() {
          btn.textContent = 'Copied';
          var live = el('svlo-copy-status');
          if (live) live.textContent = originalLabel + ' done. Replace any square-bracket placeholder before pasting to LinkedIn.';
          setTimeout(function () { btn.textContent = originalLabel; }, 1600);
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(done).catch(function () { fallback(); });
        } else fallback();
        function fallback() {
          var ta = document.createElement('textarea');
          ta.value = text;
          document.body.appendChild(ta);
          ta.select();
          try { document.execCommand('copy'); } catch (e) {}
          document.body.removeChild(ta);
          done();
        }
      });
    });
  }

  function renderReport(r) {
    var html = '<div class="svlo-card"><h2 id="svlo-results-heading" tabindex="-1">Your profile score</h2>';
    html += '<div class="svlo-score-hero"><div><div class="svlo-score-num">' + r.scoreBefore.total + '</div><div>Before, out of 100</div></div>' +
      '<div class="svlo-score-arrow" aria-hidden="true">→</div>' +
      '<div><div class="svlo-score-num">' + r.scoreAfter.total + '</div><div>After applying rewrites, estimate</div></div>' +
      '<div>Target role: <strong>' + esc(r.trackLabel) + '</strong></div></div>';
    if (r.afterAssumptions) html += '<p class="svlo-hint">' + esc(r.afterAssumptions) + '</p>';
    html += '<p class="svlo-flag">Replace every square-bracket placeholder with your true detail before copying anything to LinkedIn.</p>';
    Object.keys(cfg.rubric || {}).forEach(function (key) {
      var meta = cfg.rubric[key];
      var before = r.scoreBefore.parts[key] || 0;
      var after = r.scoreAfter.parts[key] || 0;
      html += '<div class="svlo-bar-row"><span>' + esc(meta.label) + '</span>' +
        '<span class="svlo-bar" role="img" aria-label="' + esc(meta.label) + ' before ' + before + ', after estimate ' + after + ' of ' + meta.max + '"><i style="width:' + Math.round(after / meta.max * 100) + '%"></i><em style="left:' + Math.round(before / meta.max * 100) + '%" title="Before"></em></span>' +
        '<span>' + before + ' → ' + after + '/' + meta.max + '</span></div>' +
        '<p class="svlo-why">' + esc(r.scoreBefore.why[key] || '') + '</p>';
    });

    html += '<h3>Headline options</h3><p class="svlo-hint">LinkedIn allows 220 characters. Pick one, edit it in your voice, paste it yourself.</p>';
    r.headlines.forEach(function (h) {
      html += '<div class="svlo-copybox">' + esc(h.text) + '<div class="svlo-meta">' + h.chars + ' of ' + h.limit + ' characters</div></div>' + copyBtn(h.text, 'Copy headline');
    });

    html += '<h3>About section rewrite</h3><div class="svlo-copybox">' + esc(r.about.text) +
      '<div class="svlo-meta">' + r.about.chars + ' of ' + r.about.limit + ' characters</div></div>' + copyBtn(r.about.text, 'Copy About');

    html += '<h3>Experience bullets</h3>';
    if (!r.bullets.length) html += '<p class="svlo-hint">No experience bullets were given. Add one line per achievement and run again.</p>';
    r.bullets.forEach(function (b) {
      html += '<div class="svlo-copybox">' + esc(b.improved) + '</div>' + copyBtn(b.improved, 'Copy bullet');
      if (b.flag) html += '<p class="svlo-flag">' + esc(b.flag) + '</p>';
    });

    html += '<h3>Skills and keywords</h3><p><strong>Add now, supported by your history:</strong></p><div class="svlo-chips">' +
      (r.supportedKeywords.length ? r.supportedKeywords.map(function (k) { return '<span>' + esc(k) + '</span>'; }).join('') : '<span>None proven yet</span>') + '</div>';
    html += '<p><strong>Learn first, then add:</strong></p>';
    if (!r.gapKeywords.length) html += '<p class="svlo-hint">No gaps against the target keyword list. Keep proof current.</p>';
    r.gapKeywords.forEach(function (g) {
      html += '<div class="svlo-check-item"><strong>' + esc(g.keyword) + '</strong> ';
      if (g.link) {
        html += 'Learn it: <a href="' + esc(g.link.lessonUrl || g.link.courseUrl) + '">' + esc(g.link.lessonTitle || g.link.courseTitle) + '</a>';
      } else if (g.note) {
        html += esc(g.note);
      } else {
        html += 'No matching Skillzversity course yet. Learn it from a trusted source, then add it.';
      }
      html += '</div>';
    });
    html += '<p class="svlo-hint">Pin your top skills in this order: ' + esc((r.topSkillsOrder || []).join(', ')) + '</p>';

    html += '<h3>Completeness checklist</h3>';
    r.checklist.forEach(function (c) {
      html += '<div class="svlo-check-item"><span class="' + (c.done ? 'svlo-done' : 'svlo-todo') + '">' + (c.done ? 'Done' : 'To do') + '</span> <strong>' + esc(c.title) + '</strong><p class="svlo-why">' + esc(c.tip) + '</p></div>';
    });

    html += '<h3>Content starter pack</h3><p class="svlo-hint">Five post ideas from your real work. No engagement bait, no invented stories.</p>';
    r.postIdeas.forEach(function (idea) {
      html += '<div class="svlo-copybox"><strong>' + esc(idea.hook) + '</strong>\n' + esc(idea.idea) + '</div>' + copyBtn(idea.hook + '\n\n' + idea.idea, 'Copy idea');
    });

    html += '<h3>Recommendation request drafts</h3>';
    r.recommendationMessages.forEach(function (m) {
      html += '<div class="svlo-copybox">' + esc(m) + '</div>' + copyBtn(m, 'Copy message');
    });

    var dl = cfg.downloadBase + '&report=' + encodeURIComponent(r.reportId) + '&token=' + encodeURIComponent(r.claimToken);
    html += '<h3>Full report download</h3><p class="svlo-hint">Copy-ready in LinkedIn edit order: headline, About, experience, skills, featured, recommendations.</p>' +
      '<a class="svlo-btn svlo-btn-primary" href="' + esc(dl + '&format=pdf') + '">Download PDF report</a>' +
      '<a class="svlo-btn" href="' + esc(dl + '&format=txt') + '">Download text report</a>' +
      '<p class="svlo-hint">Apply every change yourself on LinkedIn. We never log in to your account, scrape LinkedIn, or automate engagement. This tool is not affiliated with LinkedIn.</p>';
    html += '</div>';
    var box = el('svlo-results');
    box.innerHTML = html;
    bindCopy(box);
    try { sessionStorage.setItem('svlo_report', JSON.stringify(r)); } catch (e) {}
    box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    var heading = el('svlo-results-heading');
    if (heading) heading.focus({ preventScroll: true });
  }

  el('svlo-optimize').addEventListener('click', function () {
    var status = el('svlo-status');
    if (!state.picked) {
      status.textContent = 'Pick your target role from the search suggestions first.';
      searchInput.focus();
      return;
    }
    var checks = {};
    document.querySelectorAll('[data-check]').forEach(function (box) { checks[box.dataset.check] = box.checked; });
    status.textContent = 'Scoring and rewriting. This can take up to a minute...';
    el('svlo-optimize').disabled = true;
    post('optimize', {
      name: el('svlo-name').value,
      headline: el('svlo-headline').value,
      about: el('svlo-about').value,
      experience: el('svlo-experience').value,
      skills: el('svlo-skills').value,
      education: el('svlo-education').value,
      proof: el('svlo-proof').value,
      checks: checks,
      track: state.track,
      posting: el('svlo-posting').value,
      partner: cfg.partner || ''
    }).then(function (res) {
      el('svlo-optimize').disabled = false;
      if (res.success) {
        status.textContent = 'Done. Your report is below.';
        renderReport(res.data.report);
      } else {
        status.textContent = (res.data && res.data.message) || 'Something went wrong. Your text stays on this screen.';
      }
    }).catch(function () {
      el('svlo-optimize').disabled = false;
      status.textContent = 'Network problem. Your text stays on this screen. Please try again.';
    });
  });
  /* Saved reports: claimed guest reports and signed-in history are reachable here. */
  function renderSaved(reports) {
    var box = el('svlo-saved');
    if (!box || !reports || !reports.length) return;
    var html = '<div class="svlo-card"><h2>Your saved reports</h2>';
    reports.forEach(function (r) {
      var dl = cfg.downloadBase + '&report=' + encodeURIComponent(r.id);
      html += '<div class="svlo-check-item"><strong>' + esc(r.trackLabel) + '</strong> — ' +
        r.scoreBefore + ' to ' + r.scoreAfter + ' estimate, ' + esc(r.createdAt) + '<br>' +
        '<a class="svlo-btn" href="' + esc(dl + '&format=pdf') + '">Download PDF</a>' +
        '<a class="svlo-btn" href="' + esc(dl + '&format=txt') + '">Download text</a>' +
        '<button type="button" class="svlo-btn svlo-delete-report" data-id="' + r.id + '">Delete report</button></div>';
    });
    html += '</div>';
    box.innerHTML = html;
    box.querySelectorAll('.svlo-delete-report').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (!window.confirm('Delete this saved report? This cannot be undone.')) return;
        post('delete_report', { id: btn.dataset.id }).then(function (res) {
          if (res.success) { btn.closest('.svlo-check-item').remove(); }
        });
      });
    });
  }
  if (cfg.loggedIn) {
    post('load', {}).then(function (res) {
      if (res.success) renderSaved(res.data.reports);
    }).catch(function () {});
  }
  try {
    var savedReport = sessionStorage.getItem('svlo_report');
    if (savedReport && !el('svlo-results').innerHTML) {
      renderReport(JSON.parse(savedReport));
    }
  } catch (e) {}
})();
