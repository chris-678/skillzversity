/* Skillzversity Interview Practice Studio */
(function () {
  'use strict';
  var cfg = window.SVIP || {};
  var stage = document.getElementById('svip-stage');
  if (!stage) return;

  var state = {
    nonce: cfg.nonce || '',
    isGuest: !!cfg.isGuest,
    guest: null,
    saved: [],
    track: 'data-analyst',
    level: 'entry',
    count: 5,
    session: null,
    qIndex: 0,
    mode: 'first', // first | retry | followup
    followUpQuestion: '',
    timerId: null,
    secondsLeft: 0,
    recognition: null,
    recording: false
  };

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function post(action, data) {
    var body = new URLSearchParams();
    body.set('action', action);
    body.set('nonce', state.nonce);
    Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
    return fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (r) { return r.json(); });
  }

  function stopTimer() {
    if (state.timerId) { clearInterval(state.timerId); state.timerId = null; }
  }
  function stopVoice() {
    if (state.recognition && state.recording) {
      try { state.recognition.stop(); } catch (e) { /* already stopped */ }
    }
    state.recording = false;
    if (window.speechSynthesis) { window.speechSynthesis.cancel(); }
  }

  var largeBtn = document.getElementById('svip-large-text');
  if (largeBtn) {
    largeBtn.addEventListener('click', function () {
      var app = document.getElementById('svip-app');
      var on = app.classList.toggle('svip-large');
      largeBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      largeBtn.textContent = on ? 'Normal text' : 'Larger text';
    });
  }

  function rubricHtml() {
    var items = '';
    Object.keys(cfg.rubric || {}).forEach(function (key) {
      var r = cfg.rubric[key];
      items += '<div class="svip-rubric-item"><b>' + esc(r.label) + ' — ' + r.max + ' points</b><span>' + esc(r.about) + '</span></div>';
    });
    return '<h3>How you are graded — 100 points, no mystery</h3><div class="svip-rubric">' + items + '</div>' +
      '<p class="svip-meta">We grade only what you actually say. We never invent experience or numbers for you. A short or vague answer scores low, and the coach tells you exactly why.</p>';
  }

  function chipsHtml(group, options, active) {
    var html = '<div class="svip-chips" role="group">';
    Object.keys(options).forEach(function (key) {
      html += '<button type="button" class="svip-chipbtn' + (key === active ? ' svip-active' : '') +
        '" data-group="' + group + '" data-value="' + esc(key) + '" aria-pressed="' + (key === active ? 'true' : 'false') + '">' +
        esc(options[key]) + '</button>';
    });
    return html + '</div>';
  }

  var trackSearchWords = {
    'data-analyst': 'data analysis analytics analyst reporting dashboard insights statistics',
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

  function trackCatalogue() {
    var list = [];
    var groups = cfg.trackGroups || {};
    Object.keys(groups).forEach(function (groupName) {
      Object.keys(groups[groupName]).forEach(function (key) {
        list.push({ key: key, label: groups[groupName][key], group: groupName });
      });
    });
    if (!list.length) {
      Object.keys(cfg.tracks || {}).forEach(function (key) {
        list.push({ key: key, label: cfg.tracks[key], group: '' });
      });
    }
    return list;
  }

  function trackLabel(key) {
    var found = trackCatalogue().filter(function (t) { return t.key === key; })[0];
    return found ? found.label : key;
  }

  function trackGroup(key) {
    var found = trackCatalogue().filter(function (t) { return t.key === key; })[0];
    return found ? found.group : '';
  }

  function searchTracks(term) {
    var tokens = term.toLowerCase().split(/\s+/).filter(Boolean);
    if (!tokens.length) return [];
    var scored = [];
    trackCatalogue().forEach(function (t, order) {
      var label = t.label.toLowerCase();
      var words = (trackSearchWords[t.key] || '').toLowerCase();
      var group = t.group.toLowerCase();
      var score = 0;
      var allMatch = true;
      tokens.forEach(function (tok) {
        var best = 0;
        if (label.indexOf(tok) === 0) best = 100;
        else if (label.split(/[^a-z0-9]+/).some(function (w) { return w.indexOf(tok) === 0; })) best = 90;
        else if (label.indexOf(tok) !== -1) best = 70;
        else if (words.split(/\s+/).some(function (w) { return w.indexOf(tok) === 0; })) best = 60;
        else if (tok.length >= 5 && words.indexOf(tok) !== -1) best = 50;
        else if (group.indexOf(tok) !== -1) best = 30;
        if (!best || (tokens.length > 1 && best < 50)) allMatch = false;
        score += best;
      });
      if (allMatch) scored.push({ track: t, score: score, order: order });
    });
    if (scored.some(function (s) { return s.score >= 50; })) {
      scored = scored.filter(function (s) { return s.score >= 50; });
    }
    scored.sort(function (a, b) {
      return b.score - a.score || a.order - b.order;
    });
    return scored.slice(0, 8).map(function (s) { return s.track; });
  }

  function trackPickerHtml() {
    return '<label class="svip-label" for="svip-track-search">What job are you practising for?</label>' +
      '<div class="svip-combobox">' +
      '<input type="search" id="svip-track-search" class="svip-search" autocomplete="off" ' +
      'placeholder="Type your job, for example nurse, cashier, data analyst" ' +
      'role="combobox" aria-expanded="false" aria-controls="svip-track-listbox" ' +
      'aria-autocomplete="list" aria-label="Type your job to see matching roles">' +
      '<ul class="svip-suggestions" id="svip-track-listbox" role="listbox" aria-label="Matching roles" hidden></ul>' +
      '</div>' +
      '<p class="svip-try">Try: ' +
      '<button type="button" class="svip-try-btn" data-try="nurse">nurse</button>' +
      '<button type="button" class="svip-try-btn" data-try="cashier">cashier</button>' +
      '<button type="button" class="svip-try-btn" data-try="warehouse">warehouse</button>' +
      '<button type="button" class="svip-try-btn" data-try="teacher">teacher</button></p>' +
      '<p class="svip-sr-only" id="svip-track-status" aria-live="polite"></p>' +
      '<div class="svip-selected-track" id="svip-selected-track"></div>';
  }

  function renderSelectedTrack() {
    var box = document.getElementById('svip-selected-track');
    if (!box) return;
    var group = trackGroup(state.track);
    box.innerHTML = '<span class="svip-selected-text">You picked: <strong>' + esc(trackLabel(state.track)) + '</strong>' +
      (group ? ' <span class="svip-selected-group">(' + esc(group) + ')</span>' : '') + '</span>' +
      '<button type="button" class="svip-change-track" id="svip-change-track">Change</button>';
    var change = document.getElementById('svip-change-track');
    change.addEventListener('click', function () {
      var input = document.getElementById('svip-track-search');
      if (input) { input.value = ''; input.focus(); }
    });
  }

  function selectTrack(key, fillSearch) {
    state.track = key;
    renderSelectedTrack();
    var input = document.getElementById('svip-track-search');
    if (input && fillSearch) input.value = trackLabel(key);
    closeSuggestions();
    var status = document.getElementById('svip-track-status');
    if (status) status.textContent = trackLabel(key) + ' selected.';
  }

  function closeSuggestions() {
    var list = document.getElementById('svip-track-listbox');
    var input = document.getElementById('svip-track-search');
    if (list) list.hidden = true;
    if (input) {
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    }
  }

  function wireTrackSearch() {
    var input = document.getElementById('svip-track-search');
    var list = document.getElementById('svip-track-listbox');
    var status = document.getElementById('svip-track-status');
    if (!input || !list) return;
    renderSelectedTrack();
    stage.querySelectorAll('.svip-try-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        input.value = btn.getAttribute('data-try');
        input.focus();
        showSuggestions();
      });
    });
    var activeIndex = -1;
    var current = [];

    function setActive(index) {
      var options = list.querySelectorAll('[role="option"]');
      activeIndex = index;
      options.forEach(function (opt, i) {
        var on = i === index;
        opt.classList.toggle('svip-suggestion-active', on);
        opt.setAttribute('aria-selected', on ? 'true' : 'false');
        if (on) input.setAttribute('aria-activedescendant', opt.id);
      });
      if (index < 0) input.removeAttribute('aria-activedescendant');
    }

    function showSuggestions() {
      var term = input.value.trim();
      if (!term) { closeSuggestions(); current = []; return; }
      current = searchTracks(term);
      activeIndex = -1;
      if (!current.length) {
        list.innerHTML = '<li class="svip-no-match" role="presentation">No role matches that yet. ' +
          'Try a shorter word, pick General Interview below, or paste your job posting further down this page.</li>' +
          '<li class="svip-suggestion" role="option" id="svip-opt-general" data-track="general" aria-selected="false">' +
          '<span class="svip-suggestion-name">General Interview</span>' +
          '<span class="svip-suggestion-group">Any Job</span></li>';
        current = [{ key: 'general', label: 'General Interview', group: 'Any Job' }];
        if (status) status.textContent = 'No role matches that yet. General Interview is suggested.';
      } else {
        list.innerHTML = current.map(function (t) {
          return '<li class="svip-suggestion" role="option" id="svip-opt-' + esc(t.key) +
            '" data-track="' + esc(t.key) + '" aria-selected="false">' +
            '<span class="svip-suggestion-name">' + esc(t.label) + '</span>' +
            (t.group ? '<span class="svip-suggestion-group">' + esc(t.group) + '</span>' : '') + '</li>';
        }).join('');
        if (status) {
          status.textContent = current.length + (current.length === 1 ? ' role matches. ' : ' roles match. ') +
            'Use the arrow keys and Enter, or tap one.';
        }
      }
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      list.querySelectorAll('[role="option"]').forEach(function (opt) {
        opt.addEventListener('mousedown', function (e) {
          e.preventDefault();
          selectTrack(opt.getAttribute('data-track'), true);
          input.blur();
        });
      });
    }

    input.addEventListener('input', showSuggestions);
    input.addEventListener('focus', function () {
      if (input.value.trim()) { input.select(); showSuggestions(); }
    });
    input.addEventListener('keydown', function (e) {
      var options = list.querySelectorAll('[role="option"]');
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (list.hidden) { showSuggestions(); return; }
        if (!options.length) return;
        var next = e.key === 'ArrowDown'
          ? (activeIndex + 1) % options.length
          : (activeIndex - 1 + options.length) % options.length;
        setActive(next);
      } else if (e.key === 'Enter') {
        if (!list.hidden && current.length) {
          e.preventDefault();
          var pick = current[activeIndex >= 0 ? activeIndex : 0];
          selectTrack(pick.key, true);
          input.blur();
        }
      } else if (e.key === 'Escape') {
        closeSuggestions();
      } else if (e.key === 'Tab') {
        closeSuggestions();
      }
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest || !e.target.closest('.svip-combobox')) closeSuggestions();
    });
  }

  function renderEntry(notice) {
    stopTimer(); stopVoice();
    state.session = null;
    var guestLine = '';
    if (state.isGuest && state.guest) {
      guestLine = state.guest.remaining > 0
        ? '<p class="svip-meta">Guests get one full session a day. Yours is ready when you are.</p>'
        : '<p class="svip-meta">You have used your free guest session for today. A free account gives unlimited practice and saved reports.</p>';
    }
    var savedHtml = '';
    if (!state.isGuest && state.saved.length) {
      savedHtml = '<section class="svip-card"><h2>Your saved practice</h2>' + state.saved.map(function (s) {
        var score = (s.avgFirst !== null && s.avgFinal !== null)
          ? 'Average ' + s.avgFirst + ' to ' + s.avgFinal + ' of 100'
          : (s.status === 'finished' ? 'Finished' : 'In progress');
        return '<div class="svip-saved-item"><div><div class="svip-saved-title">' + esc(s.title) + '</div>' +
          '<div class="svip-saved-meta">' + esc(score) + ' · ' + esc(String(s.createdAt).slice(0, 10)) + '</div></div>' +
          '<button type="button" class="svip-btn" data-delete-session="' + s.id + '">Delete</button></div>';
      }).join('') +
      '<div class="svip-actions"><button type="button" class="svip-btn" id="svip-delete-all">Delete all my practice data</button></div></section>';
    }
    stage.innerHTML =
      (notice ? '<div class="svip-notice" role="status">' + esc(notice) + '</div>' : '') +
      '<section class="svip-card">' +
      '<h2>Pick your interview</h2>' +
      trackPickerHtml() +
      '<span class="svip-label">Your level</span>' + chipsHtml('level', cfg.levels || {}, state.level) +
      '<span class="svip-label">Questions in this session</span>' +
      chipsHtml('count', { '3': '3 questions', '5': '5 questions', '8': '8 questions' }, String(state.count)) +
      (state.isGuest ? '<p class="svip-meta">Guest sessions run up to 5 questions. A free account unlocks 8-question sessions.</p>' : '') +
      '<label class="svip-label" for="svip-posting">Practise for a real job posting (optional)</label>' +
      '<textarea id="svip-posting" rows="5" placeholder="Paste the job posting here and we build questions for that exact job. Leave blank to use the question bank for your track."></textarea>' +
      '<button type="button" class="svip-btn svip-btn-primary svip-cta" id="svip-start">Start practising</button>' +
      guestLine +
      '<div class="svip-alert" id="svip-entry-error" role="alert" hidden></div>' +
      rubricHtml() +
      '</section>' + savedHtml;

    stage.querySelectorAll('.svip-chipbtn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var group = btn.getAttribute('data-group');
        var value = btn.getAttribute('data-value');
        if (group === 'count') { state.count = parseInt(value, 10); }
        else { state[group] = value; }
        stage.querySelectorAll('[data-group="' + group + '"]').forEach(function (b) {
          var on = b === btn;
          b.classList.toggle('svip-active', on);
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
      });
    });
    wireTrackSearch();
    document.getElementById('svip-start').addEventListener('click', startSession);
    stage.querySelectorAll('[data-delete-session]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        post('svip_delete', { id: btn.getAttribute('data-delete-session') }).then(function () { bootstrap(); });
      });
    });
    var delAll = document.getElementById('svip-delete-all');
    if (delAll) {
      delAll.addEventListener('click', function () {
        if (window.confirm('Delete all your saved practice sessions? This cannot be undone.')) {
          post('svip_delete_all', {}).then(function () { bootstrap(); });
        }
      });
    }
  }

  function startSession() {
    var btn = document.getElementById('svip-start');
    var err = document.getElementById('svip-entry-error');
    btn.disabled = true;
    btn.textContent = 'Building your session…';
    err.hidden = true;
    post('svip_start', {
      track: state.track,
      level: state.level,
      count: state.count,
      posting: document.getElementById('svip-posting').value || '',
      partner: cfg.partner || ''
    }).then(function (res) {
      if (!res.success) {
        btn.disabled = false;
        btn.textContent = 'Start practising';
        err.textContent = (res.data && res.data.message) || 'Something went wrong. Please try again.';
        err.hidden = false;
        return;
      }
      if (res.data.status === 'guest_limit') {
        state.guest = res.data.guest;
        renderEntry(res.data.message);
        return;
      }
      state.session = res.data.session;
      if (res.data.guest) state.guest = res.data.guest;
      state.qIndex = 0;
      state.mode = 'first';
      renderQuestion(res.data.notice || '');
    }).catch(function () {
      btn.disabled = false;
      btn.textContent = 'Start practising';
      err.textContent = 'We could not reach the studio. Check your connection and try again.';
      err.hidden = false;
    });
  }

  function attemptsFor(i) {
    var a = (state.session.attempts || {})[i] || (state.session.attempts || {})[String(i)] || {};
    return a;
  }

  function renderQuestion(notice) {
    stopTimer(); stopVoice();
    var s = state.session;
    var q = s.questions[state.qIndex];
    var total = s.questions.length;
    var isRetry = state.mode === 'retry';
    var isFollow = state.mode === 'followup';
    var questionText = isFollow ? state.followUpQuestion : q.question;
    var heading = isRetry ? 'Coached retry — same question, stronger answer'
      : isFollow ? 'Follow-up question'
      : 'Question ' + (state.qIndex + 1) + ' of ' + total;
    var speechSupported = !!(window.SpeechRecognition || window.webkitSpeechRecognition);
    stage.innerHTML =
      (notice ? '<div class="svip-notice" role="status">' + esc(notice) + '</div>' : '') +
      '<section class="svip-card">' +
      '<div class="svip-progress" aria-hidden="true"><div class="svip-progress-bar" style="width:' + Math.round((state.qIndex / total) * 100) + '%"></div></div>' +
      '<div class="svip-qmeta"><span class="svip-tag">' + esc(q.type) + '</span><span class="svip-tag">' + esc(q.topic) + '</span>' +
      '<span class="svip-timer" id="svip-timer" aria-label="Suggested time left"></span></div>' +
      '<p class="svip-meta">' + esc(heading) + ' · ' + esc(s.trackLabel) + ' · ' + esc(s.levelLabel) + '</p>' +
      '<h2 class="svip-question">' + esc(questionText) + '</h2>' +
      '<div class="svip-voice-row">' +
      (window.speechSynthesis ? '<button type="button" class="svip-btn" id="svip-read">🔊 Hear the question</button>' : '') +
      (speechSupported
        ? '<button type="button" class="svip-btn" id="svip-voice">🎤 Answer by voice</button><span class="svip-meta" id="svip-voice-note">Speak naturally. Your words appear in the box. We never record your voice.</span>'
        : '<span class="svip-meta">Voice answers need a browser with speech support, like Chrome. Typing works fully here.</span>') +
      '</div>' +
      '<label class="svip-label" for="svip-answer">Your answer</label>' +
      '<textarea id="svip-answer" rows="7" placeholder="Answer like you would in the real interview. Use your own true examples."></textarea>' +
      '<p class="svip-meta"><span id="svip-word-count">0 words</span> · The timer is a guide, like a real interview. It never cuts you off.</p>' +
      '<div class="svip-actions">' +
      '<button type="button" class="svip-btn svip-btn-primary" id="svip-grade">Grade my answer</button>' +
      (!isRetry && !isFollow ? '<button type="button" class="svip-btn" id="svip-skip">Skip this question</button>' : '') +
      '<button type="button" class="svip-btn" id="svip-finish-early">Finish and see my report</button>' +
      '</div>' +
      '<div class="svip-alert" id="svip-q-error" role="alert" hidden></div>' +
      '</section>';

    var answerBox = document.getElementById('svip-answer');
    answerBox.addEventListener('input', function () {
      var words = answerBox.value.trim() ? answerBox.value.trim().split(/\s+/).length : 0;
      document.getElementById('svip-word-count').textContent = words + (words === 1 ? ' word' : ' words');
    });
    startTimer(q.seconds || 90);

    var readBtn = document.getElementById('svip-read');
    if (readBtn) {
      readBtn.addEventListener('click', function () {
        window.speechSynthesis.cancel();
        var utter = new SpeechSynthesisUtterance(questionText);
        utter.rate = 0.98;
        window.speechSynthesis.speak(utter);
      });
    }
    var voiceBtn = document.getElementById('svip-voice');
    if (voiceBtn) {
      voiceBtn.addEventListener('click', function () { toggleVoice(voiceBtn, answerBox); });
    }
    document.getElementById('svip-grade').addEventListener('click', gradeAnswer);
    var skip = document.getElementById('svip-skip');
    if (skip) skip.addEventListener('click', nextQuestion);
    document.getElementById('svip-finish-early').addEventListener('click', finishSession);
    answerBox.focus();
  }

  function startTimer(seconds) {
    stopTimer();
    state.secondsLeft = seconds;
    var el = document.getElementById('svip-timer');
    function paint() {
      if (!el) return;
      var m = Math.floor(Math.max(0, state.secondsLeft) / 60);
      var sec = Math.max(0, state.secondsLeft) % 60;
      el.textContent = '⏱ ' + m + ':' + (sec < 10 ? '0' : '') + sec;
      el.classList.toggle('svip-time-low', state.secondsLeft <= 15);
    }
    paint();
    state.timerId = setInterval(function () {
      state.secondsLeft--;
      paint();
      if (state.secondsLeft <= 0) stopTimer();
    }, 1000);
  }

  function toggleVoice(btn, answerBox) {
    if (state.recording) {
      stopVoice();
      btn.textContent = '🎤 Answer by voice';
      return;
    }
    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    var rec = new Recognition();
    rec.lang = 'en-US';
    rec.interimResults = true;
    rec.continuous = true;
    var baseText = answerBox.value ? answerBox.value.replace(/\s+$/, '') + ' ' : '';
    rec.onresult = function (event) {
      var transcript = '';
      for (var i = 0; i < event.results.length; i++) {
        transcript += event.results[i][0].transcript;
      }
      answerBox.value = baseText + transcript;
      answerBox.dispatchEvent(new Event('input'));
    };
    rec.onend = function () {
      state.recording = false;
      btn.textContent = '🎤 Answer by voice';
      btn.classList.remove('svip-recording');
    };
    rec.onerror = function () {
      state.recording = false;
      btn.textContent = '🎤 Answer by voice';
      var note = document.getElementById('svip-voice-note');
      if (note) note.textContent = 'Voice did not start. Check microphone permission, or type your answer instead.';
    };
    state.recognition = rec;
    state.recording = true;
    btn.textContent = '⏹ Stop recording';
    btn.classList.add('svip-recording');
    try { rec.start(); } catch (e) { rec.onerror(); }
  }

  function gradeAnswer() {
    var btn = document.getElementById('svip-grade');
    var err = document.getElementById('svip-q-error');
    var answer = document.getElementById('svip-answer').value;
    stopVoice();
    btn.disabled = true;
    btn.textContent = 'Grading your answer…';
    err.hidden = true;
    post('svip_grade', {
      id: state.session.id,
      guestToken: state.session.guestToken || '',
      qIndex: state.qIndex,
      kind: state.mode,
      answer: answer,
      followUpQuestion: state.mode === 'followup' ? state.followUpQuestion : ''
    }).then(function (res) {
      if (!res.success) {
        btn.disabled = false;
        btn.textContent = 'Grade my answer';
        err.textContent = (res.data && res.data.message) || 'Grading failed. Your answer is still here. Please try again.';
        err.hidden = false;
        return;
      }
      if (!state.session.attempts) state.session.attempts = {};
      if (!state.session.attempts[state.qIndex]) state.session.attempts[state.qIndex] = {};
      state.session.attempts[state.qIndex][res.data.kind] = res.data.attempt;
      renderFeedback(res.data.attempt, res.data.kind);
    }).catch(function () {
      btn.disabled = false;
      btn.textContent = 'Grade my answer';
      err.textContent = 'We could not reach the grader. Your answer is still here. Please try again.';
      err.hidden = false;
    });
  }

  function barsHtml(scores) {
    return '<div class="svip-bars">' + Object.keys(cfg.rubric || {}).map(function (key) {
      var r = cfg.rubric[key];
      var v = scores[key] || 0;
      var pct = Math.round((v / r.max) * 100);
      return '<div class="svip-bar-row"><span>' + esc(r.label) + '</span>' +
        '<span class="svip-bar-track"><span class="svip-bar-fill' + (pct < 55 ? ' svip-weak' : '') + '" style="display:block;width:' + pct + '%"></span></span>' +
        '<span>' + v + ' / ' + r.max + '</span></div>';
    }).join('') + '</div>';
  }

  function listHtml(title, items) {
    if (!items || !items.length) return '';
    return '<h3>' + esc(title) + '</h3><ul class="svip-list">' +
      items.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul>';
  }

  function renderFeedback(attempt, kind) {
    stopTimer(); stopVoice();
    var s = state.session;
    var q = s.questions[state.qIndex];
    var a = attemptsFor(state.qIndex);
    var firstTotal = a.first ? a.first.total : null;
    var moveHtml = '';
    if (kind === 'retry' && firstTotal !== null) {
      var diff = attempt.total - firstTotal;
      moveHtml = '<p class="svip-move">Score movement: ' + firstTotal + ' to ' + attempt.total +
        ' (' + (diff >= 0 ? '+' : '') + diff + ')</p>';
    }
    var isLast = state.qIndex >= s.questions.length - 1;
    var actions = '';
    if (kind === 'first' && !a.retry) {
      actions += '<button type="button" class="svip-btn svip-btn-primary" id="svip-retry">Retry with coaching</button>';
    }
    if (kind !== 'followup' && attempt.followUp && !a.followup) {
      actions += '<button type="button" class="svip-btn" id="svip-followup">Answer the follow-up</button>';
    }
    actions += isLast
      ? '<button type="button" class="svip-btn svip-btn-primary" id="svip-next">Finish and see my report</button>'
      : '<button type="button" class="svip-btn' + (kind === 'first' ? '' : ' svip-btn-primary') + '" id="svip-next">Next question</button>';
    actions += '<button type="button" class="svip-btn" id="svip-finish-now">Finish now</button>';

    stage.innerHTML =
      '<section class="svip-card">' +
      '<p class="svip-meta">' + esc(kind === 'retry' ? 'Coached retry graded' : kind === 'followup' ? 'Follow-up graded' : 'Answer graded') +
      ' · Question ' + (state.qIndex + 1) + ' of ' + s.questions.length + '</p>' +
      '<h2 class="svip-question">' + esc(attempt.question || q.question) + '</h2>' +
      '<div class="svip-score-head"><div class="svip-score-big">' + attempt.total + '<small> / 100</small></div>' +
      '<div>' + (attempt.verdict ? '<strong>' + esc(attempt.verdict) + '</strong>' : '') + moveHtml + '</div></div>' +
      barsHtml(attempt.scores || {}) +
      (attempt.feedback ? '<p>' + esc(attempt.feedback) + '</p>' : '') +
      listHtml('What worked', attempt.strengths) +
      listHtml('Fix these next', attempt.fixes) +
      (attempt.strongOutline && attempt.strongOutline.length
        ? '<h3>Shape of a strong answer</h3><div class="svip-outline"><ol>' +
          attempt.strongOutline.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') +
          '</ol><p class="svip-meta">Fill the square brackets with your own true detail. Never borrow a story that is not yours.</p></div>'
        : '') +
      (attempt.followUp && kind !== 'followup'
        ? '<h3>An interviewer would ask next</h3><p><em>' + esc(attempt.followUp) + '</em></p>'
        : '') +
      '<div class="svip-actions">' + actions + '</div>' +
      '<div class="svip-alert" id="svip-f-error" role="alert" hidden></div>' +
      '</section>';

    var retry = document.getElementById('svip-retry');
    if (retry) retry.addEventListener('click', function () { state.mode = 'retry'; renderQuestion(''); });
    var follow = document.getElementById('svip-followup');
    if (follow) follow.addEventListener('click', function () {
      state.mode = 'followup';
      state.followUpQuestion = attempt.followUp;
      renderQuestion('');
    });
    document.getElementById('svip-next').addEventListener('click', function () {
      if (isLast) { finishSession(); } else { nextQuestion(); }
    });
    document.getElementById('svip-finish-now').addEventListener('click', finishSession);
  }

  function nextQuestion() {
    state.mode = 'first';
    state.followUpQuestion = '';
    if (state.qIndex >= state.session.questions.length - 1) {
      finishSession();
      return;
    }
    state.qIndex++;
    renderQuestion('');
  }

  function finishSession() {
    stopTimer(); stopVoice();
    post('svip_finish', {
      id: state.session.id,
      guestToken: state.session.guestToken || ''
    }).then(function (res) {
      if (!res.success) {
        var err = document.getElementById('svip-q-error') || document.getElementById('svip-f-error');
        var msg = (res.data && res.data.message) || 'Could not finish the session.';
        if (err) { err.textContent = msg; err.hidden = false; }
        else { renderEntry(msg); }
        return;
      }
      state.session = res.data.session;
      renderReport(res.data.report);
    }).catch(function () {
      renderEntry('We could not reach the studio to finish your session. Please try again.');
    });
  }

  function reportText(report) {
    var s = state.session;
    var lines = [
      'Skillzversity Interview Practice Report',
      s.title + ' · ' + s.levelLabel,
      'Average score: ' + report.avgFirst + ' first try, ' + report.avgFinal + ' after coaching',
      ''
    ];
    report.rows.forEach(function (row, i) {
      lines.push('Question ' + (i + 1) + ': ' + row.question);
      lines.push('  Score: ' + row.firstTotal + ' to ' + row.finalTotal + ' of 100');
    });
    if (report.fixes.length) {
      lines.push('', 'Fix these next:');
      report.fixes.forEach(function (f) { lines.push('- ' + f); });
    }
    lines.push('', 'Practise again free: ' + window.location.href.split('?')[0]);
    return lines.join('\n');
  }

  function gateModal(actionLabel) {
    var backdrop = document.createElement('div');
    backdrop.className = 'svip-modal-backdrop';
    backdrop.innerHTML = '<div class="svip-modal" role="dialog" aria-modal="true" aria-label="Free account needed to ' + esc(actionLabel) + '">' +
      '<button type="button" class="svip-modal-close" aria-label="Close">×</button>' +
      '<h2>Keep this report</h2>' +
      '<p>Create a free account to ' + esc(actionLabel) + ' your practice report. The session you just finished will be waiting in your account, with unlimited practice.</p>' +
      '<div class="svip-modal-actions">' +
      '<a class="svip-btn svip-btn-primary" href="' + esc(cfg.registerUrl) + '">Create free account</a>' +
      '<a class="svip-btn" href="' + esc(cfg.loginUrl) + '">Log in</a>' +
      '</div></div>';
    document.body.appendChild(backdrop);
    function close() { backdrop.remove(); }
    backdrop.querySelector('.svip-modal-close').addEventListener('click', close);
    backdrop.addEventListener('click', function (e) { if (e.target === backdrop) close(); });
  }

  function renderReport(report) {
    stopTimer(); stopVoice();
    var s = state.session;
    var rowsHtml = report.rows.map(function (row, i) {
      return '<div class="svip-gap"><b>Question ' + (i + 1) + ' — ' + row.firstTotal + ' to ' + row.finalTotal + ' of 100</b>' +
        '<p>' + esc(row.question) + '</p>' +
        (row.verdict ? '<p>' + esc(row.verdict) + '</p>' : '') + '</div>';
    }).join('');
    var gapsHtml = '';
    if (report.gaps.length) {
      gapsHtml = '<h3>Close each gap</h3>' + report.gaps.map(function (gap) {
        if (gap.course) {
          var c = gap.course;
          return '<div class="svip-gap"><b>' + esc(gap.topic) + '</b>' +
            '<p>Course: <a href="' + esc(c.courseUrl) + '">' + esc(c.courseTitle) + '</a></p>' +
            (c.lessonUrl ? '<p>Start with this lesson: <a href="' + esc(c.lessonUrl) + '">' + esc(c.lessonTitle) + '</a></p>' : '') +
            '</div>';
        }
        return '<div class="svip-gap"><b>' + esc(gap.topic) + '</b>' +
          '<p>No Skillzversity course covers this yet. Browse the <a href="' + esc(gap.catalogueUrl) + '">course catalogue</a> for the closest match.</p></div>';
      }).join('');
    }
    var nextHtml = '';
    if (report.nextPractice.length) {
      nextHtml = '<h3>Practise these next</h3><ul class="svip-list">' +
        report.nextPractice.map(function (q) { return '<li>' + esc(q.question) + '</li>'; }).join('') + '</ul>';
    }
    stage.innerHTML =
      '<section class="svip-card">' +
      '<p class="svip-meta">Session report · ' + esc(s.trackLabel) + ' · ' + esc(s.levelLabel) + '</p>' +
      '<h2>' + esc(s.title) + '</h2>' +
      '<div class="svip-score-head"><div class="svip-score-big">' + report.avgFinal + '<small> / 100 average</small></div>' +
      '<div><p class="svip-move">First try average ' + report.avgFirst + ' · after coaching ' + report.avgFinal +
      ' (' + (report.movement >= 0 ? '+' : '') + report.movement + ')</p>' +
      '<p class="svip-meta">Answered ' + report.answered + ' of ' + report.totalQuestions + ' questions.</p></div></div>' +
      rowsHtml +
      listHtml('Your strengths', report.strengths) +
      listHtml('Fix these next', report.fixes) +
      gapsHtml + nextHtml +
      '<div class="svip-actions">' +
      '<button type="button" class="svip-btn svip-btn-primary" id="svip-again">Practise again</button>' +
      '<button type="button" class="svip-btn" id="svip-download">Download report</button>' +
      '<button type="button" class="svip-btn" id="svip-copy">Copy report</button>' +
      '</div>' +
      '<div class="svip-notice" id="svip-copy-note" role="status" hidden></div>' +
      '<p class="svip-meta">You practised here so you can walk in ready. In the real interview, answer in your own words, with your own true examples.</p>' +
      '</section>';

    document.getElementById('svip-again').addEventListener('click', function () { bootstrap(); });
    document.getElementById('svip-download').addEventListener('click', function () {
      if (state.isGuest) { gateModal('download'); return; }
      var form = document.createElement('form');
      form.method = 'POST';
      form.action = cfg.downloadUrl;
      form.innerHTML = '<input type="hidden" name="action" value="svip_download">' +
        '<input type="hidden" name="_wpnonce" value="' + esc(state.nonce) + '">' +
        '<input type="hidden" name="id" value="' + esc(s.id) + '">';
      document.body.appendChild(form);
      form.submit();
      form.remove();
    });
    document.getElementById('svip-copy').addEventListener('click', function () {
      if (state.isGuest) { gateModal('copy'); return; }
      var note = document.getElementById('svip-copy-note');
      var text = reportText(report);
      function done() { note.textContent = 'Report copied. Paste it anywhere you like.'; note.hidden = false; }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(function () {
          note.textContent = 'Copy did not work in this browser. Use Download report instead.';
          note.hidden = false;
        });
      } else {
        note.textContent = 'Copy is not available in this browser. Use Download report instead.';
        note.hidden = false;
      }
    });
  }

  function bootstrap() {
    post('svip_bootstrap', {}).then(function (res) {
      if (res.success) {
        state.nonce = res.data.nonce || state.nonce;
        state.isGuest = !!res.data.isGuest;
        state.guest = res.data.guest || null;
        state.saved = res.data.saved || [];
      }
      renderEntry('');
    }).catch(function () { renderEntry(''); });
  }

  bootstrap();
})();
