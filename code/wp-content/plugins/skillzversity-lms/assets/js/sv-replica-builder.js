/* Skillzversity LMS replica — Course Builder (segment 1).
   The Courses list needs no extra JS (core generic behaviours cover it);
   everything below runs only on the builder screen. */
(function () {
  'use strict';
  var root = document.getElementById('svr-builder');
  if (!root || !window.SVR) return;
  var SVR = window.SVR;
  var qs = SVR.qs, qsa = SVR.qsa;

  var state = {
    courseId: parseInt(root.getAttribute('data-course-id') || '0', 10),
    bundle: root.getAttribute('data-bundle') === '1',
    step: root.getAttribute('data-step') || 'basics',
    course: null,
    curriculum: [],
    courses: [],
    instructors: [],
    fields: {},
    tags: [],
    instructorsSel: [],
    prereqSel: [],
    attachments: [],
    cert: '',
    bundleSel: [],
    editing: null,      // {type, id, topicId, topicTitle}
    lessonFiles: [],
    assignAttachments: [],
    quiz: null,         // {id, title, questions, settings, current}
    aiContext: 'course',
    expanded: {}
  };

  var TYPE_LABEL = { lesson: 'Lesson', quiz: 'Quiz', assignment: 'Assignment', live: 'Live' };
  var TYPE_ICON = { lesson: '▶', quiz: '?', assignment: '✎', live: '●' };
  var QTYPE_LABEL = {
    truefalse: 'True/False', mcq: 'Multiple Choice', essay: 'Open Ended/Essay',
    fillblank: 'Fill in the Blanks', short: 'Short Answer', matching: 'Matching',
    image: 'Image Answering', ordering: 'Ordering'
  };
  var QTYPE_ICON = { truefalse: 'T/F', mcq: 'MC', essay: 'ES', fillblank: 'FB', short: 'SA', matching: 'MA', image: 'IM', ordering: 'OR' };

  function esc(text) {
    var div = document.createElement('div');
    div.textContent = text == null ? '' : String(text);
    return div.innerHTML;
  }
  function uid() { return 't' + Math.random().toString(36).slice(2, 11); }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? n.value : ''; }
  function setVal(id, v) { var n = el(id); if (n) n.value = v == null ? '' : v; }
  function checked(id) { var n = el(id); return !!(n && n.checked); }
  function setChecked(id, v) { var n = el(id); if (n) n.checked = !!v; }
  function radioVal(name) { var n = qs('input[name="' + name + '"]:checked', root); return n ? n.value : ''; }
  function setRadio(name, v) { qsa('input[name="' + name + '"]', root).forEach(function (n) { n.checked = n.value === v; }); }

  function getEditor(id) {
    var ed = window.tinymce && tinymce.get(id);
    if (ed) return ed.getContent();
    var ta = el(id);
    return ta ? ta.value : '';
  }
  function setEditor(id, html) {
    var ta = el(id);
    if (ta) ta.value = html || '';
    var ed = window.tinymce && tinymce.get(id);
    if (ed) ed.setContent(html || '');
  }
  function refreshEditor(id) {
    var ed = window.tinymce && tinymce.get(id);
    if (ed && ed.show) { try { ed.show(); } catch (e) {} }
  }

  function openModal(id) { var m = el(id); if (m) m.hidden = false; }
  function closeModal(id) { var m = el(id); if (m) m.hidden = true; }
  qsa('[data-close-modal]', root).forEach(function (btn) {
    btn.addEventListener('click', function () { closeModal(btn.getAttribute('data-close-modal')); });
  });
  qsa('.svr-b__modal-backdrop', root).forEach(function (bd) {
    bd.addEventListener('click', function (e) { if (e.target === bd) bd.hidden = true; });
  });

  function setStatus(text) { var s = el('svr-builder-status'); if (s) s.textContent = text || ''; }
  function markDirty() { setStatus('Unsaved changes'); }

  function mediaPicker(opts, cb) {
    if (!window.wp || !wp.media) { SVR.toast('Media library is unavailable.', 'error'); return; }
    var frame = wp.media({
      title: opts.title || 'Select media',
      multiple: !!opts.multiple,
      library: opts.type ? { type: opts.type } : {}
    });
    frame.on('select', function () {
      var sel = frame.state().get('selection').toJSON();
      cb(opts.multiple ? sel : sel[0]);
    });
    frame.open();
  }

  function fileRows(container, files, onRemove) {
    container.innerHTML = '';
    (files || []).forEach(function (f, i) {
      var row = document.createElement('div');
      row.className = 'svr-b__file-row';
      row.innerHTML = '<span>' + esc(f.title || f.filename || ('#' + f.id)) + '</span>';
      var rm = document.createElement('button');
      rm.type = 'button'; rm.className = 'svr-icon-btn is-danger'; rm.textContent = '✕';
      rm.addEventListener('click', function () { onRemove(i); });
      row.appendChild(rm);
      container.appendChild(row);
    });
  }

  /* ================= Load + populate ================= */
  function load() {
    setStatus('Loading…');
    return SVR.ajax('svr_builder_load', { course_id: state.courseId, bundle: state.bundle ? 1 : 0 }).then(function (data) {
      state.course = data.course;
      state.curriculum = data.curriculum || [];
      state.courses = data.courses || [];
      state.instructors = data.instructors || [];
      state.fields = data.fields || {};
      applyFieldVisibility();
      if (state.bundle) populateBundle(data.course);
      else populateCourse(data.course);
      renderCurriculum();
      renderBundlePicker();
      renderBundleSelected();
      gotoStep(state.step, true);
      setStatus(state.course ? (statusLabel(state.course.status) + ' · Last updated ' + state.course.modified) : 'New draft');
    }).catch(function (err) { SVR.toast(err.message, 'error'); setStatus(''); });
  }

  function statusLabel(s) {
    return { publish: 'Published', draft: 'Draft', pending: 'Pending review', private: 'Private', future: 'Scheduled' }[s] || 'Draft';
  }

  function applyFieldVisibility() {
    qsa('[data-svr-field]', root).forEach(function (node) {
      var key = node.getAttribute('data-svr-field');
      if (state.fields[key] === false) node.style.display = 'none';
    });
  }

  function setThumb(prefix, id, url) {
    setVal(prefix + '-thumb-id', id || 0);
    var img = el(prefix + '-thumb-img');
    if (img) { img.src = url || ''; img.hidden = !url; }
    if (prefix === 'svr-b') {
      var actions = el('svr-b-thumb-actions');
      var hint = el('svr-b-thumb-hint');
      var upload = el('svr-b-thumb-upload');
      if (actions) actions.hidden = !url;
      if (hint) hint.hidden = !!url;
      if (upload) upload.hidden = !!url;
    }
  }

  function populateCourse(c) {
    if (!c) { updatePublishUI(null); return; }
    setVal('svr-b-title', c.title);
    setVal('svr-b-slug', c.slug);
    setEditor('svr-desc', c.content);
    setRadio('svr-vis', c.visibility || 'public');
    setVal('svr-b-password', c.password || '');
    toggleWrap('svr-b-password-wrap', c.visibility === 'password');
    setChecked('svr-b-schedule', !!c.schedule_enabled);
    setVal('svr-b-schedule-at', c.schedule_at || '');
    toggleWrap('svr-b-schedule-wrap', !!c.schedule_enabled);
    setChecked('svr-b-spotlight', !!c.spotlight);
    el('svr-b-updated').textContent = 'Last updated: ' + c.modified;
    setThumb('svr-b', c.thumbnail_id, c.thumbnail_url);
    setVal('svr-b-intro-video', c.intro_video || '');
    toggleWrap('svr-b-intro-wrap', !!c.intro_video);
    setVal('svr-b-level', c.level || 'beginner');
    setChecked('svr-b-public', !!c.public_course);
    setChecked('svr-b-qa', !!c.qa_enabled);
    setRadio('svr-drip', c.drip_mode || 'none');
    setVal('svr-b-drip-days', c.drip_days || 0);
    toggleWrap('svr-b-drip-days-wrap', c.drip_mode === 'days');
    setVal('svr-b-cap', c.enrollment_cap || 0);
    setChecked('svr-b-enroll-period', !!c.enroll_period);
    setVal('svr-b-enroll-start', c.enroll_start || '');
    setVal('svr-b-enroll-end', c.enroll_end || '');
    toggleWrap('svr-b-enroll-dates', !!c.enroll_period);
    setChecked('svr-b-pause', !!c.pause_enrollment);
    setRadio('svr-price-type', c.price_type || 'free');
    setVal('svr-b-purchase-option', c.purchase_option || 'one-time');
    setVal('svr-b-regular', c.regular_price || 0);
    setVal('svr-b-sale', c.sale_price === '' || c.sale_price == null ? '' : c.sale_price);
    toggleWrap('svr-b-prices', c.price_type === 'paid');
    (c.categories || []).forEach(function (id) {
      var box = qs('input[name="svr-cat"][value="' + id + '"]', root);
      if (box) box.checked = true;
    });
    state.tags = (c.tags || []).slice();
    renderTags();
    setVal('svr-b-author', c.author_id);
    state.instructorsSel = (c.instructors || []).map(function (id) {
      var u = state.instructors.filter(function (x) { return x.id === id; })[0];
      return { id: id, name: u ? u.name : ('#' + id) };
    });
    renderPickerSelected('svr-inst-selected', state.instructorsSel, function (i) { state.instructorsSel.splice(i, 1); renderPickerSelected('svr-inst-selected', state.instructorsSel, arguments.callee); });
    setVal('svr-a-outcomes', c.learning_outcomes || '');
    setVal('svr-a-audience', c.target_audience || '');
    setVal('svr-a-dur-h', c.duration_h || 0);
    setVal('svr-a-dur-m', c.duration_m || 0);
    setVal('svr-a-materials', c.materials || '');
    setVal('svr-a-requirements', c.requirements || '');
    setVal('svr-a-classroom', c.classroom_url || '');
    state.cert = c.certificate_template || '';
    qsa('.svr-b__cert', root).forEach(function (b) { b.classList.toggle('is-selected', b.getAttribute('data-cert') === state.cert); });
    state.prereqSel = (c.prerequisites || []).map(function (id) {
      var course = state.courses.filter(function (x) { return x.id === id; })[0];
      return { id: id, name: course ? course.title : ('#' + id) };
    });
    renderPickerSelected('svr-pre-selected', state.prereqSel, function (i) { state.prereqSel.splice(i, 1); renderPickerSelected('svr-pre-selected', state.prereqSel, arguments.callee); });
    state.attachments = (c.attachments || []).slice();
    renderAttachments();
    updatePublishUI(c);
  }

  function populateBundle(c) {
    if (!c) { updatePublishUI(null); return; }
    setVal('svr-b-title', c.title);
    setVal('svr-b-slug', c.slug);
    setEditor('svr-desc', c.content);
    setVal('svr-bundle-price', c.price || 0);
    setThumb('svr-b', c.thumbnail_id, c.thumbnail_url);
    el('svr-b-updated').textContent = 'Last updated: ' + c.modified;
    (c.categories || []).forEach(function (id) {
      var box = qs('input[name="svr-cat"][value="' + id + '"]', root);
      if (box) box.checked = true;
    });
    state.tags = (c.tags || []).slice();
    renderTags();
    state.bundleSel = (c.course_ids || []).slice();
    updatePublishUI(c);
  }

  function updatePublishUI(c) {
    var main = el('svr-publish-main');
    var preview = el('svr-preview');
    if (main) main.textContent = c && c.status === 'publish' ? 'Update' : 'Publish';
    if (preview) {
      if (c && (c.preview_url || c.permalink)) { preview.href = c.status === 'publish' ? c.permalink : c.preview_url; preview.hidden = false; }
      else preview.hidden = true;
    }
  }

  function toggleWrap(id, show) { var n = el(id); if (n) n.hidden = !show; }

  /* ================= Basics: tags / pickers / categories ================= */
  function renderTags() {
    var box = el('svr-tag-box');
    qsa('.svr-b__token', box).forEach(function (t) { t.remove(); });
    var input = el('svr-tag-input');
    state.tags.forEach(function (tag, i) {
      var chip = document.createElement('span');
      chip.className = 'svr-b__token';
      chip.innerHTML = esc(tag) + ' <button type="button" aria-label="Remove">✕</button>';
      chip.querySelector('button').addEventListener('click', function () { state.tags.splice(i, 1); renderTags(); markDirty(); });
      box.insertBefore(chip, input);
    });
  }
  el('svr-tag-input').addEventListener('keydown', function (e) {
    if (e.key === 'Enter' || e.key === ',') {
      e.preventDefault();
      var v = e.target.value.trim().replace(/,$/, '');
      if (v && state.tags.indexOf(v) === -1) { state.tags.push(v); renderTags(); markDirty(); }
      e.target.value = '';
    }
  });

  function renderPickerSelected(containerId, items, onRemove) {
    var box = el(containerId);
    if (!box) return;
    box.innerHTML = '';
    items.forEach(function (item, i) {
      var chip = document.createElement('span');
      chip.className = 'svr-b__token';
      chip.innerHTML = esc(item.name) + ' <button type="button" aria-label="Remove">✕</button>';
      chip.querySelector('button').addEventListener('click', function () { onRemove(i); markDirty(); });
      box.appendChild(chip);
    });
  }

  function bindPicker(searchId, resultsId, source, selected, containerId) {
    var search = el(searchId);
    if (!search) return;
    search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase();
      var box = el(resultsId);
      box.innerHTML = '';
      if (!q) return;
      source().filter(function (item) {
        return item.name.toLowerCase().indexOf(q) !== -1 && !selected().some(function (s) { return s.id === item.id; });
      }).slice(0, 8).forEach(function (item) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = item.name;
        btn.addEventListener('click', function () {
          selected().push(item);
          renderPickerSelected(containerId, selected(), function (i) { selected().splice(i, 1); renderPickerSelected(containerId, selected(), arguments.callee); });
          box.innerHTML = ''; search.value = ''; markDirty();
        });
        box.appendChild(btn);
      });
    });
  }
  bindPicker('svr-inst-search', 'svr-inst-results', function () { return state.instructors; }, function () { return state.instructorsSel; }, 'svr-inst-selected');
  bindPicker('svr-pre-search', 'svr-pre-results', function () { return state.courses.map(function (c) { return { id: c.id, name: c.title }; }); }, function () { return state.prereqSel; }, 'svr-pre-selected');

  el('svr-cat-search').addEventListener('input', function (e) {
    var q = e.target.value.trim().toLowerCase();
    qsa('.svr-b__cat', root).forEach(function (label) {
      label.style.display = !q || label.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none';
    });
  });
  el('svr-cat-add').addEventListener('click', function () {
    var name = val('svr-cat-new').trim();
    if (!name) return;
    SVR.ajax('svr_add_category', { name: name }).then(function (res) {
      var label = document.createElement('label');
      label.className = 'svr-b__cat';
      label.setAttribute('data-name', name.toLowerCase());
      label.innerHTML = '<input type="checkbox" name="svr-cat" value="' + res.term_id + '" checked> ' + esc(name);
      el('svr-cat-tree').appendChild(label);
      setVal('svr-cat-new', '');
      SVR.toast(res.message || 'Category added.');
      markDirty();
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });

  /* ================= Basics toggles ================= */
  qsa('input[name="svr-vis"]', root).forEach(function (r) {
    r.addEventListener('change', function () { toggleWrap('svr-b-password-wrap', radioVal('svr-vis') === 'password'); markDirty(); });
  });
  el('svr-b-schedule').addEventListener('change', function () { toggleWrap('svr-b-schedule-wrap', checked('svr-b-schedule')); markDirty(); });
  qsa('input[name="svr-drip"]', root).forEach(function (r) {
    r.addEventListener('change', function () { toggleWrap('svr-b-drip-days-wrap', radioVal('svr-drip') === 'days'); markDirty(); });
  });
  el('svr-b-enroll-period').addEventListener('change', function () { toggleWrap('svr-b-enroll-dates', checked('svr-b-enroll-period')); markDirty(); });
  qsa('input[name="svr-price-type"]', root).forEach(function (r) {
    r.addEventListener('change', function () { toggleWrap('svr-b-prices', radioVal('svr-price-type') === 'paid'); markDirty(); });
  });
  var introAdd = el('svr-b-intro-add');
  if (introAdd) introAdd.addEventListener('click', function () { toggleWrap('svr-b-intro-wrap', true); el('svr-b-intro-video').focus(); });

  qsa('[data-opt-tab]', root).forEach(function (tab) {
    tab.addEventListener('click', function () {
      qsa('[data-opt-tab]', root).forEach(function (t) { t.classList.toggle('is-active', t === tab); });
      qsa('[data-opt-pane]', root).forEach(function (p) { p.hidden = p.getAttribute('data-opt-pane') !== tab.getAttribute('data-opt-tab'); });
    });
  });

  ['svr-b-thumb-upload', 'svr-b-thumb-replace'].forEach(function (id) {
    var btn = el(id);
    if (btn) btn.addEventListener('click', function () {
      mediaPicker({ title: 'Select featured image', type: 'image' }, function (att) { setThumb('svr-b', att.id, att.url); markDirty(); });
    });
  });
  var thumbRemove = el('svr-b-thumb-remove');
  if (thumbRemove) thumbRemove.addEventListener('click', function () { setThumb('svr-b', 0, ''); markDirty(); });

  qsa('.svr-b__cert', root).forEach(function (btn) {
    btn.addEventListener('click', function () {
      state.cert = btn.getAttribute('data-cert');
      qsa('.svr-b__cert', root).forEach(function (b) { b.classList.toggle('is-selected', b === btn); });
      markDirty();
    });
  });

  function renderAttachments() {
    var box = el('svr-attachments');
    if (!box) return;
    fileRows(box, state.attachments, function (i) { state.attachments.splice(i, 1); renderAttachments(); markDirty(); });
  }
  var attachAdd = el('svr-attach-add');
  if (attachAdd) attachAdd.addEventListener('click', function () {
    mediaPicker({ title: 'Select attachments', multiple: true }, function (atts) {
      atts.forEach(function (a) { state.attachments.push({ id: a.id, title: a.title || a.filename, url: a.url }); });
      renderAttachments(); markDirty();
    });
  });

  root.addEventListener('input', function (e) {
    if (e.target.closest('[data-step-panel="basics"], [data-step-panel="additional"]')) markDirty();
  });

  /* ================= Save / publish ================= */
  function selectedCategories() {
    return qsa('input[name="svr-cat"]:checked', root).map(function (b) { return parseInt(b.value, 10); });
  }

  function collectBasics() {
    if (state.bundle) {
      return {
        bundle_id: state.courseId,
        title: val('svr-b-title'),
        slug: val('svr-b-slug'),
        content: getEditor('svr-desc'),
        price: val('svr-bundle-price'),
        course_ids: JSON.stringify(state.bundleSel),
        thumbnail_id: val('svr-b-thumb-id'),
        categories: JSON.stringify(selectedCategories()),
        tags: JSON.stringify(state.tags),
        status: 'draft'
      };
    }
    return {
      course_id: state.courseId,
      title: val('svr-b-title'),
      slug: val('svr-b-slug'),
      content: getEditor('svr-desc'),
      author_id: val('svr-b-author'),
      visibility: radioVal('svr-vis') || 'public',
      password: val('svr-b-password'),
      schedule_enabled: checked('svr-b-schedule') ? 1 : 0,
      schedule_at: val('svr-b-schedule-at'),
      thumbnail_id: val('svr-b-thumb-id'),
      intro_video: val('svr-b-intro-video'),
      level: val('svr-b-level'),
      public_course: checked('svr-b-public') ? 1 : 0,
      qa_enabled: checked('svr-b-qa') ? 1 : 0,
      drip_mode: radioVal('svr-drip') || 'none',
      drip_days: val('svr-b-drip-days'),
      enrollment_cap: val('svr-b-cap'),
      enroll_period: checked('svr-b-enroll-period') ? 1 : 0,
      enroll_start: val('svr-b-enroll-start'),
      enroll_end: val('svr-b-enroll-end'),
      pause_enrollment: checked('svr-b-pause') ? 1 : 0,
      price_type: radioVal('svr-price-type') || 'free',
      purchase_option: val('svr-b-purchase-option'),
      regular_price: val('svr-b-regular'),
      sale_price: val('svr-b-sale'),
      categories: JSON.stringify(selectedCategories()),
      tags: JSON.stringify(state.tags),
      instructors: JSON.stringify(state.instructorsSel.map(function (i) { return i.id; })),
      learning_outcomes: val('svr-a-outcomes'),
      target_audience: val('svr-a-audience'),
      duration_h: val('svr-a-dur-h'),
      duration_m: val('svr-a-dur-m'),
      materials: val('svr-a-materials'),
      requirements: val('svr-a-requirements'),
      classroom_url: val('svr-a-classroom'),
      spotlight: checked('svr-b-spotlight') ? 1 : 0,
      certificate_template: state.cert,
      prerequisites: JSON.stringify(state.prereqSel.map(function (i) { return i.id; })),
      attachments: JSON.stringify(state.attachments.map(function (a) { return a.id; }))
    };
  }

  function saveBasics() {
    setStatus('Saving…');
    var action = state.bundle ? 'svr_bundle_save' : 'svr_course_save_basics';
    return SVR.ajax(action, collectBasics()).then(function (res) {
      var isNew = !state.courseId;
      state.courseId = res.course_id;
      root.setAttribute('data-course-id', state.courseId);
      if (isNew && window.history && history.replaceState) {
        var url = new URL(window.location.href);
        url.searchParams.set('course_id', state.courseId);
        history.replaceState(null, '', url.toString());
      }
      setVal('svr-b-slug', res.slug);
      state.course = state.course || {};
      state.course.status = res.status;
      state.course.permalink = res.permalink;
      state.course.preview_url = res.preview_url;
      state.course.modified = res.modified;
      updatePublishUI(state.course);
      setStatus(statusLabel(res.status) + ' · Saved ' + res.modified);
      return res;
    });
  }

  function ensureSaved() {
    if (state.courseId) return Promise.resolve();
    return saveBasics();
  }

  el('svr-basics-save').addEventListener('click', function () {
    saveBasics().then(function () { SVR.toast('Saved.'); }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });
  var addSave = el('svr-additional-save');
  if (addSave) addSave.addEventListener('click', function () {
    saveBasics().then(function () { SVR.toast('Saved.'); }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });

  function doPublish(mode) {
    saveBasics().then(function () {
      return SVR.ajax('svr_course_publish', { course_id: state.courseId, mode: mode });
    }).then(function (res) {
      SVR.toast(res.message || 'Saved.');
      if (mode === 'trash') { window.location.href = 'admin.php?page=sv-courses'; return; }
      state.course.status = res.status;
      state.course.permalink = res.permalink;
      state.course.preview_url = res.preview_url;
      updatePublishUI(state.course);
      setStatus(statusLabel(res.status));
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }
  el('svr-publish-main').addEventListener('click', function () { doPublish('publish'); });
  el('svr-publish-toggle').addEventListener('click', function (e) {
    e.stopPropagation();
    var menu = el('svr-publish-menu');
    menu.hidden = !menu.hidden;
  });
  document.addEventListener('click', function () { var m = el('svr-publish-menu'); if (m) m.hidden = true; });
  qsa('[data-publish-mode]', root).forEach(function (btn) {
    btn.addEventListener('click', function () {
      var mode = btn.getAttribute('data-publish-mode');
      if (mode === 'trash') {
        SVR.confirm({ title: 'Move to trash?', body: 'The course will be moved to trash. You can restore it from the Courses list.', confirmText: 'Move to Trash', danger: true }).then(function (ok) { if (ok) doPublish('trash'); });
      } else doPublish(mode);
    });
  });

  /* ================= Steps ================= */
  function gotoStep(step, skipSave) {
    var leaving = state.step;
    state.step = step;
    qsa('.svr-b__step', root).forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-step') === step); });
    qsa('[data-step-panel]', root).forEach(function (p) { p.hidden = p.getAttribute('data-step-panel') !== step; });
    if (step === 'basics') refreshEditor('svr-desc');
    if (!skipSave && leaving === 'basics' && step !== 'basics') {
      saveBasics().catch(function (err) { SVR.toast(err.message, 'error'); });
    }
  }
  qsa('.svr-b__step', root).forEach(function (btn) {
    btn.addEventListener('click', function () { gotoStep(btn.getAttribute('data-step')); });
  });
  qsa('[data-goto-step]', root).forEach(function (btn) {
    btn.addEventListener('click', function () { gotoStep(btn.getAttribute('data-goto-step')); });
  });

  /* ================= Curriculum ================= */
  function curriculumStructure() {
    return state.curriculum.map(function (t) {
      return { id: t.id, title: t.title, summary: t.summary || '', items: t.items.map(function (i) { return { type: i.type, id: i.id }; }) };
    });
  }
  function saveCurriculum() {
    return SVR.ajax('svr_curriculum_save', { course_id: state.courseId, curriculum: JSON.stringify(curriculumStructure()) }).then(function (res) {
      state.curriculum = res.curriculum;
      renderCurriculum();
      return res;
    });
  }

  function itemMeta(item) {
    if (item.type === 'quiz') return (item.questions || 0) + ' questions';
    if (item.type === 'assignment') return (item.points || 0) + ' points';
    if (item.type === 'live') return (item.platform || '') + (item.starts_at ? ' · ' + item.starts_at : '');
    var bits = [];
    if (item.duration) bits.push(item.duration + ' min');
    if (item.preview) bits.push('Preview');
    return bits.join(' · ');
  }

  var dragData = null;

  function renderCurriculum() {
    var wrap = el('svr-curriculum');
    if (!wrap) return;
    wrap.innerHTML = '';
    state.curriculum.forEach(function (topic, ti) {
      var card = document.createElement('div');
      card.className = 'svr-topic';
      card.setAttribute('data-topic-index', ti);
      var collapsed = !!state.expanded[topic.id] === false && state.expanded[topic.id] !== undefined ? true : false;
      collapsed = state.expanded[topic.id] === false;

      var head = document.createElement('div');
      head.className = 'svr-topic__head';
      head.innerHTML =
        '<span class="svr-topic__handle" tabindex="0" draggable="true" title="Drag to reorder (arrow keys work too)">⠿</span>' +
        '<span class="svr-topic__title">' + esc(topic.title || 'Untitled Topic') + '</span>' +
        '<span class="svr-topic__actions">' +
        '<button type="button" class="svr-icon-btn" data-topic-edit title="Edit">✎</button>' +
        '<button type="button" class="svr-icon-btn" data-topic-duplicate title="Duplicate">⧉</button>' +
        '<button type="button" class="svr-icon-btn is-danger" data-topic-delete title="Delete">🗑</button>' +
        '<button type="button" class="svr-icon-btn" data-topic-collapse title="Collapse">' + (collapsed ? '▸' : '▾') + '</button>' +
        '</span>';
      card.appendChild(head);

      var editBox = document.createElement('div');
      editBox.className = 'svr-topic__edit';
      editBox.hidden = true;
      editBox.innerHTML =
        '<input type="text" class="sv-rp__input" data-topic-title value="' + esc(topic.title) + '" placeholder="Topic title">' +
        '<textarea class="sv-rp__input" data-topic-summary rows="2" placeholder="Topic summary">' + esc(topic.summary || '') + '</textarea>' +
        '<div class="svr-topic__edit-actions"><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-topic-cancel>Cancel</button>' +
        '<button type="button" class="sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm" data-topic-ok>Ok</button></div>';
      card.appendChild(editBox);

      var itemsWrap = document.createElement('div');
      itemsWrap.className = 'svr-topic__items';
      itemsWrap.hidden = collapsed;
      topic.items.forEach(function (item, ii) {
        var row = document.createElement('div');
        row.className = 'svr-item';
        row.setAttribute('data-item-index', ii);
        row.innerHTML =
          '<span class="svr-item__handle" tabindex="0" draggable="true" title="Drag to reorder (arrow keys work too)">⠿</span>' +
          '<span class="svr-item__icon">' + (TYPE_ICON[item.type] || '▶') + '</span>' +
          '<span class="svr-item__title">' + esc(item.title) + '</span>' +
          '<span class="svr-item__meta">' + esc(itemMeta(item)) + '</span>' +
          '<span class="svr-item__actions">' +
          '<button type="button" class="svr-icon-btn" data-item-edit title="Edit">✎</button>' +
          '<button type="button" class="svr-icon-btn" data-item-duplicate title="Duplicate">⧉</button>' +
          '<button type="button" class="svr-icon-btn is-danger" data-item-delete title="Delete">🗑</button>' +
          '</span>';
        itemsWrap.appendChild(row);
        bindItemRow(row, topic, ti, ii);
      });
      card.appendChild(itemsWrap);

      var foot = document.createElement('div');
      foot.className = 'svr-topic__foot';
      foot.hidden = collapsed;
      foot.innerHTML =
        '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-add-item="lesson">+ Lesson</button>' +
        '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-add-item="quiz">+ Quiz</button>' +
        '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-add-item="assignment">+ Assignment</button>' +
        '<span class="sv-rp__kebab-wrap"><button type="button" class="svr-icon-btn" data-topic-kebab aria-label="More">⋮</button>' +
        '<span class="sv-rp__kebab-menu" hidden>' +
        '<button type="button" class="sv-rp__kebab-item" data-add-live="meet">Meet live lesson</button>' +
        '<button type="button" class="sv-rp__kebab-item" data-add-live="zoom">Zoom live lesson</button>' +
        '<button type="button" class="sv-rp__kebab-item" data-import-quiz>Import Quiz</button>' +
        '</span></span>';
      card.appendChild(foot);
      wrap.appendChild(card);
      bindTopicCard(card, topic, ti);
    });
  }

  function bindTopicCard(card, topic, ti) {
    var handle = qs('.svr-topic__handle', card);
    handle.addEventListener('dragstart', function (e) {
      dragData = { kind: 'topic', from: ti };
      if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move';
    });
    handle.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowUp' && ti > 0) { e.preventDefault(); moveTopic(ti, ti - 1); }
      if (e.key === 'ArrowDown' && ti < state.curriculum.length - 1) { e.preventDefault(); moveTopic(ti, ti + 1); }
    });
    card.addEventListener('dragover', function (e) {
      if (!dragData) return;
      e.preventDefault();
      card.classList.add('is-drag-over');
    });
    card.addEventListener('dragleave', function () { card.classList.remove('is-drag-over'); });
    card.addEventListener('drop', function (e) {
      e.preventDefault();
      card.classList.remove('is-drag-over');
      if (!dragData) return;
      if (dragData.kind === 'topic') {
        moveTopic(dragData.from, ti);
      } else if (dragData.kind === 'item' && !e.target.closest('.svr-item')) {
        moveItem(dragData.fromTopic, dragData.fromIndex, ti, state.curriculum[ti].items.length);
      }
      dragData = null;
    });

    qs('[data-topic-edit]', card).addEventListener('click', function () { qs('.svr-topic__edit', card).hidden = false; });
    qs('[data-topic-cancel]', card).addEventListener('click', function () { qs('.svr-topic__edit', card).hidden = true; });
    qs('[data-topic-ok]', card).addEventListener('click', function () {
      topic.title = qs('[data-topic-title]', card).value;
      topic.summary = qs('[data-topic-summary]', card).value;
      saveCurriculum().then(function () { SVR.toast('Topic saved.'); }).catch(function (err) { SVR.toast(err.message, 'error'); });
    });
    qs('[data-topic-duplicate]', card).addEventListener('click', function () {
      var copy = JSON.parse(JSON.stringify(topic));
      copy.id = uid();
      copy.title = (copy.title || 'Topic') + ' (Copy)';
      copy.items = [];
      state.curriculum.splice(ti + 1, 0, copy);
      saveCurriculum().then(function () { SVR.toast('Topic duplicated (items are not copied — duplicate items individually).'); }).catch(function (err) { SVR.toast(err.message, 'error'); });
    });
    qs('[data-topic-delete]', card).addEventListener('click', function () {
      SVR.confirm({ title: 'Delete topic?', body: 'The topic and its place in the curriculum will be removed. Lessons, quizzes and assignments inside it stay in the library but leave this course.', confirmText: 'Delete', danger: true }).then(function (ok) {
        if (!ok) return;
        state.curriculum.splice(ti, 1);
        saveCurriculum().then(function () { SVR.toast('Topic deleted.'); }).catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    });
    qs('[data-topic-collapse]', card).addEventListener('click', function () {
      state.expanded[topic.id] = state.expanded[topic.id] === false ? true : false;
      renderCurriculum();
    });

    qsa('[data-add-item]', card).forEach(function (btn) {
      btn.addEventListener('click', function () { addItem(topic, btn.getAttribute('data-add-item')); });
    });
    var kebab = qs('[data-topic-kebab]', card);
    kebab.addEventListener('click', function (e) {
      e.stopPropagation();
      var menu = qs('.sv-rp__kebab-menu', card);
      menu.hidden = !menu.hidden;
    });
    qsa('[data-add-live]', card).forEach(function (btn) {
      btn.addEventListener('click', function () { addItem(topic, 'live', btn.getAttribute('data-add-live')); });
    });
    qs('[data-import-quiz]', card).addEventListener('click', function () {
      state.importTopicId = topic.id;
      el('svr-import-file').click();
    });
  }

  function bindItemRow(row, topic, ti, ii) {
    var item = topic.items[ii];
    var handle = qs('.svr-item__handle', row);
    handle.addEventListener('dragstart', function (e) {
      dragData = { kind: 'item', fromTopic: ti, fromIndex: ii };
      if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move';
    });
    handle.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (ii > 0) moveItem(ti, ii, ti, ii - 1);
        else if (ti > 0) moveItem(ti, ii, ti - 1, state.curriculum[ti - 1].items.length);
      }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (ii < topic.items.length - 1) moveItem(ti, ii, ti, ii + 1);
        else if (ti < state.curriculum.length - 1) moveItem(ti, ii, ti + 1, 0);
      }
    });
    row.addEventListener('dragover', function (e) {
      if (!dragData || dragData.kind !== 'item') return;
      e.preventDefault();
      e.stopPropagation();
      row.classList.add('is-drag-over');
    });
    row.addEventListener('dragleave', function () { row.classList.remove('is-drag-over'); });
    row.addEventListener('drop', function (e) {
      e.preventDefault();
      e.stopPropagation();
      row.classList.remove('is-drag-over');
      if (!dragData || dragData.kind !== 'item') return;
      var rect = row.getBoundingClientRect();
      var after = (e.clientY - rect.top) > rect.height / 2;
      moveItem(dragData.fromTopic, dragData.fromIndex, ti, after ? ii + 1 : ii);
      dragData = null;
    });

    qs('[data-item-edit]', row).addEventListener('click', function () { openItemEditor(item, topic); });
    qs('[data-item-duplicate]', row).addEventListener('click', function () {
      SVR.ajax('svr_item_duplicate', { course_id: state.courseId, item_id: item.id }).then(function (res) {
        state.curriculum = res.curriculum;
        renderCurriculum();
        SVR.toast(res.message || 'Duplicated.');
      }).catch(function (err) { SVR.toast(err.message, 'error'); });
    });
    qs('[data-item-delete]', row).addEventListener('click', function () {
      var warn = item.type === 'quiz'
        ? 'Delete this quiz? All student attempts for it will be deleted too.'
        : item.type === 'assignment'
          ? 'Delete this assignment? All student submissions for it will be deleted too.'
          : 'Delete this item from the course?';
      SVR.confirm({ title: 'Delete ' + TYPE_LABEL[item.type] + '?', body: warn, confirmText: 'Delete', danger: true }).then(function (ok) {
        if (!ok) return;
        SVR.ajax('svr_item_delete', { course_id: state.courseId, item_id: item.id }).then(function (res) {
          state.curriculum = res.curriculum;
          renderCurriculum();
          SVR.toast(res.message || 'Deleted.');
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    });
  }

  function moveTopic(from, to) {
    var topic = state.curriculum.splice(from, 1)[0];
    state.curriculum.splice(to, 0, topic);
    saveCurriculum().then(function () {
      var handle = qs('[data-topic-index="' + to + '"] .svr-topic__handle', root);
      if (handle) handle.focus();
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }
  function moveItem(fromTopic, fromIndex, toTopic, toIndex) {
    var item = state.curriculum[fromTopic].items.splice(fromIndex, 1)[0];
    if (fromTopic === toTopic && fromIndex < toIndex) toIndex--;
    state.curriculum[toTopic].items.splice(toIndex, 0, item);
    saveCurriculum().then(function () {
      var handle = qs('[data-topic-index="' + toTopic + '"] [data-item-index="' + toIndex + '"] .svr-item__handle', root);
      if (handle) handle.focus();
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }

  function addItem(topic, type, platform) {
    ensureSaved().then(function () {
      return SVR.ajax('svr_item_create', { course_id: state.courseId, topic_id: topic.id, type: type, platform: platform || '' });
    }).then(function (res) {
      state.curriculum = res.curriculum;
      renderCurriculum();
      openItemEditor(res.item, topic);
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }

  var addTopicBtn = el('svr-add-topic');
  if (addTopicBtn) addTopicBtn.addEventListener('click', function () {
    ensureSaved().then(function () {
      state.curriculum.push({ id: uid(), title: 'New Topic', summary: '', items: [] });
      return saveCurriculum();
    }).then(function () {
      var editBtn = qs('[data-topic-index="' + (state.curriculum.length - 1) + '"] [data-topic-edit]', root);
      if (editBtn) editBtn.click();
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });
  var expandAll = el('svr-expand-all');
  if (expandAll) expandAll.addEventListener('click', function () {
    state.curriculum.forEach(function (t) { state.expanded[t.id] = true; });
    renderCurriculum();
  });

  el('svr-import-file').addEventListener('change', function (e) {
    var file = e.target.files[0];
    if (!file) return;
    var reader = new FileReader();
    reader.onload = function () {
      ensureSaved().then(function () {
        return SVR.ajax('svr_quiz_import', { course_id: state.courseId, topic_id: state.importTopicId || '', json: String(reader.result || '') });
      }).then(function (res) {
        SVR.toast(res.message || 'Quiz imported.');
        return SVR.ajax('svr_builder_load', { course_id: state.courseId, bundle: 0 });
      }).then(function (data) {
        state.curriculum = data.curriculum || [];
        renderCurriculum();
      }).catch(function (err) { SVR.toast(err.message, 'error'); });
    };
    reader.readAsText(file);
    e.target.value = '';
  });

  /* ================= Item editors ================= */
  function openItemEditor(item, topic) {
    state.editing = { type: item.type, id: item.id, topicId: topic ? topic.id : '', topicTitle: topic ? topic.title : '' };
    SVR.ajax('svr_item_load', { course_id: state.courseId, item_id: item.id, type: item.type }).then(function (res) {
      if (item.type === 'quiz') openQuizEditor(res.item);
      else if (item.type === 'assignment') openAssignmentEditor(res.item);
      else if (item.type === 'live') openLiveEditor(res.item);
      else openLessonEditor(res.item);
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }

  function refreshItemTitle(itemId, title) {
    state.curriculum.forEach(function (t) {
      t.items.forEach(function (i) { if (i.id === itemId) i.title = title; });
    });
    renderCurriculum();
  }

  /* ---- Lesson ---- */
  function openLessonEditor(item) {
    el('svr-lesson-topic').textContent = state.editing.topicTitle || '';
    setVal('svr-l-title', item.title);
    setEditor('svr-lesson-content', item.content);
    setVal('svr-l-video', item.video_url || '');
    setVal('svr-l-dur-h', item.duration_h || 0);
    setVal('svr-l-dur-m', item.duration_m || 0);
    setVal('svr-l-dur-s', item.duration_s || 0);
    setThumb('svr-l', item.thumbnail_id, item.thumbnail_url);
    state.lessonFiles = (item.exercise_files || []).slice();
    renderLessonFiles();
    setChecked('svr-l-preview', !!item.is_preview);
    setVal('svr-l-drip-type', item.drip_type || '');
    setVal('svr-l-drip-days', item.drip_days || 0);
    setVal('svr-l-drip-date', item.drip_date ? item.drip_date.replace(' ', 'T').slice(0, 16) : '');
    syncLessonDrip();
    toggleWrap('svr-l-video-info', !!item.video_url);
    openModal('svr-lesson-modal');
    refreshEditor('svr-lesson-content');
    if (item.video_url) checkVideo(true);
  }
  function syncLessonDrip() {
    var t = val('svr-l-drip-type');
    el('svr-l-drip-days').hidden = t !== 'days';
    el('svr-l-drip-date').hidden = t !== 'date';
  }
  el('svr-l-drip-type').addEventListener('change', syncLessonDrip);
  function renderLessonFiles() {
    fileRows(el('svr-l-files'), state.lessonFiles, function (i) { state.lessonFiles.splice(i, 1); renderLessonFiles(); });
  }
  el('svr-l-files-add').addEventListener('click', function () {
    mediaPicker({ title: 'Select exercise files', multiple: true }, function (atts) {
      atts.forEach(function (a) { state.lessonFiles.push({ id: a.id, title: a.title || a.filename, url: a.url }); });
      renderLessonFiles();
    });
  });
  el('svr-l-thumb-btn').addEventListener('click', function () {
    mediaPicker({ title: 'Select lesson image', type: 'image' }, function (att) { setThumb('svr-l', att.id, att.url); });
  });
  function checkVideo(quiet) {
    var url = val('svr-l-video').trim();
    if (!url) return;
    SVR.ajax('svr_oembed', { url: url }).then(function (res) {
      toggleWrap('svr-l-video-info', true);
      var img = el('svr-l-video-thumb');
      img.src = res.thumb || '';
      img.hidden = !res.thumb;
      el('svr-l-video-source').textContent = 'Source: ' + res.source;
      el('svr-l-video-duration').textContent = res.duration ? ('Duration: ' + Math.floor(res.duration / 60) + 'm ' + (res.duration % 60) + 's') : '';
      if (res.duration && !quiet) {
        setVal('svr-l-dur-h', Math.floor(res.duration / 3600));
        setVal('svr-l-dur-m', Math.floor((res.duration % 3600) / 60));
        setVal('svr-l-dur-s', res.duration % 60);
      }
    }).catch(function (err) { if (!quiet) SVR.toast(err.message, 'error'); });
  }
  el('svr-l-video-check').addEventListener('click', function () { checkVideo(false); });
  el('svr-l-video-thumb-replace').addEventListener('click', function () {
    mediaPicker({ title: 'Select video thumbnail', type: 'image' }, function (att) {
      setThumb('svr-l', att.id, att.url);
      el('svr-l-video-thumb').src = att.url;
      el('svr-l-video-thumb').hidden = false;
    });
  });
  el('svr-lesson-save').addEventListener('click', function () {
    SVR.ajax('svr_lesson_save', {
      course_id: state.courseId,
      lesson_id: state.editing.id,
      title: val('svr-l-title'),
      content: getEditor('svr-lesson-content'),
      video_url: val('svr-l-video'),
      duration_h: val('svr-l-dur-h'), duration_m: val('svr-l-dur-m'), duration_s: val('svr-l-dur-s'),
      thumbnail_id: val('svr-l-thumb-id'),
      exercise_files: JSON.stringify(state.lessonFiles.map(function (f) { return f.id; })),
      is_preview: checked('svr-l-preview') ? 1 : 0,
      drip_type: val('svr-l-drip-type'),
      drip_days: val('svr-l-drip-days'),
      drip_date: val('svr-l-drip-date')
    }).then(function (res) {
      SVR.toast(res.message || 'Lesson saved.');
      refreshItemTitle(state.editing.id, res.item.title);
      closeModal('svr-lesson-modal');
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });

  /* ---- Assignment ---- */
  function openAssignmentEditor(item) {
    setVal('svr-as-title', item.title);
    setEditor('svr-assign-content', item.content);
    state.assignAttachments = (item.attachments || []).slice();
    renderAssignAttachments();
    setVal('svr-as-time-value', item.time_limit_value || 0);
    setVal('svr-as-time-unit', item.time_limit_unit || 'days');
    setChecked('svr-as-deadline-start', !!item.deadline_from_start);
    setVal('svr-as-total', item.total_points || 100);
    setVal('svr-as-minpass', item.min_pass_points || 50);
    setVal('svr-as-file-limit', item.file_limit || 1);
    setVal('svr-as-max-mb', item.max_file_mb || 10);
    setChecked('svr-as-resubmit', !!item.allow_resubmission);
    setVal('svr-as-max-attempts', item.max_attempts || 3);
    toggleWrap('svr-as-attempts-wrap', !!item.allow_resubmission);
    openModal('svr-assignment-modal');
    refreshEditor('svr-assign-content');
  }
  function renderAssignAttachments() {
    fileRows(el('svr-as-attachments'), state.assignAttachments, function (i) { state.assignAttachments.splice(i, 1); renderAssignAttachments(); });
  }
  el('svr-as-attach-add').addEventListener('click', function () {
    mediaPicker({ title: 'Select attachments', multiple: true }, function (atts) {
      atts.forEach(function (a) { state.assignAttachments.push({ id: a.id, title: a.title || a.filename, url: a.url }); });
      renderAssignAttachments();
    });
  });
  el('svr-as-resubmit').addEventListener('change', function () { toggleWrap('svr-as-attempts-wrap', checked('svr-as-resubmit')); });
  el('svr-assignment-save').addEventListener('click', function () {
    SVR.ajax('svr_assignment_save', {
      course_id: state.courseId,
      lesson_id: state.editing.id,
      title: val('svr-as-title'),
      content: getEditor('svr-assign-content'),
      attachments: JSON.stringify(state.assignAttachments.map(function (a) { return a.id; })),
      time_limit_value: val('svr-as-time-value'),
      time_limit_unit: val('svr-as-time-unit'),
      deadline_from_start: checked('svr-as-deadline-start') ? 1 : 0,
      total_points: val('svr-as-total'),
      min_pass_points: val('svr-as-minpass'),
      file_limit: val('svr-as-file-limit'),
      max_file_mb: val('svr-as-max-mb'),
      allow_resubmission: checked('svr-as-resubmit') ? 1 : 0,
      max_attempts: val('svr-as-max-attempts')
    }).then(function (res) {
      SVR.toast(res.message || 'Assignment saved.');
      refreshItemTitle(state.editing.id, res.item.title);
      closeModal('svr-assignment-modal');
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });

  /* ---- Live ---- */
  function openLiveEditor(item) {
    setVal('svr-lv-title', item.title);
    setVal('svr-lv-platform', item.platform || 'meet');
    setVal('svr-lv-starts', item.starts_at || '');
    setVal('svr-lv-duration', item.duration_min || 60);
    setVal('svr-lv-join', item.join_url || '');
    setVal('svr-lv-desc', item.content || '');
    el('svr-lv-note').textContent = '';
    openModal('svr-live-modal');
  }
  el('svr-lv-create-meeting').addEventListener('click', function () {
    SVR.ajax('svr_live_create_meeting', {
      platform: val('svr-lv-platform'),
      title: val('svr-lv-title'),
      starts_at: val('svr-lv-starts'),
      duration: val('svr-lv-duration'),
      description: val('svr-lv-desc'),
      course_id: state.courseId
    }).then(function (res) {
      state.meeting = { id: res.meeting_id || '', start_url: res.start_url || '' };
      if (res.join_url) setVal('svr-lv-join', res.join_url);
      el('svr-lv-note').textContent = res.message || '';
      SVR.toast(res.message || 'Done.', res.manual ? 'error' : 'success');
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });
  el('svr-live-save').addEventListener('click', function () {
    SVR.ajax('svr_live_save', {
      course_id: state.courseId,
      lesson_id: state.editing.id,
      title: val('svr-lv-title'),
      platform: val('svr-lv-platform'),
      starts_at: val('svr-lv-starts'),
      duration_min: val('svr-lv-duration'),
      join_url: val('svr-lv-join'),
      description: val('svr-lv-desc'),
      meeting_id: state.meeting ? state.meeting.id : '',
      start_url: state.meeting ? state.meeting.start_url : ''
    }).then(function (res) {
      SVR.toast(res.message || 'Live lesson saved.');
      refreshItemTitle(state.editing.id, res.item.title);
      closeModal('svr-live-modal');
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });
  function scheduleLive(platform) {
    ensureSaved().then(function () {
      var topic = state.curriculum[0];
      if (!topic) {
        state.curriculum.push({ id: uid(), title: 'Live Classes', summary: '', items: [] });
        return saveCurriculum().then(function () { topic = state.curriculum[0]; return topic; });
      }
      return topic;
    }).then(function (topic) {
      addItem(topic, 'live', platform);
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  }
  var liveZoom = el('svr-live-zoom');
  if (liveZoom) liveZoom.addEventListener('click', function () { scheduleLive('zoom'); });
  var liveMeet = el('svr-live-meet');
  if (liveMeet) liveMeet.addEventListener('click', function () { scheduleLive('meet'); });

  /* ---- Quiz editor ---- */
  function blankQuestion(type) {
    var q = {
      id: uid(), type: type, question: '', description: '', options: [], option_images: [],
      answer: '', answers: [], multiple: 0, accepted: [], blanks: [], pairs: [], items: [],
      points: 1, explanation: '', required: 0, randomize: 0, display_points: 1, char_limit: 0
    };
    if (type === 'mcq' || type === 'image') { q.options = ['', '']; q.option_images = [0, 0]; q.answer = 0; q.answers = [0]; }
    if (type === 'truefalse') { q.answer = true; }
    if (type === 'fillblank') { q.question = 'The capital of France is {blank}.'; q.blanks = [['Paris']]; }
    if (type === 'matching') { q.pairs = [{ left: '', right: '' }, { left: '', right: '' }]; }
    if (type === 'ordering') { q.items = ['', '']; }
    return q;
  }

  function openQuizEditor(item) {
    state.quiz = {
      id: item.id,
      title: item.title,
      questions: JSON.parse(JSON.stringify(item.questions || [])),
      settings: item.settings || {},
      current: 0
    };
    setVal('svr-qz-title', item.title);
    fillQuizSettings(state.quiz.settings);
    if (!state.quiz.questions.length) state.quiz.questions.push(blankQuestion('mcq'));
    renderQuizList();
    renderQuizEditor();
    switchQuizTab('questions');
    openModal('svr-quiz-modal');
  }

  function switchQuizTab(tab) {
    qsa('[data-quiz-tab]', root).forEach(function (t) { t.classList.toggle('is-active', t.getAttribute('data-quiz-tab') === tab); });
    qsa('[data-quiz-pane]', root).forEach(function (p) { p.hidden = p.getAttribute('data-quiz-pane') !== tab; });
  }
  qsa('[data-quiz-tab]', root).forEach(function (tab) {
    tab.addEventListener('click', function () { switchQuizTab(tab.getAttribute('data-quiz-tab')); });
  });

  function renderQuizList() {
    var list = el('svr-qz-list');
    list.innerHTML = '';
    state.quiz.questions.forEach(function (q, i) {
      var li = document.createElement('li');
      li.className = i === state.quiz.current ? 'is-active' : '';
      li.innerHTML = '<span class="svr-qz__num">' + (i + 1) + '</span>' +
        '<span class="svr-qz__type-ic">' + (QTYPE_ICON[q.type] || 'Q') + '</span>' +
        '<span class="svr-qz__qtitle">' + esc(q.question || QTYPE_LABEL[q.type] || 'Question') + '</span>' +
        '<button type="button" class="svr-icon-btn is-danger" data-q-delete title="Delete question">✕</button>';
      li.addEventListener('click', function (e) {
        if (e.target.closest('[data-q-delete]')) return;
        state.quiz.current = i;
        renderQuizList();
        renderQuizEditor();
      });
      li.querySelector('[data-q-delete]').addEventListener('click', function () {
        SVR.confirm({ title: 'Delete question?', body: 'This question will be removed from the quiz.', confirmText: 'Delete', danger: true }).then(function (ok) {
          if (!ok) return;
          state.quiz.questions.splice(i, 1);
          if (!state.quiz.questions.length) state.quiz.questions.push(blankQuestion('mcq'));
          state.quiz.current = Math.max(0, Math.min(state.quiz.current, state.quiz.questions.length - 1));
          renderQuizList();
          renderQuizEditor();
        });
      });
      list.appendChild(li);
    });
  }

  el('svr-qz-add').addEventListener('click', function (e) {
    e.stopPropagation();
    var picker = el('svr-qz-type-picker');
    picker.hidden = !picker.hidden;
  });
  qsa('[data-qtype]', root).forEach(function (btn) {
    btn.addEventListener('click', function () {
      state.quiz.questions.push(blankQuestion(btn.getAttribute('data-qtype')));
      state.quiz.current = state.quiz.questions.length - 1;
      el('svr-qz-type-picker').hidden = true;
      renderQuizList();
      renderQuizEditor();
    });
  });

  function currentQ() { return state.quiz.questions[state.quiz.current]; }

  function renderQuizEditor() {
    var q = currentQ();
    var centre = el('svr-qz-editor');
    var side = el('svr-qz-side');
    if (!q) { centre.innerHTML = ''; side.innerHTML = ''; return; }

    var html = '<input type="text" class="sv-rp__input svr-qz__qtitle-input" data-q-field="question" value="' + esc(q.question) + '" placeholder="Question title…">';
    html += '<label class="svr-b__label">Description</label><textarea class="sv-rp__input" data-q-field="description" rows="2">' + esc(q.description || '') + '</textarea>';
    html += '<div data-q-body></div>';
    html += '<label class="svr-b__label">Answer explanation</label><textarea class="sv-rp__input" data-q-field="explanation" rows="2">' + esc(q.explanation || '') + '</textarea>';
    centre.innerHTML = html;

    qsa('[data-q-field]', centre).forEach(function (field) {
      field.addEventListener('input', function () {
        q[field.getAttribute('data-q-field')] = field.value;
        if (field.getAttribute('data-q-field') === 'question') renderQuizList();
        if (q.type === 'fillblank' && field.getAttribute('data-q-field') === 'question') renderQuizBody();
      });
    });
    renderQuizBody();

    var typeOptions = Object.keys(QTYPE_LABEL).map(function (k) {
      return '<option value="' + k + '"' + (k === q.type ? ' selected' : '') + '>' + QTYPE_LABEL[k] + '</option>';
    }).join('');
    side.innerHTML =
      '<div class="svr-qz__side-field"><label class="svr-b__label">Question Type</label><select class="sv-rp__select" data-q-type>' + typeOptions + '</select></div>' +
      '<div class="svr-qz__side-field"><span class="svr-b__label">Conditions</span>' +
      '<label class="svr-qz__check"><input type="checkbox" data-q-cond="multiple"' + (q.multiple ? ' checked' : '') + '> Multiple Correct</label>' +
      '<label class="svr-qz__check"><input type="checkbox" data-q-cond="required"' + (q.required ? ' checked' : '') + '> Answer Required</label>' +
      '<label class="svr-qz__check"><input type="checkbox" data-q-cond="randomize"' + (q.randomize ? ' checked' : '') + '> Randomize Choice</label></div>' +
      '<div class="svr-qz__side-field"><label class="svr-b__label">Points</label><input type="number" class="sv-rp__input" data-q-points min="1" value="' + (q.points || 1) + '"></div>' +
      '<label class="svr-qz__check"><input type="checkbox" data-q-cond="display_points"' + (q.display_points ? ' checked' : '') + '> Display Points</label>';

    qs('[data-q-type]', side).addEventListener('change', function (e) {
      convertQuestion(q, e.target.value);
      renderQuizList();
      renderQuizEditor();
    });
    qsa('[data-q-cond]', side).forEach(function (box) {
      box.addEventListener('change', function () {
        var key = box.getAttribute('data-q-cond');
        q[key] = box.checked ? 1 : 0;
        if (key === 'multiple') {
          q.answers = q.multiple ? (q.answers && q.answers.length ? q.answers : [q.answer || 0]) : [q.answer || 0];
          if (!q.multiple) q.answer = q.answers[0];
          renderQuizBody();
        }
      });
    });
    qs('[data-q-points]', side).addEventListener('input', function (e) { q.points = Math.max(1, parseInt(e.target.value || '1', 10)); });
  }

  function convertQuestion(q, newType) {
    var old = q.type;
    if (old === newType) return;
    var correctText = '';
    if ((old === 'mcq' || old === 'image') && q.options && q.options[q.answer || 0] != null) correctText = q.options[q.answer || 0];
    q.type = newType;
    if (newType === 'mcq' || newType === 'image') {
      if (!q.options || !q.options.length) {
        q.options = old === 'ordering' ? (q.items || []).slice() : ['', ''];
        q.option_images = q.options.map(function () { return 0; });
      }
      q.answer = Math.min(q.answer || 0, q.options.length - 1);
      q.answers = [q.answer];
      q.multiple = 0;
    } else if (newType === 'truefalse') {
      q.answer = true;
    } else if (newType === 'short') {
      q.answer = correctText || q.answer || '';
      q.accepted = q.accepted || [];
    } else if (newType === 'essay') {
      q.answer = '';
    } else if (newType === 'fillblank') {
      if (q.question.indexOf('{blank}') === -1) q.question = (q.question || 'Fill in the blank:') + ' {blank}';
      syncBlanks(q);
    } else if (newType === 'matching') {
      if (!q.pairs || !q.pairs.length) {
        q.pairs = (q.options && q.options.length ? q.options : ['', '']).map(function (o) { return { left: o, right: '' }; });
      }
    } else if (newType === 'ordering') {
      if (!q.items || !q.items.length) q.items = (q.options && q.options.length ? q.options.slice() : ['', '']);
    }
  }

  function syncBlanks(q) {
    var tokens = (q.question.match(/\{blank\}/g) || []).length;
    q.blanks = q.blanks || [];
    while (q.blanks.length < tokens) q.blanks.push(['']);
    q.blanks = q.blanks.slice(0, tokens);
  }

  function renderQuizBody() {
    var q = currentQ();
    var body = qs('[data-q-body]', el('svr-qz-editor'));
    if (!body) return;
    body.innerHTML = '';

    function optionCard(i) {
      var correct = q.multiple ? (q.answers || []).indexOf(i) !== -1 : (q.answer === i);
      var card = document.createElement('div');
      card.className = 'svr-qz__opt' + (correct ? ' is-correct' : '');
      var imgHtml = '';
      if (q.type === 'image') {
        var imgId = (q.option_images || [])[i] || 0;
        imgHtml = '<button type="button" class="svr-qz__img-btn" data-opt-image>' + (imgId ? '<img class="svr-qz__opt-img" src="" data-opt-img-src="' + imgId + '">' : '🖼 Image') + '</button>';
      }
      card.innerHTML = '<span class="svr-qz__letter">' + String.fromCharCode(65 + i) + '</span>' + imgHtml +
        '<input type="text" data-opt-text value="' + esc(q.options[i] || '') + '" placeholder="Option ' + String.fromCharCode(65 + i) + '">' +
        '<button type="button" class="svr-qz__correct-btn" data-opt-correct title="Mark correct">✓</button>' +
        '<button type="button" class="svr-icon-btn is-danger" data-opt-remove title="Remove option">✕</button>';
      card.querySelector('[data-opt-text]').addEventListener('input', function (e) { q.options[i] = e.target.value; });
      card.querySelector('[data-opt-correct]').addEventListener('click', function () {
        if (q.multiple) {
          q.answers = q.answers || [];
          var pos = q.answers.indexOf(i);
          if (pos === -1) q.answers.push(i); else q.answers.splice(pos, 1);
          q.answers.sort(function (a, b) { return a - b; });
          q.answer = q.answers.length ? q.answers[0] : 0;
        } else {
          q.answer = i;
          q.answers = [i];
        }
        renderQuizBody();
      });
      card.querySelector('[data-opt-remove]').addEventListener('click', function () {
        q.options.splice(i, 1);
        if (q.option_images) q.option_images.splice(i, 1);
        q.answers = (q.answers || []).filter(function (a) { return a !== i; }).map(function (a) { return a > i ? a - 1 : a; });
        if (q.answer > i) q.answer--;
        if (q.answer >= q.options.length) q.answer = Math.max(0, q.options.length - 1);
        renderQuizBody();
      });
      var imgBtn = card.querySelector('[data-opt-image]');
      if (imgBtn) {
        imgBtn.addEventListener('click', function () {
          mediaPicker({ title: 'Select option image', type: 'image' }, function (att) {
            q.option_images = q.option_images || [];
            q.option_images[i] = att.id;
            renderQuizBody();
          });
        });
        var img = card.querySelector('[data-opt-img-src]');
        if (img && window.wp && wp.media) {
          var attachment = wp.media.attachment(parseInt(img.getAttribute('data-opt-img-src'), 10));
          attachment.fetch().then(function () { img.src = attachment.get('url') || ''; });
        }
      }
      return card;
    }

    if (q.type === 'mcq' || q.type === 'image') {
      q.options = q.options || [];
      q.options.forEach(function (_, i) { body.appendChild(optionCard(i)); });
      var add = document.createElement('button');
      add.type = 'button';
      add.className = 'sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm';
      add.textContent = '+ Add Option';
      add.addEventListener('click', function () {
        q.options.push('');
        if (q.option_images) q.option_images.push(0);
        renderQuizBody();
      });
      body.appendChild(add);
    } else if (q.type === 'truefalse') {
      [['True', true], ['False', false]].forEach(function (pair) {
        var card = document.createElement('div');
        card.className = 'svr-qz__opt' + ((!!q.answer) === pair[1] ? ' is-correct' : '');
        card.innerHTML = '<span class="svr-qz__letter">' + pair[0][0] + '</span><input type="text" value="' + pair[0] + '" readonly>' +
          '<button type="button" class="svr-qz__correct-btn" title="Mark correct">✓</button>';
        card.querySelector('.svr-qz__correct-btn').addEventListener('click', function () { q.answer = pair[1]; renderQuizBody(); });
        body.appendChild(card);
      });
    } else if (q.type === 'short') {
      body.innerHTML = '<label class="svr-b__label">Expected answer</label><input type="text" class="sv-rp__input" data-short-answer value="' + esc(q.answer || '') + '">' +
        '<label class="svr-b__label">Also accept (one per row)</label><div data-short-accepted></div>' +
        '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-short-add>+ Add accepted answer</button>';
      qs('[data-short-answer]', body).addEventListener('input', function (e) { q.answer = e.target.value; });
      var accWrap = qs('[data-short-accepted]', body);
      function renderAccepted() {
        accWrap.innerHTML = '';
        (q.accepted || []).forEach(function (acc, i) {
          var row = document.createElement('div');
          row.className = 'svr-qz__row';
          row.innerHTML = '<input type="text" class="sv-rp__input" value="' + esc(acc) + '"><button type="button" class="svr-icon-btn is-danger">✕</button>';
          row.querySelector('input').addEventListener('input', function (e) { q.accepted[i] = e.target.value; });
          row.querySelector('button').addEventListener('click', function () { q.accepted.splice(i, 1); renderAccepted(); });
          accWrap.appendChild(row);
        });
      }
      renderAccepted();
      qs('[data-short-add]', body).addEventListener('click', function () { q.accepted = q.accepted || []; q.accepted.push(''); renderAccepted(); });
    } else if (q.type === 'essay') {
      body.innerHTML = '<label class="svr-b__label">Grading rubric / key points (for AI grading & review)</label>' +
        '<textarea class="sv-rp__input" data-essay-rubric rows="4">' + esc(q.answer || '') + '</textarea>' +
        '<p class="svr-b__hint">Students write a free-text answer. It is AI-graded when AI is available, otherwise it waits for instructor review.</p>';
      qs('[data-essay-rubric]', body).addEventListener('input', function (e) { q.answer = e.target.value; });
    } else if (q.type === 'fillblank') {
      syncBlanks(q);
      body.innerHTML = '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-insert-blank>Insert {blank} in question</button>' +
        '<p class="svr-b__hint">Accepted answers per blank — separate alternatives with commas.</p><div data-blanks></div>';
      qs('[data-insert-blank]', body).addEventListener('click', function () {
        var field = qs('[data-q-field="question"]', el('svr-qz-editor'));
        var pos = field.selectionStart || field.value.length;
        field.value = field.value.slice(0, pos) + ' {blank} ' + field.value.slice(pos);
        q.question = field.value;
        renderQuizList();
        renderQuizBody();
      });
      var blanksWrap = qs('[data-blanks]', body);
      q.blanks.forEach(function (accepted, i) {
        var row = document.createElement('div');
        row.className = 'svr-qz__row';
        row.innerHTML = '<span class="svr-qz__letter">' + (i + 1) + '</span><input type="text" class="sv-rp__input" value="' + esc((accepted || []).join(', ')) + '" placeholder="Accepted answers, comma separated">';
        row.querySelector('input').addEventListener('input', function (e) {
          q.blanks[i] = e.target.value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
        });
        blanksWrap.appendChild(row);
      });
    } else if (q.type === 'matching') {
      q.pairs = q.pairs || [];
      q.pairs.forEach(function (pair, i) {
        var row = document.createElement('div');
        row.className = 'svr-qz__row';
        row.innerHTML = '<input type="text" class="sv-rp__input" data-pair-left value="' + esc(pair.left) + '" placeholder="Left item">' +
          '<span>→</span><input type="text" class="sv-rp__input" data-pair-right value="' + esc(pair.right) + '" placeholder="Matching answer">' +
          '<button type="button" class="svr-icon-btn is-danger" data-pair-remove>✕</button>';
        row.querySelector('[data-pair-left]').addEventListener('input', function (e) { pair.left = e.target.value; });
        row.querySelector('[data-pair-right]').addEventListener('input', function (e) { pair.right = e.target.value; });
        row.querySelector('[data-pair-remove]').addEventListener('click', function () { q.pairs.splice(i, 1); renderQuizBody(); });
        body.appendChild(row);
      });
      var addPair = document.createElement('button');
      addPair.type = 'button';
      addPair.className = 'sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm';
      addPair.textContent = '+ Add Pair';
      addPair.addEventListener('click', function () { q.pairs.push({ left: '', right: '' }); renderQuizBody(); });
      body.appendChild(addPair);
    } else if (q.type === 'ordering') {
      q.items = q.items || [];
      q.items.forEach(function (item, i) {
        var row = document.createElement('div');
        row.className = 'svr-qz__row';
        row.innerHTML = '<span class="svr-qz__letter">' + (i + 1) + '</span><input type="text" class="sv-rp__input" value="' + esc(item) + '">' +
          '<button type="button" class="svr-icon-btn" data-ord-up>↑</button><button type="button" class="svr-icon-btn" data-ord-down>↓</button>' +
          '<button type="button" class="svr-icon-btn is-danger" data-ord-remove>✕</button>';
        row.querySelector('input').addEventListener('input', function (e) { q.items[i] = e.target.value; });
        row.querySelector('[data-ord-up]').addEventListener('click', function () { if (i > 0) { var t = q.items[i - 1]; q.items[i - 1] = q.items[i]; q.items[i] = t; renderQuizBody(); } });
        row.querySelector('[data-ord-down]').addEventListener('click', function () { if (i < q.items.length - 1) { var t = q.items[i + 1]; q.items[i + 1] = q.items[i]; q.items[i] = t; renderQuizBody(); } });
        row.querySelector('[data-ord-remove]').addEventListener('click', function () { q.items.splice(i, 1); renderQuizBody(); });
        body.appendChild(row);
      });
      var addItemBtn = document.createElement('button');
      addItemBtn.type = 'button';
      addItemBtn.className = 'sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm';
      addItemBtn.textContent = '+ Add Item';
      addItemBtn.addEventListener('click', function () { q.items.push(''); renderQuizBody(); });
      body.appendChild(addItemBtn);
      var hint = document.createElement('p');
      hint.className = 'svr-b__hint';
      hint.textContent = 'Items above are in the correct order. Students see them shuffled.';
      body.appendChild(hint);
    }
  }

  function fillQuizSettings(s) {
    s = s || {};
    setVal('svr-qs-time-value', s.time_limit_value || 0);
    setVal('svr-qs-time-unit', s.time_limit_unit || 'minutes');
    setChecked('svr-qs-hide-time', !!s.hide_time);
    setVal('svr-qs-feedback', s.feedback_mode || 'default');
    setVal('svr-qs-attempts', s.attempts_allowed || 0);
    setVal('svr-qs-passing', s.passing_grade || 70);
    setVal('svr-qs-maxq', s.max_questions || 0);
    setChecked('svr-qs-auto-start', !!s.auto_start);
    setVal('svr-qs-layout', s.layout || '');
    setVal('svr-qs-order', s.order || 'sequential');
    setChecked('svr-qs-hide-number', !!s.hide_question_number);
    setVal('svr-qs-short-limit', s.short_char_limit == null ? 200 : s.short_char_limit);
    setVal('svr-qs-essay-limit', s.essay_char_limit == null ? 500 : s.essay_char_limit);
  }
  function collectQuizSettings() {
    return {
      time_limit_value: val('svr-qs-time-value'),
      time_limit_unit: val('svr-qs-time-unit'),
      hide_time: checked('svr-qs-hide-time') ? 1 : 0,
      feedback_mode: val('svr-qs-feedback'),
      attempts_allowed: val('svr-qs-attempts'),
      passing_grade: val('svr-qs-passing'),
      max_questions: val('svr-qs-maxq'),
      auto_start: checked('svr-qs-auto-start') ? 1 : 0,
      layout: val('svr-qs-layout'),
      order: val('svr-qs-order'),
      hide_question_number: checked('svr-qs-hide-number') ? 1 : 0,
      short_char_limit: val('svr-qs-short-limit'),
      essay_char_limit: val('svr-qs-essay-limit')
    };
  }

  el('svr-quiz-save').addEventListener('click', function () {
    state.quiz.title = val('svr-qz-title');
    SVR.ajax('svr_quiz_save', {
      course_id: state.courseId,
      quiz_id: state.quiz.id,
      title: state.quiz.title,
      questions: JSON.stringify(state.quiz.questions),
      settings: JSON.stringify(collectQuizSettings())
    }).then(function (res) {
      state.quiz.questions = res.questions;
      state.quiz.settings = res.settings;
      SVR.toast(res.message || 'Quiz saved.');
      refreshItemTitle(state.quiz.id, res.item.title);
      closeModal('svr-quiz-modal');
    }).catch(function (err) { SVR.toast(err.message, 'error'); });
  });

  /* ================= Bundle ================= */
  function renderBundlePicker() {
    var list = el('svr-bundle-course-list');
    if (!list) return;
    var q = (val('svr-bundle-course-search') || '').toLowerCase();
    list.innerHTML = '';
    state.courses.filter(function (c) { return !q || c.title.toLowerCase().indexOf(q) !== -1; }).forEach(function (c) {
      var label = document.createElement('label');
      label.className = 'svr-b__cat';
      var isSel = state.bundleSel.indexOf(c.id) !== -1;
      label.innerHTML = '<input type="checkbox" value="' + c.id + '"' + (isSel ? ' checked' : '') + '> ' + esc(c.title);
      label.querySelector('input').addEventListener('change', function (e) {
        if (e.target.checked) state.bundleSel.push(c.id);
        else state.bundleSel = state.bundleSel.filter(function (id) { return id !== c.id; });
        renderBundleSelected();
        markDirty();
      });
      list.appendChild(label);
    });
  }
  var bundleSearch = el('svr-bundle-course-search');
  if (bundleSearch) bundleSearch.addEventListener('input', renderBundlePicker);

  function renderBundleSelected() {
    var wrap = el('svr-bundle-selected');
    if (!wrap) return;
    wrap.innerHTML = '';
    if (!state.bundleSel.length) {
      wrap.innerHTML = '<p class="svr-b__hint">No courses selected yet — pick courses in step 1.</p>';
      return;
    }
    state.bundleSel.forEach(function (id, i) {
      var course = state.courses.filter(function (c) { return c.id === id; })[0];
      var row = document.createElement('div');
      row.className = 'svr-bundle-row';
      row.setAttribute('draggable', 'true');
      row.innerHTML = '<span class="svr-item__handle">⠿</span><span class="svr-item__title">' + esc(course ? course.title : ('#' + id)) + '</span>' +
        '<button type="button" class="svr-icon-btn" data-b-up>↑</button><button type="button" class="svr-icon-btn" data-b-down>↓</button>' +
        '<button type="button" class="svr-icon-btn is-danger" data-b-remove>✕</button>';
      row.querySelector('[data-b-up]').addEventListener('click', function () { if (i > 0) { var t = state.bundleSel[i - 1]; state.bundleSel[i - 1] = state.bundleSel[i]; state.bundleSel[i] = t; renderBundleSelected(); renderBundlePicker(); markDirty(); } });
      row.querySelector('[data-b-down]').addEventListener('click', function () { if (i < state.bundleSel.length - 1) { var t = state.bundleSel[i + 1]; state.bundleSel[i + 1] = state.bundleSel[i]; state.bundleSel[i] = t; renderBundleSelected(); renderBundlePicker(); markDirty(); } });
      row.querySelector('[data-b-remove]').addEventListener('click', function () { state.bundleSel.splice(i, 1); renderBundleSelected(); renderBundlePicker(); markDirty(); });
      row.addEventListener('dragstart', function (e) { dragData = { kind: 'bundle', from: i }; if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move'; });
      row.addEventListener('dragover', function (e) { if (dragData && dragData.kind === 'bundle') { e.preventDefault(); row.classList.add('is-drag-over'); } });
      row.addEventListener('dragleave', function () { row.classList.remove('is-drag-over'); });
      row.addEventListener('drop', function (e) {
        e.preventDefault();
        row.classList.remove('is-drag-over');
        if (!dragData || dragData.kind !== 'bundle') return;
        var moved = state.bundleSel.splice(dragData.from, 1)[0];
        state.bundleSel.splice(i, 0, moved);
        dragData = null;
        renderBundleSelected();
        markDirty();
      });
      wrap.appendChild(row);
    });
  }

  /* ================= AI ================= */
  function openAi(context) {
    state.aiContext = context || 'course';
    var topic = context === 'lesson' ? val('svr-l-title') : val('svr-b-title');
    setVal('svr-ai-topic', topic || '');
    el('svr-ai-results').innerHTML = '';
    openModal('svr-ai-panel');
  }
  el('svr-ai-open').addEventListener('click', function () { openAi('course'); });
  el('svr-b-title-ai').addEventListener('click', function () { setVal('svr-ai-mode', 'titles'); openAi('course'); });
  el('svr-l-title-ai').addEventListener('click', function () { setVal('svr-ai-mode', 'titles'); openAi('lesson'); });

  el('svr-ai-generate').addEventListener('click', function () {
    var mode = val('svr-ai-mode');
    var results = el('svr-ai-results');
    results.innerHTML = '<p class="svr-b__hint">Generating…</p>';
    ensureSaved().catch(function () { return null; }).then(function () {
      return SVR.ajax('svr_course_ai', {
        mode: mode,
        topic: val('svr-ai-topic'),
        level: val('svr-ai-level'),
        course_id: state.courseId
      });
    }).then(function (res) {
      results.innerHTML = '';
      if (mode === 'titles') {
        (res.titles || []).forEach(function (title) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'svr-b__cert';
          btn.textContent = title;
          btn.addEventListener('click', function () {
            if (state.aiContext === 'lesson') setVal('svr-l-title', title);
            else { setVal('svr-b-title', title); markDirty(); }
            closeModal('svr-ai-panel');
          });
          results.appendChild(btn);
        });
        if (!results.children.length) results.innerHTML = '<p class="svr-b__hint">No titles returned — try a different topic.</p>';
      } else if (mode === 'description') {
        var p = document.createElement('p');
        p.textContent = res.text || '';
        var apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'sv-rp__btn sv-rp__btn--primary';
        apply.textContent = 'Use this description';
        apply.addEventListener('click', function () {
          setEditor('svr-desc', '<p>' + esc(res.text || '').replace(/\n+/g, '</p><p>') + '</p>');
          markDirty();
          closeModal('svr-ai-panel');
        });
        results.appendChild(p);
        results.appendChild(apply);
      } else if (mode === 'outline') {
        state.curriculum = res.curriculum || state.curriculum;
        renderCurriculum();
        SVR.toast(res.message || 'Outline added.');
        closeModal('svr-ai-panel');
        gotoStep('curriculum', true);
      }
    }).catch(function (err) {
      results.innerHTML = '<p class="svr-b__hint">' + esc(err.message) + '</p>';
    });
  });

  load();
})();
