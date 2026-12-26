(function () {
  'use strict';
  var cfg = window.SVPB || {};

  // Resume Builder integration banner.
  if (cfg.isResumePage) {
    if (cfg.publicUrl) {
      var banner = document.createElement('div');
      banner.className = 'svpb-stats';
      banner.innerHTML = '<strong>Your portfolio:</strong> <a href="' + cfg.publicUrl + '" target="_blank" rel="noopener">' + cfg.publicUrl + '</a> ' +
        '<button type="button" class="svpb-textbtn" id="svpb-insert-link">Insert portfolio link</button>';
      var target = document.querySelector('main') || document.body;
      target.insertBefore(banner, target.firstChild);
      var btn = document.getElementById('svpb-insert-link');
      if (btn) btn.addEventListener('click', function () {
        var field = document.getElementById('svrb-e-links');
        if (field) {
          var lines = field.value.split('\n').map(function (x) { return x.trim(); }).filter(Boolean);
          if (lines.indexOf(cfg.publicUrl) === -1) lines.push(cfg.publicUrl);
          field.value = lines.join('\n');
          field.dispatchEvent(new Event('input', { bubbles: true }));
          field.dispatchEvent(new Event('change', { bubbles: true }));
          btn.textContent = 'Inserted into Links';
          return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(cfg.publicUrl).then(function () {
            btn.textContent = 'Copied. Paste it in the Links field after your resume opens.';
          }).catch(function () {
            btn.textContent = 'Copy this link: ' + cfg.publicUrl;
          });
        } else {
          btn.textContent = 'Copy this link: ' + cfg.publicUrl;
        }
      });
    }
    return;
  }

  var app = document.getElementById('svpb-app');
  if (!app) return;
  var $ = function (id) { return document.getElementById(id); };
  var roles = ['Data Analyst','Excel','SQL','Power BI','Digital Marketing','Customer Service','Business Analyst','Software Developer','IT Support','Cybersecurity','AI and Machine Learning','Project Manager','Product Manager','Sales','Retail and Store Associate','Warehouse and Logistics','Admin and Office Assistant','Virtual Assistant','Finance and Accounting','Human Resources','Banking and Financial Services','Healthcare Support','Teaching and Education','Hospitality and Food Service','Social Media Manager','Graphic Designer','Content Writer','Data Entry','Receptionist','Security Guard','General Interview'];
  var skillIdeas = ['Lesson Planning','Classroom Management','Tutoring','Patient Care','Caregiving','Customer Service','Sales','Cash Handling','Inventory','Admin','Scheduling','Record Keeping','Communication','Teamwork','Problem Solving','Microsoft Office','Excel','SQL','Power BI','Python','Data Entry','Bookkeeping','Social Media','Canva','Figma','WordPress','SEO','Google Analytics','Project Management','Food Safety','Warehouse Operations','Childcare','Reception','Public Speaking','Writing','Photography','Video Editing'];
  $('svpb-roles').innerHTML = roles.map(function (r) { return '<option value="' + esc(r) + '">'; }).join('');
  $('svpb-skill-list').innerHTML = skillIdeas.map(function (r) { return '<option value="' + esc(r) + '">'; }).join('');

  var state = { portfolio: null, certificates: [], courseProjects: [] };
  var professionExamples = [
    { match: /teach|education|tutor|school/i, headline: 'Helping students read, write, and pass with confidence', skills: 'Lesson planning, classroom management, tutoring', goal: 'A teaching role in Toronto', title: 'Reading program for my class', link: 'School page, video, or document link', metrics: 'Example: 28 students improved reading levels', tools: 'Lesson plans, Google Classroom', problem: 'Many students were reading below grade level...', did: 'I planned weekly reading groups and tracked progress...' },
    { match: /health|nurse|care|medical|clinic/i, headline: 'Calm, reliable care support for patients and families', skills: 'Patient care, record keeping, communication', goal: 'A healthcare support role', title: 'Patient intake support at a clinic', link: 'Certificate or program link', metrics: 'Example: supported 40 patients a week', tools: 'Patient records, scheduling', problem: 'Patients waited too long at intake...', did: 'I organized intake forms and guided patients...' },
    { match: /sales|retail|store|cashier/i, headline: 'Friendly sales help that turns visitors into buyers', skills: 'Sales, cash handling, customer service', goal: 'A sales associate role', title: 'Weekend sales display that sold out', link: 'Shop or social media link', metrics: 'Example: sales up 20 percent that month', tools: 'POS, inventory, display', problem: 'Slow products were not moving...', did: 'I rebuilt the display and greeted every customer...' },
    { match: /admin|office|assistant|reception|virtual/i, headline: 'Organized admin support that keeps offices running', skills: 'Scheduling, Microsoft Office, record keeping', goal: 'An admin assistant role', title: 'Filing system for a busy office', link: 'Document or portfolio link', metrics: 'Example: cut search time from hours to minutes', tools: 'Excel, email, calendars', problem: 'Files were hard to find...', did: 'I sorted, named, and indexed every file...' },
    { match: /data|excel|sql|power bi|analyst/i, headline: 'Excel and SQL projects for small business teams', skills: 'Excel, SQL, Power BI', goal: 'A data analyst role in Toronto', title: 'Sales dashboard in Excel', link: 'GitHub, Tableau, Power BI, or live site link', metrics: 'Example: 12 reports automated', tools: 'Excel, pivot tables', problem: 'The team could not see which products sold best...', did: 'I cleaned the data and built a simple dashboard...' }
  ];
  var genericExamples = { headline: 'What you do and who you help', skills: 'Your strongest skills', goal: 'The job you want next', title: 'Name of your best work or project', link: 'Link to your work, if you have one', metrics: 'Example: a true result with a number', tools: 'Tools you used', problem: 'What problem did you solve?', did: 'What did you do, step by step?' };
  function examplesFor(role) {
    for (var i = 0; i < professionExamples.length; i++) {
      if (professionExamples[i].match.test(role || '')) return professionExamples[i];
    }
    return genericExamples;
  }
  function applyExamples() {
    var ex = examplesFor($('svpb-role').value);
    $('svpb-headline').placeholder = ex.headline;
    $('svpb-skills').placeholder = ex.skills;
    $('svpb-bio-goal').placeholder = ex.goal;
    document.querySelectorAll('.svpb-project').forEach(function (card) {
      var set = function (cls, val) { var el = card.querySelector('.' + cls); if (el) el.placeholder = val; };
      set('p-title', ex.title); set('p-link', ex.link); set('p-metrics', ex.metrics);
      set('p-skills', ex.tools); set('p-problem', ex.problem); set('p-did', ex.did);
    });
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function status(msg) { $('svpb-status').textContent = msg; }
  function post(action, data, isForm) {
    var fd;
    if (isForm) { fd = data; }
    else {
      fd = new FormData();
      fd.append('data', JSON.stringify(data || {}));
    }
    fd.append('action', 'svpb_' + action);
    fd.append('nonce', cfg.nonce);
    return fetch(cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
  }

  function projectCard(p, index) {
    p = p || {};
    var skills = (p.skills || []).join(', ');
    return '<div class="svpb-project" data-index="' + index + '">' +
      '<h3>Project ' + (index + 1) + '</h3>' +
      '<label>Project title <input type="text" maxlength="180" class="p-title" value="' + esc(p.title || '') + '" placeholder="Name of your best work or project"></label>' +
      '<label>Project link, optional <input type="text" class="p-link" value="' + esc(p.link || '') + '" placeholder="Link to your work, if you have one"></label>' +
      '<label>Screenshot, optional <input type="file" class="p-file" accept="image/jpeg,image/png,image/webp"></label>' +
      '<input type="hidden" class="p-image" value="' + esc(p.imageUrl || '') + '">' +
      '<label>Gallery images, optional, choose up to 8 <input type="file" class="p-gallery-file" accept="image/jpeg,image/png,image/webp" multiple></label>' +
      '<input type="hidden" class="p-gallery" value="' + esc(JSON.stringify(p.gallery || [])) + '">' +
      '<label>Video link, optional <input type="text" class="p-video" value="' + esc(p.videoUrl || '') + '" placeholder="YouTube or Vimeo link"></label>' +
      '<label>Dashboard embed link, optional <input type="text" class="p-embed" value="' + esc(p.embedUrl || '') + '" placeholder="Power BI publish to web, Tableau Public, or Looker Studio embed link"></label>' +
      '<p class="svpb-hint">Only embed dashboards you published with no private data. Anyone with your portfolio link can see the dashboard.</p>' +
      '<label>Result highlight, only true numbers <input type="text" maxlength="300" class="p-metrics" value="' + esc(p.metrics || '') + '" placeholder="Example: a true result with a number"></label>' +
      '<input type="hidden" class="p-repo-language" value="' + esc(p.repoLanguage || '') + '">' +
      '<input type="hidden" class="p-repo-stars" value="' + esc(p.repoStars || 0) + '">' +
      '<label>Tools and skills, separated by commas <input type="text" class="p-skills" list="svpb-skill-list" value="' + esc(skills) + '" placeholder="Tools you used"></label>' +
      '<label>Date, optional <input type="text" class="p-date" value="' + esc(p.dateLabel || '') + '" placeholder="December 2026"></label>' +
      '<label>What was the problem? <textarea class="p-problem" rows="3" placeholder="What problem did you solve?">' + esc(p.problem || '') + '</textarea></label>' +
      voiceBtn('p-problem') +
      '<label>What did you do? <textarea class="p-did" rows="4" placeholder="What did you do, step by step?">' + esc(p.did || '') + '</textarea></label>' +
      voiceBtn('p-did') +
      '<label>What was the result? <textarea class="p-result" rows="3" placeholder="Only true results. Leave blank if you do not know yet.">' + esc(p.result || '') + '</textarea></label>' +
      voiceBtn('p-result') +
      '<div><button type="button" class="svpb-btn svpb-btn-ghost p-ai" aria-label="Write case study for project ' + (index + 1) + '">Write my case study</button>' +
      '<button type="button" class="svpb-btn svpb-btn-danger p-remove" aria-label="Remove project ' + (index + 1) + '">Remove project</button></div>' +
      '<label>Your case study, edit before publishing <textarea class="p-case" rows="7" placeholder="Your polished case study will appear here. You can edit every word.">' + esc(p.caseStudy || '') + '</textarea></label>' +
      '<input type="hidden" class="p-source" value="' + esc(p.source || 'manual') + '">' +
      '<input type="hidden" class="p-course" value="' + esc(p.courseId || 0) + '">' +
      '<input type="hidden" class="p-clicks" value="' + esc(p.clicks || 0) + '">' +
      '</div>';
  }
  function voiceBtn(cls) {
    var label = cls === 'p-problem' ? 'the problem' : (cls === 'p-did' ? 'what you did' : 'the result');
    return '<button type="button" class="svpb-textbtn p-voice" data-target="' + cls + '" aria-label="Answer by voice: ' + label + '">Answer by voice</button>';
  }
  function renderProjects(projects) {
    if (!projects || !projects.length) projects = [{}];
    $('svpb-projects').innerHTML = projects.map(projectCard).join('');
    bindProjects();
    preview();
  }
  function collect() {
    var projects = [];
    document.querySelectorAll('.svpb-project').forEach(function (card) {
      var val = function (cls) { var el = card.querySelector('.' + cls); return el ? el.value.trim() : ''; };
      projects.push({
        title: val('p-title'), link: val('p-link'), imageUrl: val('p-image'),
        skills: val('p-skills').split(',').map(function (s) { return s.trim(); }).filter(Boolean),
        dateLabel: val('p-date'), problem: val('p-problem'), did: val('p-did'),
        result: val('p-result'), caseStudy: val('p-case'), source: val('p-source') || 'manual',
        courseId: parseInt(val('p-course') || '0', 10), clicks: parseInt(val('p-clicks') || '0', 10),
        gallery: (function(){ try { return JSON.parse(val('p-gallery') || '[]'); } catch(e) { return []; } })(),
        videoUrl: val('p-video'), embedUrl: val('p-embed'), metrics: val('p-metrics'),
        repoLanguage: val('p-repo-language'), repoStars: parseInt(val('p-repo-stars') || '0', 10)
      });
    });
    return {
      name: $('svpb-name').value.trim(), role: $('svpb-role').value.trim(),
      headline: $('svpb-headline').value.trim(), location: $('svpb-location').value.trim(),
      slug: $('svpb-slug').value.trim(), photoUrl: $('svpb-photo-url').value.trim(),
      skills: $('svpb-skills').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean),
      theme: $('svpb-theme').value, hideContact: $('svpb-hide-contact').checked,
      contactMode: $('svpb-contact-mode').value, contactEmail: $('svpb-contact-email').value.trim(),
      noindex: $('svpb-noindex').checked, showcaseConsent: $('svpb-showcase').checked,
      partner: ($('svpb-partner') ? $('svpb-partner').value.trim() : (cfg.partner || '')), partnerSet: !!$('svpb-partner'), projects: projects,
      bioHeadline: $('svpb-bio-headline').value.trim(), bioShort: $('svpb-bio-short').value.trim(),
      bioFull: $('svpb-bio-full').value.trim(), accent: $('svpb-accent').value,
      fontChoice: $('svpb-font').value, layoutChoice: $('svpb-layout').value,
      githubUsername: $('svpb-github-username').value.trim(), autoReply: $('svpb-auto-reply').checked
    };
  }
  function preview() {
    var d = collect();
    var theme = d.theme || 'navy';
    var html = '<div class="svpb-public svpb-theme-' + esc(theme) + ' svpb-accent-' + esc(d.accent || 'orange') + ' svpb-font-' + esc(d.fontChoice || 'modern') + ' svpb-layout-' + esc(d.layoutChoice || 'classic') + '" style="padding:0;background:transparent">' +
      '<nav class="svpb-p-nav" aria-hidden="true"><span>Home</span> <span>About</span> <span>Projects</span> <span>Certificates</span> <span>Contact</span></nav>' +
      '<header class="svpb-p-hero">' +
      (d.photoUrl ? '<img class="svpb-p-photo" src="' + esc(d.photoUrl) + '" alt="Photo of ' + esc(d.name || 'you') + '">' :
        '<div class="svpb-p-initial">' + esc((d.name || 'Y').charAt(0).toUpperCase()) + '</div>') +
      '<div><p class="svpb-preview-name" style="font-size:28px;font-weight:900;margin:0">' + esc(d.name || 'Your name') + '</p>' +
      (d.role ? '<p class="svpb-p-role">' + esc(d.role) + '</p>' : '') +
      (d.headline ? '<p class="svpb-p-headline">' + esc(d.headline) + '</p>' : '') +
      (d.location ? '<p class="svpb-p-location">' + esc(d.location) + '</p>' : '') +
      '</div></header>';
    if (d.bioFull || d.bioShort) {
      html += '<section><p class="svpb-preview-h">About</p>' +
        (d.bioFull || d.bioShort).split(/\n\s*\n/).filter(Boolean).map(function (para) { return '<p>' + esc(para) + '</p>'; }).join('') + '</section>';
    }
    if (d.skills.length) {
      html += '<section><p class="svpb-preview-h">Skills <span class="svpb-tag">written by the student</span></p><div class="svpb-chips">' +
        d.skills.map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') + '</div></section>';
    }
    if (state.certificates.length) {
      html += '<section><p class="svpb-preview-h">Verified Skillzversity certificates</p><ul class="svpb-certs">' +
        state.certificates.map(function (c) { return '<li>' + esc(c.course) + '</li>'; }).join('') + '</ul></section>';
    }
    html += '<section><p class="svpb-preview-h">Projects</p>';
    d.projects.forEach(function (p) {
      if (!p.title) return;
      var caseText = p.caseStudy || [p.problem, p.did, p.result].filter(Boolean).join('\n\n');
      html += '<article class="svpb-p-project">' +
        (p.imageUrl ? '<img src="' + esc(p.imageUrl) + '" alt="Screenshot for ' + esc(p.title) + '">' : '') +
        ((p.gallery && p.gallery.length) ? '<div class="svpb-gallery">' + p.gallery.map(function(g){return '<img src="' + esc(g) + '" alt="Project image for ' + esc(p.title) + '">';}).join('') + '</div>' : '') +
        (p.metrics ? '<p class="svpb-metrics">' + esc(p.metrics) + '</p>' : '') +
        (p.embedUrl ? '<p class="svpb-hint">Live dashboard embed will show on your published site.</p>' : '') +
        (p.videoUrl ? '<p class="svpb-hint">Video will show on your published site.</p>' : '') +
        '<p class="svpb-preview-h">' + esc(p.title) + '</p>' +
        (p.skills.length ? '<div class="svpb-chips">' + p.skills.map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') + '</div>' : '') +
        caseText.split(/\n\s*\n/).filter(Boolean).map(function (para) { return '<p>' + esc(para) + '</p>'; }).join('') +
        (p.link ? '<p><span class="svpb-p-link">View project</span></p>' : '') +
        '</article>';
    });
    html += '</section><footer class="svpb-p-footer"><p>Built with the Skillzversity Professional Portfolio Website Builder.</p></footer></div>';
    $('svpb-preview').innerHTML = html;
  }
  function bindProjects() {
    document.querySelectorAll('.svpb-project').forEach(function (card) {
      card.querySelectorAll('input,textarea,select').forEach(function (el) {
        el.addEventListener('input', preview);
        el.addEventListener('change', preview);
      });
      var remove = card.querySelector('.p-remove');
      if (remove) remove.addEventListener('click', function () {
        var current = collect().projects;
        var idx = parseInt(card.getAttribute('data-index'), 10);
        current.splice(idx, 1);
        renderProjects(current.length ? current : [{}]);
        status('Project ' + (idx + 1) + ' removed.');
        var addBtn = $('svpb-add-project'); if (addBtn) addBtn.focus();
      });
      var ai = card.querySelector('.p-ai');
      if (ai) ai.addEventListener('click', function () {
        var idx = parseInt(card.getAttribute('data-index'), 10);
        var project = collect().projects[idx];
        ai.disabled = true; ai.textContent = 'Writing...';
        post('ai_case', project).then(function (j) {
          ai.disabled = false; ai.textContent = 'Write my case study';
          if (j.success) {
            card.querySelector('.p-case').value = j.data.caseStudy;
            status('Case study ready. Edit every word before publishing. Check any square-bracket placeholder.');
            preview();
          } else {
            status((j.data && j.data.message) || 'Writing did not finish. Your answers are still here.');
          }
        }).catch(function () {
          ai.disabled = false; ai.textContent = 'Write my case study';
          status('Writing did not finish. Your answers are still here.');
        });
      });
      var file = card.querySelector('.p-file');
      if (file) file.addEventListener('change', function () {
        if (!file.files.length) return;
        upload(file.files[0]).then(function (url) {
          card.querySelector('.p-image').value = url;
          status('Screenshot added.');
          preview();
        }).catch(function (msg) { status(msg); });
      });
      var gfile = card.querySelector('.p-gallery-file');
      if (gfile) gfile.addEventListener('change', function () {
        var files = Array.prototype.slice.call(gfile.files, 0, 8);
        if (!files.length) return;
        status('Uploading gallery images...');
        var urls = [];
        (function next(i) {
          if (i >= files.length) {
            card.querySelector('.p-gallery').value = JSON.stringify(urls);
            status('Gallery added with ' + urls.length + ' images.');
            preview();
            return;
          }
          upload(files[i]).then(function (url) { urls.push(url); next(i + 1); })
            .catch(function (msg) { status(msg); });
        })(0);
      });
      card.querySelectorAll('.p-voice').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var target = card.querySelector('.' + btn.getAttribute('data-target'));
          speakInto(target, btn);
        });
      });
    });
  }
  function speakInto(target, btn) {
    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!Recognition) {
      status('Voice answers are not supported in this browser. Typing works as normal.');
      target.focus();
      return;
    }
    var rec = new Recognition();
    rec.lang = navigator.language || 'en-US';
    rec.interimResults = false;
    btn.textContent = 'Listening... tap again to stop';
    rec.onresult = function (e) {
      var text = e.results[0][0].transcript;
      target.value = (target.value ? target.value + ' ' : '') + text;
      target.dispatchEvent(new Event('input', { bubbles: true }));
      status('Voice answer added. Edit it before publishing.');
    };
    rec.onerror = function () { status('Voice did not finish. Typing works as normal.'); };
    rec.onend = function () { btn.textContent = 'Answer by voice'; };
    btn.onclick = function () { try { rec.stop(); } catch (e) {} };
    try { rec.start(); } catch (e) { status('Voice did not start. Typing works as normal.'); }
  }
  function upload(file) {
    var fd = new FormData();
    fd.append('file', file);
    return post('upload', fd, true).then(function (j) {
      if (j.success) return j.data.url;
      throw (j.data && j.data.message) || 'Upload did not finish.';
    });
  }
  function fill(p) {
    if (!p) { renderProjects([{}]); return; }
    state.portfolio = p;
    $('svpb-name').value = p.name || '';
    $('svpb-role').value = p.role || '';
    $('svpb-headline').value = p.headline || '';
    $('svpb-location').value = p.location || '';
    $('svpb-slug').value = p.slug || '';
    $('svpb-photo-url').value = p.photoUrl || '';
    $('svpb-skills').value = (p.skills || []).join(', ');
    $('svpb-theme').value = p.theme || 'navy';
    $('svpb-hide-contact').checked = !!p.hideContact;
    $('svpb-contact-mode').value = p.contactMode || 'relay';
    $('svpb-contact-email').value = p.contactEmail || '';
    $('svpb-noindex').checked = !!p.noindex;
    $('svpb-showcase').checked = !!p.showcaseConsent;
    $('svpb-bio-headline').value = p.bioHeadline || '';
    $('svpb-bio-short').value = p.bioShort || '';
    $('svpb-bio-full').value = p.bioFull || '';
    $('svpb-accent').value = p.accent || 'orange';
    $('svpb-font').value = p.fontChoice || 'modern';
    $('svpb-layout').value = p.layoutChoice || 'classic';
    $('svpb-github-username').value = p.githubUsername || '';
    $('svpb-auto-reply').checked = !!p.autoReply;
    if ($('svpb-partner')) $('svpb-partner').value = p.partner || cfg.partner || '';
    var partnerBox = $('svpb-partner-box');
    if (partnerBox) partnerBox.hidden = !((p.partner || cfg.partner || ''));
    renderProjects(p.projects && p.projects.length ? p.projects : [{}]);
    applyExamples();
    renderStats(p);
    renderAnalytics();
    renderInbox();
  }
  function renderStats(p) {
    if (!p) return;
    var clicks = (p.projects || []).reduce(function (sum, pr) { return sum + (pr.clicks || 0); }, 0);
    $('svpb-stats').innerHTML = '<strong>Status:</strong> ' + esc(p.status) +
      ' &nbsp; <strong>Views:</strong> ' + (p.views || 0) +
      ' &nbsp; <strong>Project clicks:</strong> ' + clicks +
      '<br><span class="svpb-hint">Views while you are signed in, internal checks, and bots are not counted.</span>';
    if (p.status === 'published') {
      var url = p.publicUrl;
      $('svpb-share').innerHTML = '<strong>Your public link:</strong> <a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(url) + '</a><br>' +
        '<a target="_blank" rel="noopener" href="https://www.linkedin.com/sharing/share-offsite/?url=' + encodeURIComponent(url) + '">Share on LinkedIn</a>' +
        '<a target="_blank" rel="noopener" href="https://wa.me/?text=' + encodeURIComponent(url) + '">WhatsApp</a>' +
        '<a target="_blank" rel="noopener" href="https://twitter.com/intent/tweet?url=' + encodeURIComponent(url) + '">X</a>' +
        '<a href="' + esc(url) + 'pdf/">PDF summary</a>' +
        '<button type="button" class="svpb-textbtn" id="svpb-bullets">Resume bullets from my projects</button>' +
        '<div id="svpb-bullet-list"></div>';
      var b = $('svpb-bullets');
      if (b) b.addEventListener('click', function () {
        post('bullets', {}).then(function (j) {
          if (!j.success) return;
          $('svpb-bullet-list').innerHTML = '<ul>' + j.data.bullets.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' +
            '<a href="' + esc(j.data.resumeUrl) + '">Open Resume Builder</a>';
        });
      });
    } else {
      $('svpb-share').innerHTML = '';
    }
  }
  function renderAnalytics() {
    post('analytics', {}).then(function (j) {
      var box = $('svpb-analytics');
      if (!j.success || !j.data.analytics) { box.innerHTML = '<h3>Portfolio visitor analytics</h3><p class="svpb-hint">Publish your portfolio and visitor numbers will appear here. Views while you are signed in, internal checks, and bots are not counted.</p>'; return; }
      var a = j.data.analytics;
      var days = Object.keys(a.days || {});
      var max = Math.max.apply(null, days.map(function(d){return a.days[d];}).concat([1]));
      var bars = days.map(function(d){
        var h = Math.round((a.days[d] / max) * 100);
        return '<div class="svpb-bar-row"><span>' + esc(d.slice(5)) + '</span><div class="svpb-bar"><i style="width:' + h + '%"></i></div><strong>' + a.days[d] + '</strong></div>';
      }).join('');
      var refs = (a.referrers || []).map(function(r){return '<li>' + esc(r.referrer_domain) + ': ' + r.total + '</li>';}).join('');
      var countries = (a.countries || []).map(function(r){return '<li>' + esc(r.country) + ': ' + r.total + '</li>';}).join('');
      box.innerHTML = '<h3>Portfolio visitor analytics</h3>' +
        '<p><strong>Views:</strong> ' + a.views + ' &nbsp; <strong>Project clicks:</strong> ' + a.projectClicks + ' &nbsp; <strong>Employer messages:</strong> ' + a.contactSubmissions + '</p>' +
        '<h4>Views, last 14 days</h4>' + bars +
        (refs ? '<h4>Where visitors came from</h4><ul>' + refs + '</ul>' : '') +
        (countries ? '<h4>Visitor countries</h4><ul>' + countries + '</ul>' : '') +
        '<p class="svpb-hint">Totals only. No visitor identity is shown. Views while you are signed in, internal checks, and bots are excluded.</p>';
    }).catch(function(){});
  }
  function renderInbox() {
    var box = $('svpb-inbox');
    if (!cfg.loggedIn) { box.innerHTML = '<h3>Employer inbox</h3><p class="svpb-hint">Employer messages from your portfolio contact form will appear here after you publish.</p>'; return; }
    post('messages', {}).then(function (j) {
      if (!j.success) { box.innerHTML = ''; return; }
      var msgs = j.data.messages || [];
      if (!msgs.length) { box.innerHTML = '<h3>Employer inbox</h3><p class="svpb-hint">No employer messages yet.</p>'; return; }
      box.innerHTML = '<h3>Employer inbox</h3>' + msgs.map(function(m){
        return '<article class="svpb-message' + (m.is_read == 1 ? '' : ' svpb-unread') + '">' +
          '<strong>' + esc(m.from_name) + '</strong>' + (m.company ? ' - ' + esc(m.company) : '') +
          '<br><a href="mailto:' + esc(m.from_email) + '">' + esc(m.from_email) + '</a> <span class="svpb-hint">' + esc(m.created_at) + '</span>' +
          '<p>' + esc(m.message) + '</p>' +
          (m.is_read == 1 ? '' : '<button type="button" class="svpb-textbtn" data-read="' + m.id + '">Mark as read</button>') +
          '</article>';
      }).join('');
      box.querySelectorAll('[data-read]').forEach(function(btn){
        btn.addEventListener('click', function(){
          post('message_read', { id: parseInt(btn.getAttribute('data-read'), 10) }).then(renderInbox);
        });
      });
    }).catch(function(){});
  }
  function renderCourseProjects() {
    var box = $('svpb-course-projects');
    if (!state.courseProjects.length) { box.innerHTML = ''; return; }
    box.innerHTML = '<h3>Completed Skillzversity course projects</h3>' +
      state.courseProjects.map(function (c, i) {
        return '<button type="button" class="svpb-btn svpb-btn-ghost" data-course="' + i + '">Add: ' + esc(c.title) + '</button>';
      }).join('');
    box.querySelectorAll('[data-course]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var c = state.courseProjects[parseInt(btn.getAttribute('data-course'), 10)];
        var current = collect().projects.filter(function (p) { return p.title; });
        current.push({ title: c.title, source: 'course', courseId: c.courseId, skills: [] });
        renderProjects(current);
        status('Course project added. Answer the three questions in your own words.');
      });
    });
  }

  app.querySelectorAll('input,textarea,select').forEach(function (el) {
    el.addEventListener('input', preview);
    el.addEventListener('change', preview);
  });
  $('svpb-add-project').addEventListener('click', function () {
    var current = collect().projects;
    current.push({});
    renderProjects(current);
    status('Project ' + current.length + ' added. Fill in the title first.');
    var cards = document.querySelectorAll('.svpb-project .p-title');
    if (cards.length) cards[cards.length - 1].focus();
  });
  var largerBtn = $('svpb-larger');
  function setLarger(on) {
    app.classList.toggle('svpb-large', on);
    largerBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    try { localStorage.setItem('svpb-large', on ? '1' : '0'); } catch (e) {}
  }
  try { if (localStorage.getItem('svpb-large') === '1') setLarger(true); } catch (e) {}
  largerBtn.addEventListener('click', function () { setLarger(!app.classList.contains('svpb-large')); });
  $('svpb-photo-file').addEventListener('change', function () {
    if (!this.files.length) return;
    upload(this.files[0]).then(function (url) {
      $('svpb-photo-url').value = url;
      status('Photo added.');
      preview();
    }).catch(function (msg) { status(msg); });
  });
  $('svpb-save').addEventListener('click', function () {
    status('Saving...');
    post('save', collect()).then(function (j) {
      if (j.success) { fill(j.data.portfolio); status(j.data.message); }
      else status((j.data && j.data.message) || 'Saving did not finish.');
    });
  });
  $('svpb-publish').addEventListener('click', function () {
    status('Publishing...');
    post('publish', collect()).then(function (j) {
      if (j.success) { fill(j.data.portfolio); status(j.data.message); }
      else {
        status((j.data && j.data.message) || 'Publishing did not finish.');
        if (j.data && j.data.loginUrl) {
          $('svpb-share').innerHTML = '<a href="' + esc(j.data.loginUrl) + '">Log in free</a> or <a href="' + esc(cfg.registerUrl) + '">create a free account</a> to publish. Your draft will move into your account.';
        }
      }
    });
  });
  $('svpb-unpublish').addEventListener('click', function () {
    post('unpublish', {}).then(function (j) {
      if (j.success) { fill(j.data.portfolio); status(j.data.message); }
      else status((j.data && j.data.message) || 'Nothing to unpublish yet.');
    });
  });
  $('svpb-delete').addEventListener('click', function () {
    if (!window.confirm('Delete your portfolio and its data? This cannot be undone.')) return;
    post('delete', {}).then(function (j) {
      if (j.success) {
        state.portfolio = null;
        app.querySelectorAll('input[type="text"],input[type="email"],textarea').forEach(function (el) { el.value = ''; });
        renderProjects([{}]);
        $('svpb-stats').innerHTML = '';
        $('svpb-share').innerHTML = '';
        status(j.data.message);
      } else status((j.data && j.data.message) || 'Delete did not finish.');
    });
  });

  $('svpb-generate').addEventListener('click', function () {
    status('Generating your portfolio website...');
    post('generate', {}).then(function (j) {
      if (!j.success) { status('Generating did not finish.'); return; }
      var g = j.data.generated;
      var fillEmpty = function (id, val) { if (val && !$(id).value.trim()) $(id).value = val; };
      fillEmpty('svpb-name', g.name);
      fillEmpty('svpb-role', g.role);
      fillEmpty('svpb-headline', g.headline);
      fillEmpty('svpb-location', g.location);
      if (g.skills && g.skills.length && !$('svpb-skills').value.trim()) $('svpb-skills').value = g.skills.join(', ');
      fillEmpty('svpb-bio-headline', g.bioHeadline);
      fillEmpty('svpb-bio-short', g.bioShort);
      fillEmpty('svpb-bio-full', g.bioFull);
      applyExamples();
      if (g.certificates) state.certificates = g.certificates;
      renderProjects(g.projects && g.projects.length ? g.projects : collect().projects);
      status(j.data.message);
      preview();
    }).catch(function(){ status('Generating did not finish. Your work is still here.'); });
  });
  $('svpb-bio-generate').addEventListener('click', function () {
    status('Writing your biography...');
    post('bio', {
      name: $('svpb-name').value.trim(), role: $('svpb-role').value.trim(),
      background: $('svpb-bio-background').value.trim(), goal: $('svpb-bio-goal').value.trim(),
      skills: $('svpb-skills').value.split(',').map(function(s){return s.trim();}).filter(Boolean)
    }).then(function (j) {
      if (!j.success) { status((j.data && j.data.message) || 'Biography did not finish.'); return; }
      $('svpb-bio-headline').value = j.data.bioHeadline || '';
      $('svpb-bio-short').value = j.data.bioShort || '';
      $('svpb-bio-full').value = j.data.bioFull || '';
      status('Biography ready. Edit every word so it stays true.');
      preview();
    }).catch(function(){ status('Biography did not finish.'); });
  });
  $('svpb-github-import').addEventListener('click', function () {
    var username = $('svpb-github-username').value.trim();
    if (!username) { status('Enter your GitHub username first.'); return; }
    status('Reading your public GitHub repositories...');
    post('github', { username: username }).then(function (j) {
      var box = $('svpb-github-results');
      if (!j.success) { status((j.data && j.data.message) || 'GitHub import did not finish.'); box.innerHTML=''; return; }
      status(j.data.message);
      box.innerHTML = j.data.repos.map(function(r, i){
        return '<label class="svpb-check"><input type="checkbox" class="svpb-repo" value="' + i + '"> <strong>' + esc(r.name) + '</strong>' +
          (r.language ? ' - ' + esc(r.language) : '') + (r.stars ? ' - ' + r.stars + ' stars' : '') +
          (r.description ? '<br><span class="svpb-hint">' + esc(r.description) + '</span>' : '') + '</label>';
      }).join('') + '<button type="button" class="svpb-btn svpb-btn-ghost" id="svpb-github-add">Add chosen repositories as projects</button>';
      $('svpb-github-add').addEventListener('click', function(){
        var current = collect().projects.filter(function(p){ return p.title; });
        box.querySelectorAll('.svpb-repo:checked').forEach(function(cb){
          var r = j.data.repos[parseInt(cb.value, 10)];
          current.push({
            title: r.name, link: r.url, skills: r.language ? [r.language] : [],
            problem: '', did: r.description || '', result: '', caseStudy: r.description || '',
            source: 'github', repoLanguage: r.language, repoStars: r.stars, gallery: []
          });
        });
        renderProjects(current.length ? current : [{}]);
        status('Repositories added as projects. Answer the case study questions in your own words.');
      });
    }).catch(function(){ status('GitHub import did not finish.'); });
  });

  var dirty = false;
  app.addEventListener('input', function () {
    dirty = true;
    try { localStorage.setItem('svpb-autosave', JSON.stringify(collect())); } catch (e) {}
  });
  window.addEventListener('beforeunload', function (e) {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });
  ['svpb-save', 'svpb-publish'].forEach(function (id) {
    $(id).addEventListener('click', function () { dirty = false; });
  });
  $('svpb-role').addEventListener('input', applyExamples);
  var consentBanner = document.querySelector('.sv-consent-banner, #sv-consent-banner, [class*="sv-consent"][class*="banner"]');
  if (consentBanner && document.body.firstChild !== consentBanner) {
    document.body.insertBefore(consentBanner, document.body.firstChild);
  }
  post('load', {}).then(function (j) {
    if (j.success) {
      state.certificates = j.data.certificates || [];
      state.courseProjects = j.data.courseProjects || [];
      fill(j.data.portfolio);
      if (j.data.guestDraftPending) {
        $('svpb-share').innerHTML = '<strong>A guest draft is waiting.</strong> You already have a saved portfolio. ' +
          '<button type="button" class="svpb-textbtn" id="svpb-claim-replace">Replace my portfolio with the guest draft</button> ' +
          '<button type="button" class="svpb-textbtn" id="svpb-claim-discard">Discard the guest draft</button>';
        var claim = function (choice) {
          post('claim_choice', { choice: choice }).then(function (r) {
            if (r.success && r.data.portfolio) fill(r.data.portfolio);
            status((r.data && r.data.message) || 'Done.');
            if (r.success) $('svpb-share').innerHTML = '';
          });
        };
        $('svpb-claim-replace').addEventListener('click', function () { claim('replace'); });
        $('svpb-claim-discard').addEventListener('click', function () { claim('discard'); });
      }
      if (!j.data.portfolio) {
        try {
          var saved = JSON.parse(localStorage.getItem('svpb-autosave') || 'null');
          if (saved && (saved.name || (saved.projects && saved.projects[0] && saved.projects[0].title))) {
            fill(Object.assign({ status: 'draft', projects: saved.projects || [] }, saved));
            status('We restored your unsaved work from this device. Tap Save draft to keep it.');
          }
        } catch (e) {}
      }
      if (!cfg.loggedIn) {
        var hint = $('svpb-generate-hint');
        if (hint) hint.textContent = 'One tap starts from anything already saved on this device. After you log in free, it can also use your profile, verified courses, and saved resume skills.';
      }
      if ($('svpb-partner') && cfg.partner && !$('svpb-partner').value) $('svpb-partner').value = cfg.partner;
      var pbox = $('svpb-partner-box');
      if (pbox && cfg.partner) pbox.hidden = false;
      renderCourseProjects();
      preview();
    } else {
      renderProjects([{}]);
    }
  }).catch(function () { renderProjects([{}]); });
})();
