// Skillzversity No-Resume Builder (Door 2), Chris approved 2026-12-24.
// Guided interview, photo OCR review, paste review, voice answers,
// partner aggregate tagging, large-text and print. Answers stay in the
// browser until Build is pressed; then the composed resume text goes
// through the same honest outcome engine as Door 1.
(function () {
  'use strict';
  var app = document.getElementById('svrb-app');
  var wrap = document.getElementById('svrb-noresume');
  var door1 = document.getElementById('svrb-door1');
  var doorHave = document.getElementById('svrb-door-have');
  var doorNone = document.getElementById('svrb-door-none');
  if (!app || !wrap || !door1 || typeof SVRB === 'undefined') return;

  var partner = SVRB.partner || '';
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // ------------------------------------------------------------ data
  var ROLES = [
    'Retail Sales Associate', 'Cashier', 'Warehouse Associate', 'Customer Service Representative',
    'Administrative Assistant', 'Data Analyst', 'Digital Marketer', 'Personal Support Worker',
    'Cleaner', 'Cook or Kitchen Helper', 'Driver', 'Security Guard', 'Teacher Assistant',
    'IT Support', 'Bookkeeper', 'General Labourer'
  ];
  var ROLE_KEYWORDS = {
    'Retail Sales Associate': ['customer service', 'cash handling', 'point of sale', 'merchandising', 'inventory', 'sales targets', 'product knowledge', 'communication'],
    'Cashier': ['cash handling', 'point of sale', 'customer service', 'accuracy', 'debit and credit payments', 'balancing cash drawer', 'communication'],
    'Warehouse Associate': ['order picking', 'packing', 'shipping and receiving', 'inventory counts', 'forklift', 'warehouse safety', 'lifting', 'scanning'],
    'Customer Service Representative': ['customer service', 'phone support', 'email support', 'problem solving', 'data entry', 'CRM', 'communication', 'patience'],
    'Administrative Assistant': ['data entry', 'Microsoft Office', 'scheduling', 'filing', 'email management', 'customer service', 'organization', 'attention to detail'],
    'Data Analyst': ['Microsoft Excel', 'PivotTables', 'data cleaning', 'SQL', 'Power BI', 'reporting', 'communication', 'attention to detail'],
    'Digital Marketer': ['social media', 'Google Ads', 'Meta Ads', 'Google Analytics', 'content creation', 'email marketing', 'SEO', 'copywriting'],
    'Personal Support Worker': ['personal care', 'mobility support', 'meal preparation', 'medication reminders', 'compassion', 'documentation', 'safety'],
    'Cleaner': ['cleaning', 'sanitizing', 'waste disposal', 'attention to detail', 'time management', 'safety procedures'],
    'Cook or Kitchen Helper': ['food preparation', 'food safety', 'kitchen cleaning', 'knife skills', 'teamwork', 'time management'],
    'Driver': ['safe driving', 'route planning', 'vehicle inspection', 'delivery', 'customer service', 'time management', 'valid licence'],
    'Security Guard': ['patrolling', 'incident reporting', 'access control', 'observation', 'communication', 'conflict resolution', 'CCTV monitoring'],
    'Teacher Assistant': ['classroom support', 'child supervision', 'lesson preparation', 'patience', 'communication', 'record keeping'],
    'IT Support': ['troubleshooting', 'Windows', 'Microsoft Office', 'ticketing', 'network basics', 'customer service', 'documentation'],
    'Bookkeeper': ['QuickBooks', 'invoicing', 'accounts payable', 'accounts receivable', 'payroll', 'Microsoft Excel', 'attention to detail'],
    'General Labourer': ['lifting', 'teamwork', 'safety procedures', 'reliability', 'tools', 'cleaning', 'following instructions']
  };
  var GENERIC_SKILLS = ['customer service', 'communication', 'teamwork', 'time management', 'Microsoft Word', 'Microsoft Excel', 'data entry', 'cash handling', 'cleaning', 'driving', 'social media', 'problem solving'];
  var DUTY_CHIPS = {
    retail: ['Served customers', 'Handled cash', 'Used a cash register or POS', 'Stocked shelves', 'Counted inventory', 'Answered customer questions', 'Trained new staff', 'Cleaned and closed the shop'],
    warehouse: ['Picked and packed orders', 'Loaded and unloaded goods', 'Counted inventory', 'Used a scanner', 'Checked deliveries', 'Kept the area clean and safe'],
    office: ['Entered data', 'Answered phones and email', 'Filed documents', 'Booked appointments', 'Prepared reports', 'Helped customers or clients'],
    data: ['Entered and cleaned data', 'Built Excel reports', 'Used PivotTables', 'Made charts or dashboards', 'Checked data for errors', 'Presented findings'],
    care: ['Helped with bathing and dressing', 'Prepared meals', 'Helped people move safely', 'Reminded about medication', 'Kept notes on care', 'Kept people company'],
    food: ['Prepared food', 'Cooked meals', 'Washed dishes', 'Cleaned the kitchen', 'Served customers', 'Checked food stock'],
    driving: ['Drove safely', 'Delivered goods', 'Planned routes', 'Checked the vehicle', 'Loaded and unloaded', 'Spoke with customers'],
    cleaning: ['Cleaned rooms and floors', 'Sanitized bathrooms', 'Removed waste', 'Restocked supplies', 'Followed safety rules'],
    teaching: ['Helped children learn', 'Supervised children', 'Prepared lesson materials', 'Kept records', 'Spoke with parents'],
    security: ['Patrolled the area', 'Checked who entered', 'Wrote incident reports', 'Watched cameras', 'Helped visitors'],
    generic: ['Helped customers', 'Worked in a team', 'Kept records', 'Handled money', 'Cleaned and organized', 'Trained others', 'Solved problems', 'Used a computer']
  };
  function dutyGroup(title, target) {
    var t = (title + ' ' + target).toLowerCase();
    if (/cashier|sales|retail|shop|store/.test(t)) return DUTY_CHIPS.retail;
    if (/warehouse|picker|packer|forklift|logistics/.test(t)) return DUTY_CHIPS.warehouse;
    if (/data|analyst|excel|report/.test(t)) return DUTY_CHIPS.data;
    if (/care|support worker|nurse|psw|health/.test(t)) return DUTY_CHIPS.care;
    if (/cook|kitchen|chef|food/.test(t)) return DUTY_CHIPS.food;
    if (/driver|delivery/.test(t)) return DUTY_CHIPS.driving;
    if (/clean|janitor|housekeep/.test(t)) return DUTY_CHIPS.cleaning;
    if (/teach|school|child|tutor/.test(t)) return DUTY_CHIPS.teaching;
    if (/security|guard/.test(t)) return DUTY_CHIPS.security;
    if (/admin|office|assistant|clerk|reception|bookkeep|it support|customer/.test(t)) return DUTY_CHIPS.office;
    return DUTY_CHIPS.generic;
  }
  // Plain-English title suggestions. Only used when the user accepts.
  var TITLE_SUGGESTIONS = {
    'sales girl': 'Sales Associate', 'sales boy': 'Sales Associate',
    'store keeper': 'Inventory Clerk', 'storekeeper': 'Inventory Clerk',
    'office boy': 'Office Assistant', 'office girl': 'Office Assistant',
    'house help': 'Domestic Helper', 'housemaid': 'Domestic Helper',
    'motor boy': 'Driver Assistant', 'conductor': 'Transit Fare Collector',
    'gateman': 'Security Guard', 'security man': 'Security Guard',
    'computer operator': 'Data Entry Clerk', 'typist': 'Data Entry Clerk',
    'marketer': 'Sales Representative', 'trader': 'Retail Trader'
  };

  var blank = function () {
    return {
      mode: '', step: 0,
      targetRole: '', customRole: '', posting: '', targetChoice: '',
      name: '', city: '', email: '', phone: '',
      experience: [], skills: [], customSkills: '', languages: [], tools: '',
      education: [], certs: '', noCert: false, credNote: false,
      reviewText: '', reviewSource: ''
    };
  };
  var S = blank();
  try {
    var saved = sessionStorage.getItem('svrb_noresume_state');
    if (saved) { var parsed = JSON.parse(saved); if (parsed && typeof parsed === 'object') S = Object.assign(blank(), parsed); }
  } catch (e) {}
  function save() { try { sessionStorage.setItem('svrb_noresume_state', JSON.stringify(S)); } catch (e) {} }

  // ------------------------------------------------------------ partner
  function partnerEvent(event) {
    // Only "started" is client-reported, with the signed token issued
    // on this partner-tagged page load. Finished and downloaded are
    // recorded by the server from real completions, never asserted here.
    if (!partner || event !== 'started') return;
    var fd = new FormData();
    fd.append('action', 'svrb_partner_event');
    fd.append('nonce', SVRB.nonce);
    fd.append('partner', partner);
    fd.append('partnerToken', SVRB.partnerToken || '');
    fd.append('event', event);
    fetch(SVRB.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).catch(function () {});
  }
  // The chosen target role rides with the translate request so the
  // server can aggregate it; the server allowlists role labels.
  document.addEventListener('svrb:translated', function () {});
  setInterval(function () { window.SVRB_PARTNER_ROLE = S.targetRole || ''; }, 1000);

  // ------------------------------------------------------------ voice
  var SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  function voiceButton(targetId) {
    if (!SpeechRec) return '';
    return '<button type="button" class="svrb-btn svrb-btn-small svrb-voice" data-voice="' + targetId + '" aria-label="Speak your answer">🎤 Speak</button>';
  }
  function bindVoice() {
    wrap.querySelectorAll('[data-voice]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = $(btn.getAttribute('data-voice'));
        if (!target) return;
        var rec = new SpeechRec();
        rec.lang = 'en-CA';
        rec.interimResults = false;
        btn.disabled = true;
        btn.textContent = 'Listening… speak now';
        rec.onresult = function (ev) {
          var text = '';
          for (var i = 0; i < ev.results.length; i++) text += ev.results[i][0].transcript;
          target.value = (target.value ? target.value.replace(/\s+$/, '') + ' ' : '') + text.trim();
          target.dispatchEvent(new Event('input', { bubbles: true }));
        };
        function voiceFail(message) {
          btn.textContent = '🎤 Speak';
          btn.disabled = false;
          var note = btn.parentNode.querySelector('.svrb-voice-note');
          if (!note) {
            note = document.createElement('p');
            note.className = 'svrb-meta svrb-voice-note';
            note.setAttribute('role', 'status');
            btn.parentNode.appendChild(note);
          }
          note.textContent = message;
        }
        rec.onerror = function (ev) {
          var kind = ev && ev.error;
          if (kind === 'not-allowed' || kind === 'service-not-allowed') {
            voiceFail('Voice did not start: microphone permission was blocked. Allow the microphone in your browser settings, or type your answer instead.');
          } else if (kind === 'no-speech') {
            voiceFail('We did not hear anything. Tap Speak and try again, or type your answer.');
          } else if (kind === 'audio-capture') {
            voiceFail('No microphone was found on this device. Please type your answer instead.');
          } else if (kind === 'network') {
            voiceFail('Voice needs an internet connection in this browser. Please type your answer, or try again when connected.');
          } else {
            voiceFail('Voice did not start. Please type your answer instead.');
          }
        };
        rec.onend = function () { btn.textContent = '🎤 Speak'; btn.disabled = false; };
        try { rec.start(); } catch (err) { voiceFail('Voice did not start. Please type your answer instead.'); }
      });
    });
  }

  // ------------------------------------------------------------ helpers
  function chipsHtml(list, selected, attr) {
    return '<div class="svrb-nr-chips">' + list.map(function (item) {
      var on = selected.indexOf(item) !== -1;
      return '<button type="button" class="svrb-nr-chip' + (on ? ' svrb-nr-on' : '') + '" data-' + attr + '="' + esc(item) + '" aria-pressed="' + on + '">' + esc(item) + '</button>';
    }).join('') + '</div>';
  }
  function bindChips(attr, selected, rerender) {
    wrap.querySelectorAll('[data-' + attr + ']').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var v = btn.getAttribute('data-' + attr);
        var i = selected.indexOf(v);
        if (i === -1) selected.push(v); else selected.splice(i, 1);
        save();
        if (rerender) render(); else {
          btn.classList.toggle('svrb-nr-on');
          btn.setAttribute('aria-pressed', btn.classList.contains('svrb-nr-on'));
        }
      });
    });
  }
  function field(label, id, value, opts) {
    opts = opts || {};
    var input = opts.textarea
      ? '<textarea id="' + id + '" rows="' + (opts.rows || 3) + '" placeholder="' + esc(opts.placeholder || '') + '">' + esc(value || '') + '</textarea>'
      : '<input type="' + (opts.type || 'text') + '" id="' + id + '" value="' + esc(value || '') + '" placeholder="' + esc(opts.placeholder || '') + '" autocomplete="' + (opts.autocomplete || 'off') + '">';
    return '<div class="svrb-nr-field"><label class="svrb-label" for="' + id + '">' + label + '</label>'
      + '<div class="svrb-nr-inputrow">' + input + (opts.voice ? voiceButton(id) : '') + '</div>'
      + (opts.hint ? '<p class="svrb-meta">' + opts.hint + '</p>' : '') + '</div>';
  }
  function val(id) { var el = $(id); return el ? el.value.trim() : ''; }
  function progress(step, total, label) {
    var pct = Math.round(step * 100 / total);
    return '<div class="svrb-nr-progress"><div class="svrb-nr-progress-top"><span>Step ' + step + ' of ' + total + ' · ' + esc(label) + '</span>'
      + '<button type="button" class="svrb-link" id="svrb-nr-restart">Start over</button></div>'
      + '<div class="svrb-nr-bar" role="progressbar" aria-valuenow="' + pct + '" aria-valuemin="0" aria-valuemax="100"><span style="width:' + pct + '%"></span></div></div>';
  }
  function nav(backLabel, nextLabel, nextId) {
    return '<div class="svrb-nr-nav">'
      + (backLabel ? '<button type="button" class="svrb-btn" id="svrb-nr-back">' + backLabel + '</button>' : '<span></span>')
      + '<button type="button" class="svrb-btn svrb-btn-primary" id="' + (nextId || 'svrb-nr-next') + '">' + nextLabel + '</button></div>'
      + '<div class="svrb-alert" id="svrb-nr-error" role="alert" hidden></div>';
  }
  function nrError(msg) { var el = $('svrb-nr-error'); if (el) { el.textContent = msg; el.hidden = !msg; } }
  function bindRestart() {
    var r = $('svrb-nr-restart');
    if (r) r.addEventListener('click', function () { S = blank(); save(); render(); });
  }
  function targetLabel() { return S.customRole || S.targetRole || ''; }

  // ------------------------------------------------------------ screens
  function render() {
    save();
    try {
      var cur = history.state || {};
      if (cur.svrbStep !== S.step || cur.svrbMode !== S.mode) {
        history.pushState({ svrbDoor: 'none', svrbStep: S.step, svrbMode: S.mode }, '', window.location.pathname + window.location.search);
      }
    } catch (e) {}
    if (!S.mode) return renderStart();
    if (S.mode === 'photo' || S.mode === 'paste') return renderReviewText();
    var steps = ['target', 'basics', 'experience', 'skills', 'languages', 'education', 'review'];
    var step = steps[Math.min(S.step, steps.length - 1)];
    if (step === 'target') renderTarget();
    else if (step === 'basics') renderBasics();
    else if (step === 'experience') renderExperience();
    else if (step === 'skills') renderSkills();
    else if (step === 'languages') renderLanguages();
    else if (step === 'education') renderEducation();
    else renderReview();
    wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function renderStart() {
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">'
      + '<h2>No resume? Build one free in about 10 minutes.</h2>'
      + '<p class="svrb-meta">Choose the way that is easiest for you. Your answers stay in your browser until you press Build. We never invent experience, skills or numbers.</p>'
      + '<div class="svrb-nr-options">'
      + '<button type="button" class="svrb-nr-option" id="svrb-nr-mode-questions"><strong>Answer simple questions</strong><span>Best if you have never had a resume. One question at a time, tap or type.</span></button>'
      + '<button type="button" class="svrb-nr-option" id="svrb-nr-mode-photo"><strong>Photo of a paper resume</strong><span>Take or upload a clear photo. We read the text, you check and fix it.</span></button>'
      + '<button type="button" class="svrb-nr-option" id="svrb-nr-mode-paste"><strong>Paste resume text</strong><span>For resume text saved in email or notes, with no file.</span></button>'
      + '</div>'
      + (SpeechRec ? '<p class="svrb-meta">🎤 You can speak your answers where you see a Speak button. We never record or store your voice.</p>'
                    : '<p class="svrb-meta">Voice answers are not supported in this browser, so please type or tap your answers.</p>')
      + '</div>';
    $('svrb-nr-mode-questions').addEventListener('click', function () { S.mode = 'questions'; S.step = 0; markStarted(); render(); });
    $('svrb-nr-mode-photo').addEventListener('click', function () { S.mode = 'photo'; S.reviewSource = 'photo'; markStarted(); render(); });
    $('svrb-nr-mode-paste').addEventListener('click', function () { S.mode = 'paste'; S.reviewSource = 'paste'; markStarted(); render(); });
  }
  function markStarted() {
    try {
      if (!sessionStorage.getItem('svrb_partner_started')) {
        sessionStorage.setItem('svrb_partner_started', '1');
        partnerEvent('started', {});
      }
    } catch (e) { partnerEvent('started', {}); }
  }

  function renderTarget() {
    var h = '<div class="svrb-card svrb-nr-card">' + progress(1, 7, 'The job you want')
      + '<h2>What job do you want?</h2>'
      + '<p class="svrb-meta">Tap a job, type your own, or paste a job posting. Not sure yet is fine too.</p>'
      + chipsHtml(ROLES, S.targetRole ? [S.targetRole] : [], 'role')
      + field('Or type the job title', 'svrb-nr-custom-role', S.customRole, { placeholder: 'Example: Bakery Assistant', voice: true })
      + '<details class="svrb-nr-details"' + (S.posting ? ' open' : '') + '><summary>I have a job posting to paste</summary>'
      + field('Paste the job posting', 'svrb-nr-posting', S.posting, { textarea: true, rows: 6, placeholder: 'Paste the full posting here for the most honest score.' })
      + '</details>'
      + '<p><button type="button" class="svrb-link" id="svrb-nr-not-sure">I am not sure yet — build a general resume</button></p>'
      + nav('', 'Continue') + '</div>';
    wrap.innerHTML = h;
    bindRestart(); bindVoice();
    wrap.querySelectorAll('[data-role]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        S.targetRole = btn.getAttribute('data-role');
        S.customRole = ''; S.targetChoice = 'role'; save(); render();
      });
    });
    $('svrb-nr-not-sure').addEventListener('click', function () {
      S.targetRole = ''; S.customRole = ''; S.posting = ''; S.targetChoice = 'unsure'; S.step = 1; render();
    });
    $('svrb-nr-next').addEventListener('click', function () {
      S.customRole = val('svrb-nr-custom-role');
      S.posting = val('svrb-nr-posting');
      if (S.customRole) { S.targetRole = ''; S.targetChoice = 'role'; }
      else if (S.targetRole) S.targetChoice = 'role';
      else if (S.posting) S.targetChoice = 'posting';
      else S.targetChoice = 'unsure';
      if (S.posting && S.posting.length < 80) { nrError('That job posting is too short to score against. Paste the full posting, or clear it and continue.'); return; }
      S.step = 1; render();
    });
  }

  function renderBasics() {
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(2, 7, 'About you')
      + '<h2>About you</h2>'
      + '<p class="svrb-meta">Only what an employer needs to contact you. We never ask for your SIN, date of birth or home address.</p>'
      + field('Your full name', 'svrb-nr-name', S.name, { autocomplete: 'name', voice: true })
      + field('City you live in', 'svrb-nr-city', S.city, { placeholder: 'Example: Toronto, Canada', voice: true })
      + field('Email', 'svrb-nr-email', S.email, { type: 'email', autocomplete: 'email' })
      + field('Phone (optional)', 'svrb-nr-phone', S.phone, { placeholder: 'Optional', autocomplete: 'tel' })
      + nav('Back', 'Continue') + '</div>';
    bindRestart(); bindVoice();
    $('svrb-nr-back').addEventListener('click', function () { collectBasics(); S.step = 0; render(); });
    $('svrb-nr-next').addEventListener('click', function () {
      collectBasics();
      if (!S.name) { nrError('Please add your full name.'); return; }
      if (!S.city) { nrError('Please add the city you live in.'); return; }
      if (!S.email || S.email.indexOf('@') === -1) { nrError('Please add a valid email so employers can reach you.'); return; }
      S.step = 2; render();
    });
  }
  function collectBasics() {
    S.name = val('svrb-nr-name'); S.city = val('svrb-nr-city');
    S.email = val('svrb-nr-email'); S.phone = val('svrb-nr-phone'); save();
  }

  var EXP_TYPES = ['Paid job', 'Family business', 'Volunteering', 'School project', 'Caregiving', 'Self-employed', 'Internship'];
  function renderExperience() {
    var list = S.experience.map(function (e, i) {
      return '<div class="svrb-nr-entry"><div><strong>' + esc(e.title || 'Untitled') + '</strong>'
        + (e.place ? ' — ' + esc(e.place) : '') + '<br><span class="svrb-meta">' + esc(e.type) + (e.datesLabel ? ' · ' + esc(e.datesLabel) : '') + '</span></div>'
        + '<div class="svrb-nr-entry-actions"><button type="button" class="svrb-btn svrb-btn-small" data-edit-exp="' + i + '">Edit</button>'
        + '<button type="button" class="svrb-btn svrb-btn-small svrb-btn-danger-ghost" data-del-exp="' + i + '">Remove</button></div></div>';
    }).join('');
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(3, 7, 'Your experience')
      + '<h2>Where have you worked or helped?</h2>'
      + '<p class="svrb-meta">Paid work counts, and so does family business, volunteering, school projects, caregiving and self-employment. Add one place at a time.</p>'
      + (list || '<p class="svrb-meta">Nothing added yet.</p>')
      + '<p><button type="button" class="svrb-btn svrb-btn-primary" id="svrb-nr-add-exp">' + (S.experience.length ? 'Add another place' : 'Add your first place') + '</button></p>'
      + nav('Back', 'Continue') + '</div>';
    bindRestart();
    $('svrb-nr-add-exp').addEventListener('click', function () { renderExpForm(null); });
    wrap.querySelectorAll('[data-edit-exp]').forEach(function (b) {
      b.addEventListener('click', function () { renderExpForm(parseInt(b.getAttribute('data-edit-exp'), 10)); });
    });
    wrap.querySelectorAll('[data-del-exp]').forEach(function (b) {
      b.addEventListener('click', function () {
        S.experience.splice(parseInt(b.getAttribute('data-del-exp'), 10), 1); save(); render();
      });
    });
    $('svrb-nr-back').addEventListener('click', function () { S.step = 1; render(); });
    $('svrb-nr-next').addEventListener('click', function () {
      if (!S.experience.length) { nrError('Please add at least one place where you worked or helped. Volunteering and school projects count.'); return; }
      S.step = 3; render();
    });
  }

  function renderExpForm(index) {
    var e = index == null
      ? { type: 'Paid job', title: '', acceptedTitle: '', place: '', city: '', start: '', end: '', still: false, yearOnly: false, duties: [], dutiesText: '', numbers: '' }
      : JSON.parse(JSON.stringify(S.experience[index]));
    var suggestion = TITLE_SUGGESTIONS[(e.title || '').trim().toLowerCase()] || '';
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(3, 7, 'Your experience')
      + '<h2>' + (index == null ? 'Add a place' : 'Edit this place') + '</h2>'
      + '<label class="svrb-label">What kind of work was it?</label>'
      + chipsHtml(EXP_TYPES, [e.type], 'exptype')
      + field('Your job title, in your own words', 'svrb-nr-exp-title', e.title, { placeholder: 'Example: Sales Girl, Cashier, Helper', voice: true })
      + '<div id="svrb-nr-title-suggestion"></div>'
      + field('Place or employer name', 'svrb-nr-exp-place', e.place, { placeholder: 'Example: BrightMart Retail, family shop, church', voice: true })
      + field('City and country', 'svrb-nr-exp-city', e.city, { placeholder: 'Example: Lagos, Nigeria' })
      + '<div class="svrb-nr-grid2">'
      + field('Start (month and year, or year)', 'svrb-nr-exp-start', e.start, { placeholder: 'Example: 2022 or Jan 2022' })
      + field('End (month and year, or year)', 'svrb-nr-exp-end', e.end, { placeholder: 'Example: 2024 or Jun 2024' })
      + '</div>'
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-exp-still"' + (e.still ? ' checked' : '') + '> I still work here</label>'
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-exp-yearonly"' + (e.yearOnly ? ' checked' : '') + '> I am not sure of exact dates — years only</label>'
      + '<label class="svrb-label">What did you actually do? Tap what is true.</label>'
      + chipsHtml(dutyGroup(e.title, targetLabel()), e.duties, 'duty')
      + field('Anything else you did? (optional)', 'svrb-nr-exp-duties', e.dutiesText, { textarea: true, rows: 3, placeholder: 'One duty per line, in your own words.', voice: true })
      + field('Numbers, if you know them (optional)', 'svrb-nr-exp-numbers', e.numbers, { placeholder: 'Example: Served about 60 customers a day', hint: 'Only add numbers you are sure about. Skipping is fine — we never invent numbers.', voice: true })
      + nav('Cancel', 'Save this place', 'svrb-nr-exp-save') + '</div>';
    bindRestart(); bindVoice();
    var selectedType = [e.type];
    wrap.querySelectorAll('[data-exptype]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        selectedType[0] = btn.getAttribute('data-exptype');
        wrap.querySelectorAll('[data-exptype]').forEach(function (b) {
          var on = b === btn; b.classList.toggle('svrb-nr-on', on); b.setAttribute('aria-pressed', on);
        });
      });
    });
    bindChips('duty', e.duties, false);
    function showSuggestion() {
      var title = val('svrb-nr-exp-title');
      var sug = TITLE_SUGGESTIONS[title.trim().toLowerCase()] || '';
      var box = $('svrb-nr-title-suggestion');
      if (!sug || e.acceptedTitle === sug) { box.innerHTML = e.acceptedTitle ? '<p class="svrb-meta">Employers here usually call this: <strong>' + esc(e.acceptedTitle) + '</strong>. We will show both titles.</p>' : ''; return; }
      box.innerHTML = '<div class="svrb-nr-suggestion"><p>Employers here usually call this job <strong>' + esc(sug) + '</strong>. '
        + 'Your own title stays on the resume either way.</p>'
        + '<button type="button" class="svrb-btn svrb-btn-small" id="svrb-nr-accept-title">Also show ' + esc(sug) + '</button> '
        + '<button type="button" class="svrb-btn svrb-btn-small" id="svrb-nr-reject-title">Keep only my title</button></div>';
      $('svrb-nr-accept-title').addEventListener('click', function () { e.acceptedTitle = sug; showSuggestion(); });
      $('svrb-nr-reject-title').addEventListener('click', function () { e.acceptedTitle = ''; box.innerHTML = ''; });
    }
    $('svrb-nr-exp-title').addEventListener('blur', showSuggestion);
    showSuggestion();
    $('svrb-nr-back').addEventListener('click', render);
    $('svrb-nr-exp-save').addEventListener('click', function () {
      e.type = selectedType[0];
      e.title = val('svrb-nr-exp-title');
      e.place = val('svrb-nr-exp-place');
      e.city = val('svrb-nr-exp-city');
      e.start = val('svrb-nr-exp-start');
      e.end = val('svrb-nr-exp-end');
      e.still = $('svrb-nr-exp-still').checked;
      e.yearOnly = $('svrb-nr-exp-yearonly').checked;
      e.dutiesText = val('svrb-nr-exp-duties');
      e.numbers = val('svrb-nr-exp-numbers');
      if (!e.title) { nrError('Please add your job title, in your own words.'); return; }
      if (!e.place) { nrError('Please add the place or employer name. For family work, the family business name is fine.'); return; }
      if (!e.duties.length && !e.dutiesText) { nrError('Please tap at least one duty, or write what you did.'); return; }
      var year = function (v) { var m = String(v).match(/(19|20)\d{2}/); return m ? m[0] : v; };
      var start = e.yearOnly ? year(e.start) : e.start;
      var end = e.still ? 'Present' : (e.yearOnly ? year(e.end) : e.end);
      e.datesLabel = [start, end].filter(Boolean).join(' - ');
      if (index == null) S.experience.push(e); else S.experience[index] = e;
      save(); render();
    });
    wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function renderSkills() {
    var roleSkills = ROLE_KEYWORDS[S.targetRole] || [];
    var list = roleSkills.concat(GENERIC_SKILLS.filter(function (s) { return roleSkills.indexOf(s) === -1; }));
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(4, 7, 'Your skills')
      + '<h2>What can you do?</h2>'
      + '<p class="svrb-meta">Tap only skills you truly have. Employers may test them, and our honesty check removes skills your answers do not support.</p>'
      + chipsHtml(list, S.skills, 'skill')
      + field('Other skills (optional, comma separated)', 'svrb-nr-custom-skills', S.customSkills, { placeholder: 'Example: sewing, hair braiding, forklift licence', voice: true })
      + nav('Back', 'Continue') + '</div>';
    bindRestart(); bindVoice(); bindChips('skill', S.skills, false);
    $('svrb-nr-back').addEventListener('click', function () { S.customSkills = val('svrb-nr-custom-skills'); S.step = 2; render(); });
    $('svrb-nr-next').addEventListener('click', function () {
      S.customSkills = val('svrb-nr-custom-skills');
      if (!S.skills.length && !S.customSkills) { nrError('Please tap at least one skill you truly have.'); return; }
      S.step = 4; render();
    });
  }

  var LANG_LEVELS = ['Basic', 'Conversational', 'Fluent'];
  function renderLanguages() {
    var rows = S.languages.map(function (l, i) {
      return '<div class="svrb-nr-entry"><div><strong>' + esc(l.name) + '</strong> <span class="svrb-meta">' + esc(l.level) + '</span></div>'
        + '<button type="button" class="svrb-btn svrb-btn-small svrb-btn-danger-ghost" data-del-lang="' + i + '">Remove</button></div>';
    }).join('');
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(5, 7, 'Languages and tools')
      + '<h2>Languages and tools</h2>'
      + (rows || '<p class="svrb-meta">No languages added yet. English counts — add it if you speak it.</p>')
      + '<div class="svrb-nr-grid2">'
      + field('Language', 'svrb-nr-lang-name', '', { placeholder: 'Example: English, Yoruba, French', voice: true })
      + '<div class="svrb-nr-field"><label class="svrb-label" for="svrb-nr-lang-level">How well?</label>'
      + '<select id="svrb-nr-lang-level" class="svrb-nr-select">' + LANG_LEVELS.map(function (l) { return '<option>' + l + '</option>'; }).join('') + '</select></div>'
      + '</div>'
      + '<p><button type="button" class="svrb-btn" id="svrb-nr-add-lang">Add language</button></p>'
      + field('Tools or software you can use (optional)', 'svrb-nr-tools', S.tools, { placeholder: 'Example: Microsoft Excel, WhatsApp Business, POS machine', voice: true })
      + nav('Back', 'Continue') + '</div>';
    bindRestart(); bindVoice();
    $('svrb-nr-add-lang').addEventListener('click', function () {
      var name = val('svrb-nr-lang-name');
      if (!name) { nrError('Please type a language first.'); return; }
      S.tools = val('svrb-nr-tools');
      S.languages.push({ name: name, level: $('svrb-nr-lang-level').value });
      save(); render();
    });
    wrap.querySelectorAll('[data-del-lang]').forEach(function (b) {
      b.addEventListener('click', function () { S.tools = val('svrb-nr-tools'); S.languages.splice(parseInt(b.getAttribute('data-del-lang'), 10), 1); save(); render(); });
    });
    $('svrb-nr-back').addEventListener('click', function () { S.tools = val('svrb-nr-tools'); S.step = 3; render(); });
    $('svrb-nr-next').addEventListener('click', function () { S.tools = val('svrb-nr-tools'); S.step = 5; render(); });
  }

  function renderEducation() {
    var rows = S.education.map(function (e, i) {
      return '<div class="svrb-nr-entry"><div><strong>' + esc(e.credential || 'Education') + '</strong>'
        + (e.school ? ' — ' + esc(e.school) : '') + '<br><span class="svrb-meta">' + esc([e.year, e.country].filter(Boolean).join(' · ')) + '</span></div>'
        + '<button type="button" class="svrb-btn svrb-btn-small svrb-btn-danger-ghost" data-del-edu="' + i + '">Remove</button></div>';
    }).join('');
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(6, 7, 'Education')
      + '<h2>Education and certificates</h2>'
      + '<p class="svrb-meta">Write certificates exactly as they are, from any country. No certificate is a fine answer.</p>'
      + (rows || '<p class="svrb-meta">Nothing added yet.</p>')
      + '<div class="svrb-nr-grid2">'
      + field('School name', 'svrb-nr-edu-school', '', { placeholder: 'Example: University of Lagos', voice: true })
      + field('Certificate or program', 'svrb-nr-edu-cred', '', { placeholder: 'Example: B.Sc. Statistics, WAEC, diploma', voice: true })
      + field('Year finished (optional)', 'svrb-nr-edu-year', '', { placeholder: 'Example: 2021' })
      + field('Country', 'svrb-nr-edu-country', '', { placeholder: 'Example: Nigeria' })
      + '</div>'
      + '<p><button type="button" class="svrb-btn" id="svrb-nr-add-edu">Add education</button></p>'
      + field('Other certificates (optional, one per line)', 'svrb-nr-certs', S.certs, { textarea: true, rows: 2, placeholder: 'Example: First Aid certificate, 2023' })
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-nocert"' + (S.noCert ? ' checked' : '') + '> I have no certificate</label>'
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-crednote"' + (S.credNote ? ' checked' : '') + '> My credential assessment is not done yet (show this note)</label>'
      + nav('Back', 'Review my answers') + '</div>';
    bindRestart(); bindVoice();
    function collectEdu() {
      S.certs = val('svrb-nr-certs');
      S.noCert = $('svrb-nr-nocert').checked;
      S.credNote = $('svrb-nr-crednote').checked;
    }
    $('svrb-nr-add-edu').addEventListener('click', function () {
      var school = val('svrb-nr-edu-school'), cred = val('svrb-nr-edu-cred');
      if (!school && !cred) { nrError('Please add a school or a certificate first.'); return; }
      collectEdu();
      S.education.push({ school: school, credential: cred, year: val('svrb-nr-edu-year'), country: val('svrb-nr-edu-country') });
      save(); render();
    });
    wrap.querySelectorAll('[data-del-edu]').forEach(function (b) {
      b.addEventListener('click', function () { collectEdu(); S.education.splice(parseInt(b.getAttribute('data-del-edu'), 10), 1); save(); render(); });
    });
    $('svrb-nr-back').addEventListener('click', function () { collectEdu(); S.step = 4; render(); });
    $('svrb-nr-next').addEventListener('click', function () { collectEdu(); S.step = 6; render(); });
  }

  function composeResumeText() {
    var lines = [];
    lines.push(S.name);
    var contact = [S.city, S.email, S.phone].filter(Boolean).join(' | ');
    if (contact) lines.push(contact);
    var target = targetLabel();
    if (target) lines.push('Target role: ' + target);
    lines.push('', 'Work Experience');
    S.experience.forEach(function (e) {
      var title = e.title + (e.acceptedTitle ? ' (' + e.acceptedTitle + ')' : '');
      lines.push(title + ' — ' + e.place + (e.city ? ', ' + e.city : '') + (e.datesLabel ? ' (' + e.datesLabel + ')' : ''));
      lines.push('Type of work: ' + e.type);
      e.duties.forEach(function (d) { lines.push('- ' + d); });
      (e.dutiesText || '').split('\n').map(function (s) { return s.trim(); }).filter(Boolean).forEach(function (d) {
        lines.push('- ' + d.replace(/^[-•]\s*/, ''));
      });
      if (e.numbers) lines.push('- ' + e.numbers);
    });
    var skills = S.skills.concat((S.customSkills || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean));
    if (skills.length) lines.push('', 'Skills: ' + skills.join(', '));
    if (S.tools) lines.push('Tools: ' + S.tools);
    if (S.languages.length) lines.push('Languages: ' + S.languages.map(function (l) { return l.name + ' (' + l.level + ')'; }).join(', '));
    if (S.education.length) {
      lines.push('', 'Education');
      S.education.forEach(function (e) {
        lines.push([e.credential, e.school, e.country, e.year].filter(Boolean).join(' — '));
      });
    }
    var certs = (S.certs || '').split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
    if (certs.length) { lines.push('', 'Certifications'); certs.forEach(function (c) { lines.push('- ' + c); }); }
    if (S.credNote && S.education.length) lines.push('Credential assessment: not yet done.');
    return lines.join('\n');
  }

  function jobDescriptionText() {
    if (S.posting && S.posting.length >= 80) return S.posting;
    var role = S.targetRole;
    if (role && ROLE_KEYWORDS[role]) {
      return 'Target role: ' + role + '.\nTypical requirements for this role: ' + ROLE_KEYWORDS[role].join(', ') + '.\n'
        + 'Employers hiring for ' + role + ' usually ask for proven experience in these areas, reliability, and clear communication.';
    }
    if (S.customRole) {
      return 'Target role: ' + S.customRole + '.\nTypical requirements: relevant hands-on experience, customer service, communication, teamwork, reliability, attention to detail and time management.';
    }
    return '';
  }

  function renderReview() {
    var text = composeResumeText();
    var scored = S.posting ? 'your pasted job posting' : (targetLabel() ? 'typical requirements for ' + targetLabel() : 'no job yet — you will still get jobs that fit you');
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">' + progress(7, 7, 'Check and build')
      + '<h2>Check your answers</h2>'
      + '<p class="svrb-meta">This is everything you told us. Your resume will only say what is here. '
      + 'It will be scored against ' + esc(scored) + '. Fix anything that is wrong before you build.</p>'
      + '<div class="svrb-original" id="svrb-nr-review-text">' + esc(text) + '</div>'
      + '<p class="svrb-nr-editlinks">Edit: '
      + '<button type="button" class="svrb-link" data-goto="0">job</button> · '
      + '<button type="button" class="svrb-link" data-goto="1">about you</button> · '
      + '<button type="button" class="svrb-link" data-goto="2">experience</button> · '
      + '<button type="button" class="svrb-link" data-goto="3">skills</button> · '
      + '<button type="button" class="svrb-link" data-goto="4">languages</button> · '
      + '<button type="button" class="svrb-link" data-goto="5">education</button></p>'
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-honest"> Everything above is true. This resume will only say what I told you.</label>'
      + nav('Back', 'Build my resume', 'svrb-nr-build') + '</div>';
    bindRestart();
    wrap.querySelectorAll('[data-goto]').forEach(function (b) {
      b.addEventListener('click', function () { S.step = parseInt(b.getAttribute('data-goto'), 10); render(); });
    });
    $('svrb-nr-back').addEventListener('click', function () { S.step = 5; render(); });
    $('svrb-nr-build').addEventListener('click', function () {
      if (!$('svrb-nr-honest').checked) { nrError('Please tick the box to confirm everything is true.'); return; }
      generate(composeResumeText(), jobDescriptionText());
    });
  }

  // ------------------------------------------- photo and paste review
  function renderReviewText() {
    var isPhoto = S.mode === 'photo';
    wrap.innerHTML = '<div class="svrb-card svrb-nr-card">'
      + '<h2>' + (isPhoto ? 'Photo of your paper resume' : 'Paste your resume text') + '</h2>'
      + (isPhoto
        ? '<p class="svrb-meta">Take a clear, straight-on photo in good light. The photo is sent only to read the text and is never stored here. You check and fix the text before anything is built.</p>'
          + '<p><label class="svrb-btn svrb-btn-primary" for="svrb-nr-photo">Choose or take a photo</label>'
          + '<input type="file" id="svrb-nr-photo" accept="image/jpeg,image/png,image/webp" capture="environment" hidden></p>'
          + '<p class="svrb-meta" id="svrb-nr-photo-note"></p>'
        : '<p class="svrb-meta">Paste the resume text from your email or notes. Then check it below.</p>')
      + field(isPhoto ? 'Text we read — check and fix it' : 'Your resume text — check and fix it', 'svrb-nr-review-input', S.reviewText,
          { textarea: true, rows: 12, placeholder: isPhoto ? 'The text from your photo will appear here.' : 'Paste your full resume text here.', voice: true })
      + field('Job posting (optional)', 'svrb-nr-review-posting', S.posting, { textarea: true, rows: 4, placeholder: 'Paste a job posting for an honest ATS score, or leave blank.' })
      + '<label class="svrb-nr-check"><input type="checkbox" id="svrb-nr-honest"> Everything above is true. This resume will only say what I told you.</label>'
      + nav('Back', 'Build my resume', 'svrb-nr-build') + '</div>';
    bindVoice();
    var photoInput = $('svrb-nr-photo');
    if (photoInput) photoInput.addEventListener('change', function () { handlePhoto(photoInput.files[0]); });
    $('svrb-nr-back').addEventListener('click', function () {
      S.reviewText = val('svrb-nr-review-input'); S.posting = val('svrb-nr-review-posting');
      S.mode = ''; render();
    });
    $('svrb-nr-build').addEventListener('click', function () {
      S.reviewText = val('svrb-nr-review-input');
      S.posting = val('svrb-nr-review-posting');
      if (S.reviewText.length < 120) { nrError('That text is too short to build from. Please add your full resume text.'); return; }
      if (S.reviewText.length > 24000) { nrError('That text is over 24,000 characters. Only the first part would be used, so shorten it first and keep your education and recent jobs near the top.'); return; }
      if (S.posting && S.posting.length < 80) { nrError('That job posting is too short to score against. Paste the full posting, or clear it.'); return; }
      if (!$('svrb-nr-honest').checked) { nrError('Please tick the box to confirm everything is true.'); return; }
      generate(S.reviewText, S.posting);
    });
  }

  function handlePhoto(file) {
    if (!file) return;
    var note = $('svrb-nr-photo-note');
    note.textContent = 'Reading your photo…';
    nrError('');
    var img = new Image();
    var url = URL.createObjectURL(file);
    img.onload = function () {
      URL.revokeObjectURL(url);
      var max = 1600;
      var scale = Math.min(1, max / Math.max(img.width, img.height));
      var canvas = document.createElement('canvas');
      canvas.width = Math.round(img.width * scale);
      canvas.height = Math.round(img.height * scale);
      canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
      var dataUrl = canvas.toDataURL('image/jpeg', 0.85);
      var base64 = dataUrl.split(',')[1] || '';
      var fd = new FormData();
      fd.append('action', 'svrb_ocr');
      fd.append('nonce', SVRB.nonce);
      if (window.SVRB_IDENTITY) { fd.append('guestDevice', window.SVRB_IDENTITY.device()); fd.append('guestFp', window.SVRB_IDENTITY.fp()); }
      fd.append('mime', 'image/jpeg');
      fd.append('image', base64);
      fetch(SVRB.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
        .then(function (r) {
          return r.text().then(function (text) {
            try { return JSON.parse(text); } catch (e) {
              throw new Error('Photo reading was blocked or the server sent an unexpected reply. Please try again, or paste your resume text instead.');
            }
          });
        })
        .then(function (j) {
          if (!j || !j.success) throw new Error((j && j.data && j.data.message) || 'Photo reading failed. Please paste your resume text instead.');
          if (j.data.status === 'guest_limit') { note.textContent = j.data.message; return; }
          S.reviewText = j.data.text || '';
          if (S.reviewText.length > 24000) {
            S.reviewText = S.reviewText.slice(0, 24000);
            note.textContent = 'That photo held more than 24,000 characters, so only the first part was kept. Check your education and recent jobs are included.';
          }
          save();
          var box = $('svrb-nr-review-input');
          if (box) box.value = S.reviewText;
          note.textContent = 'Done. Check every line below and fix anything we read wrong, then press Build my resume.';
        })
        .catch(function (e) { note.textContent = ''; nrError(e.message); });
    };
    img.onerror = function () { URL.revokeObjectURL(url); nrError('That photo could not be opened. Please try another photo, or paste your resume text.'); };
    img.src = url;
  }

  // ------------------------------------------------------------ generate
  // Reuse the proven Door 1 engine: fill its boxes and press its button.
  function generate(resumeText, jobText) {
    var resumeEl = $('svrb-resume'), jobEl = $('svrb-job'), btn = $('svrb-translate');
    if (!resumeEl || !btn) { nrError('The builder is still loading. Please wait a moment and press Build again.'); return; }
    resumeEl.value = resumeText;
    if (jobEl) jobEl.value = jobText || '';
    resumeEl.dispatchEvent(new Event('input', { bubbles: true }));
    showDoor(true);
    btn.click();
  }

  // ------------------------------------------------------------ doors
  function showDoor(have, push) {
    door1.hidden = !have;
    wrap.hidden = have;
    doorHave.classList.toggle('svrb-door-active', have);
    doorNone.classList.toggle('svrb-door-active', !have);
    doorHave.setAttribute('aria-pressed', have);
    doorNone.setAttribute('aria-pressed', !have);
    try { sessionStorage.setItem('svrb_door', have ? 'have' : 'none'); } catch (e) {}
    if (push !== false) {
      try { history.pushState({ svrbDoor: have ? 'have' : 'none', svrbStep: S.step, svrbMode: S.mode }, '', window.location.pathname + window.location.search); } catch (e) {}
    }
    if (!have && !wrap.innerHTML) render();
  }
  doorHave.addEventListener('click', function () { showDoor(true); });
  doorNone.addEventListener('click', function () { showDoor(false); if (!wrap.innerHTML) render(); });
  // Browser Back moves within the builder instead of leaving the tool.
  window.addEventListener('popstate', function (e) {
    var st = e.state || {};
    if (st.svrbDoor) {
      if (typeof st.svrbStep === 'number') S.step = st.svrbStep;
      if (st.svrbMode) S.mode = st.svrbMode;
      showDoor(st.svrbDoor === 'have', false);
      if (st.svrbDoor === 'none') render();
    }
  });

  // Large text toggle (counsellor friendly), remembered for the session.
  var largeBtn = $('svrb-large-text');
  if (largeBtn) {
    try {
      if (sessionStorage.getItem('svrb_large_text') === '1') {
        app.classList.add('svrb-large');
        largeBtn.setAttribute('aria-pressed', 'true');
        largeBtn.textContent = 'Normal text';
      }
    } catch (e) {}
    largeBtn.addEventListener('click', function () {
      var on = app.classList.toggle('svrb-large');
      largeBtn.setAttribute('aria-pressed', on);
      largeBtn.textContent = on ? 'Normal text' : 'Larger text';
      try { sessionStorage.setItem('svrb_large_text', on ? '1' : '0'); } catch (e) {}
    });
  }

  // Print-friendly resume button beside PDF/DOCX. Guests keep the same
  // download gate; signed-in users get a clean print view of the paper.
  var observer = new MutationObserver(function () {
    var actions = document.querySelector('.svrb-doc-actions');
    if (actions && !$('svrb-print')) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'svrb-btn svrb-btn-small';
      b.id = 'svrb-print';
      b.textContent = 'Print';
      b.addEventListener('click', function () {
        if (SVRB.isGuest) {
          var pdf = $('svrb-pdf');
          if (pdf) pdf.click();
          return;
        }
        window.print();
      });
      actions.appendChild(b);
    }
  });
  observer.observe(app, { childList: true, subtree: true });

  // Deep link: ?door=none opens Door 2 directly (partner and social links).
  try {
    var params = new URLSearchParams(window.location.search);
    var savedDoor = '';
    try { savedDoor = sessionStorage.getItem('svrb_door') || ''; } catch (e) {}
    if (params.get('door') === 'none' || params.get('door') === 'noresume') {
      showDoor(false, false);
    } else if (savedDoor === 'none' && (S.mode || S.step > 0 || S.name)) {
      // Refresh mid-interview: restore the exact place, and say so.
      showDoor(false, false);
      render();
      var restored = document.createElement('p');
      restored.className = 'svrb-notice';
      restored.textContent = 'Welcome back — we restored your place and your answers from this tab.';
      wrap.insertBefore(restored, wrap.firstChild);
    }
  } catch (e) {}
})();
