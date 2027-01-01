/* IRIS LOCKED PORTFOLIO STANDARD v1 (Chris, 2026-12-31): defaults Brand theme, classic serif headings, split hero; industry tailoring inside the standard. Replacement only with evidence, before/after, Iris gate pass and Chris approval. */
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

  /* Industry-tailored design (Chris, 2026-12-30). Care reference: Mom PSW
     portfolio - one hero caring image, portrait, trust badges, text cards. */
  var INDUSTRIES = {
    care:{label:'Care, PSW and childcare',match:/psw|personal support|childcare|child care|nanny|babysitter|caregiver|care worker|home care|eldercare|infant|toddler/i,order:['about','skills','projects','certificates'],labels:{about:'About my care',skills:'Care skills and training',projects:'Care experience',certificates:'Verified certificates'},badges:'Lead with years of experience, CPR, first aid and current studies.',hero:'One warm hero image of you caring, plus your portrait. One children picture is enough; keep cards text-led, no gallery overload.',headline:'25+ years caring for infants to adolescents, CPR and first aid',skills:'Childcare, infant care, CPR, first aid',goal:'A live-out childcare role',title:'Care for two families in Canada',link:'Certificate or program link, optional',metrics:'Example: 25+ years, infants to adolescents',tools:'Childcare, child safety, first aid',problem:'What care did the family need?',did:'How did you care for the children day to day?'},
    data:{label:'Data and technology',match:/data|excel|sql|power bi|python|developer|software|engineer|it support|cybersecurity|machine learning|tableau|dashboard|analyst/i,order:['projects','skills','about','certificates'],labels:{about:'About',skills:'Tools and skills',projects:'Projects and dashboards',certificates:'Verified certificates'},badges:'Lead with your strongest tools and one true result number.',hero:'A clean dashboard or project screenshot as the hero image; portrait beside your name.',headline:'Excel and SQL projects for small business teams',skills:'Excel, SQL, Power BI',goal:'A data analyst role in Toronto',title:'Sales dashboard in Excel',link:'GitHub, Tableau, Power BI, or live site link',metrics:'Example: 12 reports automated',tools:'Excel, pivot tables',problem:'The team could not see which products sold best...',did:'I cleaned the data and built a simple dashboard...'},
    marketing:{label:'Marketing and sales',match:/marketing|sales|social media|seo|ads|advertising|brand|growth|retail|customer service|copywriting/i,order:['projects','about','skills','certificates'],labels:{about:'About',skills:'Marketing skills',projects:'Campaigns and results',certificates:'Verified certificates'},badges:'Lead with channels you run and a true result, such as growth or sales.',hero:'A campaign visual or a confident portrait; show proof early.',headline:'Friendly sales help that turns visitors into buyers',skills:'Sales, social media, customer service',goal:'A marketing or sales role',title:'Weekend sales display that sold out',link:'Shop, campaign or social media link',metrics:'Example: sales up 20 percent that month',tools:'POS, inventory, display',problem:'Slow products were not moving...',did:'I rebuilt the display and greeted every customer...'},
    business:{label:'Business and admin',match:/admin|office|assistant|reception|virtual|finance|accounting|bookkeeping|human resources|project manager|operations|business analyst/i,order:['about','projects','skills','certificates'],labels:{about:'About',skills:'Office and business skills',projects:'Work highlights',certificates:'Verified certificates'},badges:'Lead with reliability proof: systems you run, volume you handle, tools you know.',hero:'A professional portrait; hero image optional and tidy, not busy.',headline:'Organized admin support that keeps offices running',skills:'Scheduling, Microsoft Office, record keeping',goal:'An admin assistant role',title:'Filing system for a busy office',link:'Document or portfolio link',metrics:'Example: cut search time from hours to minutes',tools:'Excel, email, calendars',problem:'Files were hard to find...',did:'I sorted, named, and indexed every file...'},
    creative:{label:'Creative and design',match:/graphic|design|creative|photographer|videographer|writer|content|artist|illustrator|ui|ux|figma|canva/i,order:['projects','about','skills','certificates'],labels:{about:'About the artist',skills:'Creative skills',projects:'Selected work',certificates:'Verified certificates'},badges:'Lead with your craft and style; let the work speak first.',hero:'Your strongest piece as the large hero image; galleries welcome here.',headline:'Bold design that helps small brands get noticed',skills:'Graphic design, Canva, social media design',goal:'A design role or freelance clients',title:'Brand identity for a local shop',link:'Behance, Instagram or live work link',metrics:'Example: 30 designs delivered',tools:'Canva, Figma, Photoshop',problem:'What did the client need?',did:'How did you design it, step by step?'},
    trades:{label:'Trades and services',match:/electrician|plumber|carpenter|mechanic|welder|technician|construction|cleaner|driver|warehouse|logistics|security|hospitality|cook|chef/i,order:['projects','skills','about','certificates'],labels:{about:'About',skills:'Trade skills',projects:'Jobs done',certificates:'Licences and verified certificates'},badges:'Lead with trade, years on the job, licence or safety training you truly hold.',hero:'One clear photo of finished work or you on the job, safely presented.',headline:'Reliable trade work, done safely and on time',skills:'Your trade, safety, customer service',goal:'A trades or services role',title:'Kitchen renovation completed',link:'Photo album or review link, optional',metrics:'Example: 50 jobs completed',tools:'Tools and materials you used',problem:'What was broken or needed doing?',did:'How did you do the job safely?'},
    education:{label:'Education',match:/teacher|teaching|tutor|education|school|instructor|lecturer|classroom/i,order:['about','projects','skills','certificates'],labels:{about:'About my teaching',skills:'Teaching skills',projects:'Teaching highlights',certificates:'Verified certificates'},badges:'Lead with subjects, levels and a true student result.',hero:'A warm classroom-safe image or portrait; protect student privacy.',headline:'Helping students read, write, and pass with confidence',skills:'Lesson planning, classroom management, tutoring',goal:'A teaching role in Toronto',title:'Reading program for my class',link:'School page, video, or document link',metrics:'Example: 28 students improved reading levels',tools:'Lesson plans, Google Classroom',problem:'Many students were reading below grade level...',did:'I planned weekly reading groups and tracked progress...'},
    healthcare:{label:'Healthcare',match:/nurse|nursing|healthcare|health|medical|clinic|pharmacy|dental|physiotherapy|patient/i,order:['about','skills','certificates','projects'],labels:{about:'About my practice',skills:'Clinical skills',projects:'Experience highlights',certificates:'Verified certificates'},badges:'Lead with role, setting and training you truly hold; never claim a licence you do not have.',hero:'A calm professional portrait; no patient images without consent.',headline:'Calm, reliable care support for patients and families',skills:'Patient care, record keeping, communication',goal:'A healthcare support role',title:'Patient intake support at a clinic',link:'Certificate or program link',metrics:'Example: supported 40 patients a week',tools:'Patient records, scheduling',problem:'Patients waited too long at intake...',did:'I organized intake forms and guided patients...'},
    general:{label:'General professional',match:/$^/,order:['about','skills','projects','certificates'],labels:{about:'About',skills:'Skills',projects:'Projects',certificates:'Verified certificates'},badges:'Lead with your four strongest true skills.',hero:'A clear portrait, plus one hero image of your best work if you have it.',headline:'What you do and who you help',skills:'Your strongest skills',goal:'The job you want next',title:'Name of your best work or project',link:'Link to your work, if you have one',metrics:'Example: a true result with a number',tools:'Tools you used',problem:'What problem did you solve?',did:'What did you do, step by step?'}
  };
  function suggestIndustry(role, headline, skills) {
    var hay = (role || '') + ' ' + (headline || '') + ' ' + (skills || '');
    var keys = ['care','healthcare','education','data','marketing','creative','trades','business'];
    for (var i = 0; i < keys.length; i++) { if (INDUSTRIES[keys[i]].match.test(hay)) return keys[i]; }
    return 'general';
  }
  function currentIndustry() {
    var sel = $('svpb-industry');
    var v = sel ? sel.value : 'auto';
    if (v && v !== 'auto' && INDUSTRIES[v]) return v;
    return suggestIndustry($('svpb-role').value, $('svpb-headline').value, $('svpb-skills').value);
  }

  var professionExamples = [
    { match: /teach|education|tutor|school/i, headline: 'Helping students read, write, and pass with confidence', skills: 'Lesson planning, classroom management, tutoring', goal: 'A teaching role in Toronto', title: 'Reading program for my class', link: 'School page, video, or document link', metrics: 'Example: 28 students improved reading levels', tools: 'Lesson plans, Google Classroom', problem: 'Many students were reading below grade level...', did: 'I planned weekly reading groups and tracked progress...' },
    { match: /health|nurse|care|medical|clinic/i, headline: 'Calm, reliable care support for patients and families', skills: 'Patient care, record keeping, communication', goal: 'A healthcare support role', title: 'Patient intake support at a clinic', link: 'Certificate or program link', metrics: 'Example: supported 40 patients a week', tools: 'Patient records, scheduling', problem: 'Patients waited too long at intake...', did: 'I organized intake forms and guided patients...' },
    { match: /sales|retail|store|cashier/i, headline: 'Friendly sales help that turns visitors into buyers', skills: 'Sales, cash handling, customer service', goal: 'A sales associate role', title: 'Weekend sales display that sold out', link: 'Shop or social media link', metrics: 'Example: sales up 20 percent that month', tools: 'POS, inventory, display', problem: 'Slow products were not moving...', did: 'I rebuilt the display and greeted every customer...' },
    { match: /admin|office|assistant|reception|virtual/i, headline: 'Organized admin support that keeps offices running', skills: 'Scheduling, Microsoft Office, record keeping', goal: 'An admin assistant role', title: 'Filing system for a busy office', link: 'Document or portfolio link', metrics: 'Example: cut search time from hours to minutes', tools: 'Excel, email, calendars', problem: 'Files were hard to find...', did: 'I sorted, named, and indexed every file...' },
    { match: /data|excel|sql|power bi|analyst/i, headline: 'Excel and SQL projects for small business teams', skills: 'Excel, SQL, Power BI', goal: 'A data analyst role in Toronto', title: 'Sales dashboard in Excel', link: 'GitHub, Tableau, Power BI, or live site link', metrics: 'Example: 12 reports automated', tools: 'Excel, pivot tables', problem: 'The team could not see which products sold best...', did: 'I cleaned the data and built a simple dashboard...' }
  ];
  var genericExamples = { headline: 'What you do and who you help', skills: 'Your strongest skills', goal: 'The job you want next', title: 'Name of your best work or project', link: 'Link to your work, if you have one', metrics: 'Example: a true result with a number', tools: 'Tools you used', problem: 'What problem did you solve?', did: 'What did you do, step by step?' };
  function examplesFor(role) {
    return INDUSTRIES[currentIndustry()] || genericExamples;
  }
  function applyExamples() {
    var indKey = currentIndustry();
    var ex = INDUSTRIES[indKey];
    var guide = $('svpb-industry-guide');
    if (guide) guide.innerHTML = '<strong>' + esc(ex.label) + ' design.</strong> ' + esc(ex.hero) + '<br><span class="svpb-hint">Trust badges: ' + esc(ex.badges) + ' Sections: ' + ex.order.map(function (s) { return esc(ex.labels[s]); }).join(', ') + '.</span>';
    var ph = $('svpb-projects-heading');
    if (ph) ph.textContent = '2. Your ' + ex.labels.projects.toLowerCase();
    document.querySelectorAll('.svpb-project h3').forEach(function (h, i) { h.textContent = ex.labels.projects.replace(/s$/, '') + ' ' + (i + 1); });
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
      .then(function (r) { return r.text().then(function (t) {
        try { var j = JSON.parse(t); j._status = r.status; return j; }
        catch (e) { throw new Error('bad-response'); }
      }); });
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
      slug: $('svpb-slug').value.trim(), photoUrl: $('svpb-photo-url').value.trim(), heroImageUrl: ($('svpb-hero-url') ? $('svpb-hero-url').value.trim() : ''),
      skills: $('svpb-skills').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean),
      theme: $('svpb-theme').value, industry: currentIndustry(), hideContact: $('svpb-hide-contact').checked,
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
    var theme = d.theme || 'navy'; if (theme === 'system') theme = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light'; if (['navy','light','dark'].indexOf(theme) < 0) theme = 'navy';
    var ind = INDUSTRIES[d.industry] || INDUSTRIES.general;
    var html = '<div class="svpb-public svpb-industry-' + esc(d.industry) + ' svpb-theme-' + esc(theme) + ' svpb-accent-' + esc(d.accent || 'orange') + ' svpb-font-' + esc(d.fontChoice || 'classic') + ' svpb-layout-' + esc(d.layoutChoice || 'split') + '" style="padding:0;background:transparent">' +
      '<nav class="svpb-p-nav" aria-label="Portfolio sections preview"><span>Home</span>' +
      ((d.bioFull || d.bioShort) ? '<span>' + esc(ind.labels.about) + '</span>' : '') +
      '<span>' + esc(ind.labels.projects) + '</span>' +
      (state.certificates.length ? '<span>Certificates</span>' : '') +
      '<span>' + (d.hideContact ? 'Share' : 'Contact') + '</span></nav>' +
      '<header class="svpb-p-hero">' +
      (d.photoUrl ? '<img class="svpb-p-photo" src="' + esc(d.photoUrl) + '" alt="Photo of ' + esc(d.name || 'you') + '">' :
        '<div class="svpb-p-initial">' + esc((d.name || 'Y').charAt(0).toUpperCase()) + '</div>') +
      '<div><p class="svpb-preview-name" style="font-size:28px;font-weight:900;margin:0">' + esc(d.name || 'Your name') + '</p>' +
      (d.role ? '<p class="svpb-p-role">' + esc(d.role) + '</p>' : '') +
      (d.headline ? '<p class="svpb-p-headline">' + esc(d.headline) + '</p>' : '') +
      (d.bioHeadline ? '<p class="svpb-p-bio-headline">' + esc(d.bioHeadline) + '</p>' : '') +
      (d.location ? '<p class="svpb-p-location">' + esc(d.location) + '</p>' : '') +
      (d.skills.length ? '<div class="svpb-chips svpb-trust-badges">' + d.skills.slice(0, 4).map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') + '</div>' : '') +
      '</div>' +
      (d.heroImageUrl ? '<img class="svpb-p-hero-img" src="' + esc(d.heroImageUrl) + '" alt="' + esc(d.name || 'Portfolio') + ' hero image">' : '') +
      '</header>';
    var sec = { about: '', skills: '', certificates: '', projects: '' };
    if (d.bioFull || d.bioShort) {
      sec.about += '<section><p class="svpb-preview-h">' + esc(ind.labels.about) + '</p>' +
        (d.bioFull || d.bioShort).split(/\n\s*\n/).filter(Boolean).map(function (para) { return '<p>' + esc(para) + '</p>'; }).join('') + '</section>';
    }
    if (d.skills.length) {
      sec.skills += '<section><p class="svpb-preview-h">' + esc(ind.labels.skills) + '</p><div class="svpb-chips">' +
        d.skills.map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') + '</div></section>';
    }
    if (state.certificates.length) {
      sec.certificates += '<section><p class="svpb-preview-h">' + esc(ind.labels.certificates) + '</p><ul class="svpb-certs">' +
        state.certificates.map(function (c) { return '<li>' + esc(c.course) + '</li>'; }).join('') + '</ul></section>';
    }
    sec.projects += '<section><p class="svpb-preview-h">' + esc(ind.labels.projects) + '</p>';
    if (!d.projects.some(function (p) { return p.title; })) sec.projects += '<p>No projects published yet.</p>';
    var careImages = 0;
    d.projects.forEach(function (p) {
      if (!p.title) return;
      var caseText = p.caseStudy || [p.problem, p.did, p.result].filter(Boolean).join('\n\n');
      var showImage = p.imageUrl && (d.industry !== 'care' || careImages < 1);
      if (showImage) careImages++;
      sec.projects += '<article class="svpb-p-project">' +
        '<p class="svpb-preview-h">' + esc(p.title) + '</p>' +
        (p.dateLabel ? '<p class="svpb-p-date">' + esc(p.dateLabel) + '</p>' : '') +
        (p.skills.length ? '<div class="svpb-chips">' + p.skills.map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') + '</div>' : '') +
        (p.metrics ? '<p class="svpb-metrics">Result highlight: ' + esc(p.metrics) + '</p>' : '') +
        (showImage ? '<img src="' + esc(p.imageUrl) + '" alt="Screenshot for ' + esc(p.title) + '">' : '') +
        ((p.gallery && p.gallery.length && d.industry !== 'care') ? '<div class="svpb-gallery">' + p.gallery.slice(0, d.industry === 'creative' ? 8 : 4).map(function(g){return '<img src="' + esc(g) + '" alt="Project image for ' + esc(p.title) + '">';}).join('') + '</div>' : '') +
        (p.embedUrl ? '<p class="svpb-hint">Live dashboard embed will show on your published site.</p>' : '') +
        (p.videoUrl ? '<p class="svpb-hint">Video will show on your published site.</p>' : '') +
        caseText.split(/\n\s*\n/).filter(Boolean).map(function (para) { return '<p>' + esc(para) + '</p>'; }).join('') +
        (p.link ? '<p><span class="svpb-p-link">View project</span></p>' : '') +
        '</article>';
    });
    sec.projects += '</section>';
    ind.order.forEach(function (k) { html += sec[k] || ''; });
    html += '<section><p class="svpb-preview-h">Share this portfolio</p>' +
      (d.hideContact ? '<p class="svpb-hint">Contact is hidden. Employers will see share links only, not your email or a contact form.</p>'
        : '<p class="svpb-hint">' + (d.contactMode === 'mailto' ? 'Employers will see a contact button with your email link.' : 'Employers will see a contact form. Your email stays hidden.') + '</p>') +
      '</section>';
    html += '<footer class="svpb-p-footer"><div class="svpb-footer-main"><div class="svpb-footer-brand"><span class="svpb-footer-logo"><span>Professional portfolio</span></span>' +
      (d.name ? '<p class="svpb-footer-person">' + esc(d.name) + '</p>' : '') +
      (d.role ? '<p class="svpb-footer-role">' + esc(d.role) + '</p>' : '') +
      '</div><div class="svpb-footer-cta"><span class="svpb-footer-contact">Contact</span><p>Built with the Skillzversity Professional Portfolio Website Builder, free for every profession.</p></div></div>' +
      '<div class="svpb-footer-base"><span>Powered by Skillzversity</span><span>Privacy policy</span></div></footer></div>';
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
    if ($('svpb-hero-url')) $('svpb-hero-url').value = p.heroImageUrl || '';
    $('svpb-skills').value = (p.skills || []).join(', ');
    $('svpb-theme').value = (['system','navy','light','dark'].indexOf(p.theme) >= 0 ? p.theme : 'navy');
    if ($('svpb-industry')) $('svpb-industry').value = p.industry || 'auto';
    $('svpb-hide-contact').checked = !!p.hideContact;
    $('svpb-contact-mode').value = p.contactMode || 'relay';
    $('svpb-contact-email').value = p.contactEmail || '';
    $('svpb-noindex').checked = !!p.noindex;
    $('svpb-showcase').checked = !!p.showcaseConsent;
    $('svpb-bio-headline').value = p.bioHeadline || '';
    $('svpb-bio-short').value = p.bioShort || '';
    $('svpb-bio-full').value = p.bioFull || '';
    $('svpb-accent').value = p.accent || 'orange';
    $('svpb-font').value = p.fontChoice || 'classic';
    $('svpb-layout').value = p.layoutChoice || 'split';
    $('svpb-github-username').value = p.githubUsername || '';
    $('svpb-auto-reply').checked = !!p.autoReply;
    if ($('svpb-partner')) $('svpb-partner').value = p.partner || cfg.partner || '';
    var partnerBox = $('svpb-partner-box');
    if (partnerBox) partnerBox.hidden = !((p.partner || cfg.partner || ''));
    renderProjects(p.projects && p.projects.length ? p.projects : [{}]);
    if (typeof syncContactFields === 'function') syncContactFields();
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
  if ($('svpb-hero-file')) $('svpb-hero-file').addEventListener('change', function () {
    if (!this.files.length) return;
    upload(this.files[0]).then(function (url) {
      $('svpb-hero-url').value = url;
      status('Hero image added.');
      preview();
    }).catch(function (msg) { status(msg); });
  });
  function setBusy(on) {
    ['svpb-save','svpb-publish','svpb-unpublish','svpb-delete'].forEach(function (id) {
      var b = $(id); if (b) b.disabled = on;
    });
  }
  $('svpb-save').addEventListener('click', function () {
    status('Saving...'); setBusy(true);
    post('save', collect()).then(function (j) {
      setBusy(false);
      if (j.success) { dirty = false; fill(j.data.portfolio); status(j.data.message); }
      else status(((j.data && j.data.message) || 'Saving did not finish.') + ' Your work is still here. Tap Save draft to try again.');
    }).catch(function () {
      setBusy(false);
      status('Saving did not finish. Check your connection. Your work is still here. Tap Save draft to try again.');
    });
  });
  $('svpb-publish').addEventListener('click', function () {
    status('Publishing...'); setBusy(true);
    post('publish', collect()).then(function (j) {
      setBusy(false);
      if (j.success) { dirty = false; fill(j.data.portfolio); status(j.data.message); }
      else {
        status(((j.data && j.data.message) || 'Publishing did not finish.') + ' Your work is still here.');
        if (j.data && j.data.loginUrl) {
          $('svpb-share').innerHTML = '<a href="' + esc(j.data.loginUrl) + '">Log in free</a> or <a href="' + esc(cfg.registerUrl) + '">create a free account</a> to publish. Your draft will move into your account.';
        }
      }
    }).catch(function () {
      setBusy(false);
      status('Publishing did not finish. Check your connection. Your work is still here. Tap Publish portfolio to try again.');
    });
  });
  $('svpb-unpublish').addEventListener('click', function () {
    status('Unpublishing...'); setBusy(true);
    post('unpublish', {}).then(function (j) {
      setBusy(false);
      if (j.success) { fill(j.data.portfolio); status(j.data.message); }
      else status((j.data && j.data.message) || 'Nothing to unpublish yet.');
    }).catch(function () {
      setBusy(false);
      status('Unpublishing did not finish. Check your connection and try again.');
    });
  });
  $('svpb-delete').addEventListener('click', function () {
    if (!window.confirm('Delete your portfolio and its data? This cannot be undone.')) return;
    setBusy(true);
    post('delete', {}).then(function (j) {
      setBusy(false);
      if (j.success) {
        state.portfolio = null;
        app.querySelectorAll('input[type="text"],input[type="email"],textarea').forEach(function (el) { el.value = ''; });
        renderProjects([{}]);
        $('svpb-stats').innerHTML = '';
        $('svpb-share').innerHTML = '';
        status(j.data.message);
      } else status((j.data && j.data.message) || 'Delete did not finish.');
    }).catch(function () {
      setBusy(false);
      status('Delete did not finish. Check your connection and try again.');
    });
  });

  $('svpb-generate').addEventListener('click', function () {
    var hasProjects = collect().projects.some(function (p) { return p.title; });
    if (hasProjects && !window.confirm('Generate will replace the projects below with projects already on file. Your other fields stay. Continue?')) return;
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
    var hasBio = $('svpb-bio-short').value.trim() || $('svpb-bio-full').value.trim();
    if (hasBio && !window.confirm('Write my biography will replace your current bio headline, short bio and full bio. Continue?')) return;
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
    if (!dirty) { dirty = true; status('Unsaved changes. Tap Save draft to keep them.'); }
    try {
      var draft = collect(); delete draft.contactEmail;
      localStorage.setItem('svpb-autosave', JSON.stringify(draft));
    } catch (e) {}
  });
  window.addEventListener('beforeunload', function (e) {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });
  function syncContactFields() {
    var box = $('svpb-contact-fields');
    if (box) box.hidden = $('svpb-hide-contact').checked;
  }
  $('svpb-hide-contact').addEventListener('change', function () { syncContactFields(); preview(); });
  syncContactFields();
  $('svpb-role').addEventListener('input', function () { applyExamples(); preview(); });
  if ($('svpb-industry')) $('svpb-industry').addEventListener('change', function () { applyExamples(); preview(); });
  applyExamples();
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
  }).catch(function () {
    renderProjects([{}]);
    status('Your saved portfolio did not load. Check your connection and refresh before editing, so you do not overwrite it.');
  });
})();
