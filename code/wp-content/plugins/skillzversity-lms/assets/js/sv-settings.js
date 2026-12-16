/* Skillzversity LMS settings — tabs, dirty save, search, specials. No jQuery. */
(function () {
  'use strict';
  var app = document.getElementById('sv-settings-app');
  if (!app) return;
  var form = document.getElementById('sv-set-form');
  var saveBtn = document.getElementById('sv-set-save');
  var toast = document.getElementById('sv-set-toast');
  var cfg = window.SVSettings || {};

  function showToast(msg, isError) {
    toast.textContent = msg;
    toast.classList.toggle('is-error', !!isError);
    toast.hidden = false;
    clearTimeout(showToast._t);
    showToast._t = setTimeout(function () { toast.hidden = true; }, 4200);
  }

  // ---- Tabs ----
  var navItems = app.querySelectorAll('[data-tab]');
  var panels = app.querySelectorAll('[data-tab-panel]');
  function activateTab(slug) {
    navItems.forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-tab') === slug); });
    panels.forEach(function (p) {
      var on = p.getAttribute('data-tab-panel') === slug;
      p.classList.toggle('is-active', on);
      p.hidden = !on;
    });
    try {
      var url = new URL(window.location.href);
      url.searchParams.set('tab', slug);
      history.replaceState(null, '', url.toString());
    } catch (e) {}
  }
  navItems.forEach(function (b) {
    b.addEventListener('click', function () { activateTab(b.getAttribute('data-tab')); });
  });

  // Certificate inner tabs.
  app.querySelectorAll('[data-inner-tab]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var key = btn.getAttribute('data-inner-tab');
      app.querySelectorAll('[data-inner-tab]').forEach(function (b) { b.classList.toggle('is-active', b === btn); });
      app.querySelectorAll('[data-inner-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-inner-panel') !== key; });
    });
  });

  // ---- Dirty tracking ----
  function serialize() {
    var fd = new FormData(form);
    var parts = [];
    fd.forEach(function (v, k) { parts.push(k + '=' + v); });
    return parts.sort().join('&');
  }
  var initial = serialize();
  function refreshDirty() {
    saveBtn.disabled = serialize() === initial;
  }
  form.addEventListener('input', refreshDirty);
  form.addEventListener('change', refreshDirty);
  window.addEventListener('beforeunload', function (e) {
    if (serialize() !== initial) {
      e.preventDefault();
      e.returnValue = cfg.i18n ? cfg.i18n.unsaved : '';
    }
  });

  // ---- Save ----
  saveBtn.addEventListener('click', function () {
    if (saveBtn.disabled) return;
    saveBtn.disabled = true;
    var label = saveBtn.textContent;
    saveBtn.textContent = cfg.i18n ? cfg.i18n.saving : 'Saving…';
    var fd = new FormData(form);
    fd.append('action', 'sv_settings_save');
    fd.append('nonce', cfg.nonce || '');
    fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res && res.success) {
          initial = serialize();
          showToast(cfg.i18n ? cfg.i18n.saved : 'Settings saved.');
          document.dispatchEvent(new CustomEvent('sv-settings-saved'));
        } else {
          showToast((res && res.data && res.data.message) || (cfg.i18n ? cfg.i18n.saveFailed : 'Save failed.'), true);
        }
      })
      .catch(function () { showToast(cfg.i18n ? cfg.i18n.saveFailed : 'Save failed.', true); })
      .finally(function () {
        saveBtn.textContent = label;
        refreshDirty();
      });
  });

  // ---- Reset tab ----
  app.querySelectorAll('[data-reset-tab]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!window.confirm(cfg.i18n ? cfg.i18n.resetConfirm : 'Reset this tab?')) return;
      var fd = new FormData();
      fd.append('action', 'sv_settings_reset');
      fd.append('nonce', cfg.nonce || '');
      fd.append('tab', btn.getAttribute('data-reset-tab'));
      fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success) {
            showToast(cfg.i18n ? cfg.i18n.resetDone : 'Reset.');
            window.setTimeout(function () { window.location.reload(); }, 500);
          } else {
            showToast(cfg.i18n ? cfg.i18n.saveFailed : 'Failed.', true);
          }
        })
        .catch(function () { showToast(cfg.i18n ? cfg.i18n.saveFailed : 'Failed.', true); });
    });
  });

  // ---- Search ----
  var searchInput = document.getElementById('sv-set-search');
  var resultsBox = document.getElementById('sv-set-search-results');
  var rows = Array.prototype.slice.call(app.querySelectorAll('[data-search]'));
  var tabLabels = {};
  navItems.forEach(function (b) { tabLabels[b.getAttribute('data-tab')] = b.textContent.trim(); });
  function runSearch(q) {
    q = q.trim().toLowerCase();
    if (!q) { resultsBox.hidden = true; return; }
    var matches = rows.filter(function (r) { return r.getAttribute('data-search').indexOf(q) !== -1; }).slice(0, 12);
    if (!matches.length) {
      resultsBox.innerHTML = '<button type="button" disabled>' + (cfg.i18n ? cfg.i18n.noResults : 'No results') + '</button>';
      resultsBox.hidden = false;
      return;
    }
    resultsBox.innerHTML = '';
    matches.forEach(function (r) {
      var labelEl = r.querySelector('.sv-set__label-text');
      var btn = document.createElement('button');
      btn.type = 'button';
      var name = document.createElement('span');
      name.textContent = labelEl ? labelEl.textContent : r.getAttribute('data-field');
      var tab = document.createElement('small');
      tab.textContent = tabLabels[r.getAttribute('data-tab')] || '';
      btn.appendChild(name);
      btn.appendChild(tab);
      btn.addEventListener('click', function () {
        resultsBox.hidden = true;
        activateTab(r.getAttribute('data-tab'));
        rows.forEach(function (x) { x.classList.remove('is-highlight'); });
        r.classList.add('is-highlight');
        r.scrollIntoView({ behavior: 'smooth', block: 'center' });
        var focusable = r.querySelector('input,select,textarea,button');
        if (focusable) focusable.focus({ preventScroll: true });
      });
      resultsBox.appendChild(btn);
    });
    resultsBox.hidden = false;
  }
  searchInput.addEventListener('input', function () { runSearch(searchInput.value); });
  document.addEventListener('click', function (e) {
    if (!resultsBox.contains(e.target) && e.target !== searchInput) resultsBox.hidden = true;
  });
  document.addEventListener('keydown', function (e) {
    if (e.altKey && (e.key === 's' || e.key === 'S')) {
      e.preventDefault();
      searchInput.focus();
      searchInput.select();
    }
  });

  // ---- Linked commissions ----
  app.querySelectorAll('[data-linked]').forEach(function (input) {
    input.addEventListener('input', function () {
      var other = app.querySelector('[data-setting="' + input.getAttribute('data-linked') + '"]');
      var v = parseFloat(input.value);
      if (other && !isNaN(v)) other.value = Math.max(0, Math.min(100, 100 - v));
    });
  });

  // ---- Colors: well <-> hex + presets ----
  app.querySelectorAll('[data-color-well]').forEach(function (well) {
    var hex = app.querySelector('[data-color-hex="' + well.getAttribute('data-color-well') + '"]');
    well.addEventListener('input', function () { if (hex) { hex.value = well.value.toUpperCase(); refreshDirty(); } });
    if (hex) hex.addEventListener('input', function () {
      if (/^#[0-9a-fA-F]{6}$/.test(hex.value)) well.value = hex.value;
    });
  });
  app.querySelectorAll('[data-preset-colors]').forEach(function (radio) {
    radio.addEventListener('change', function () {
      if (!radio.checked) return;
      app.querySelectorAll('.sv-set__preset').forEach(function (p) { p.classList.toggle('is-active', p.contains(radio)); });
      try {
        var colors = JSON.parse(radio.getAttribute('data-preset-colors'));
        Object.keys(colors).forEach(function (key) {
          var hex = app.querySelector('[data-color-hex="' + key + '"]');
          var well = app.querySelector('[data-color-well="' + key + '"]');
          if (hex) hex.value = colors[key];
          if (well) well.value = colors[key];
        });
      } catch (e) {}
      refreshDirty();
    });
  });
  var moreBtn = document.getElementById('sv-set-show-more-colors');
  if (moreBtn) {
    moreBtn.addEventListener('click', function () {
      app.querySelectorAll('[data-more-color]').forEach(function (r) { r.hidden = false; });
      moreBtn.closest('.sv-set__more-row').hidden = true;
    });
  }

  // ---- Visual radios ----
  app.querySelectorAll('[data-visual-radio]').forEach(function (group) {
    group.querySelectorAll('input[type=radio]').forEach(function (r) {
      r.addEventListener('change', function () {
        group.querySelectorAll('.sv-set__visual').forEach(function (v) { v.classList.toggle('is-active', v.contains(r)); });
      });
    });
  });

  // ---- Page features: drag + buttons + eye ----
  app.querySelectorAll('[data-features]').forEach(function (list) {
    function renumber() {
      list.querySelectorAll('[data-feature]').forEach(function (row, i) {
        var k = row.querySelector('[data-feature-key]');
        var v = row.querySelector('[data-feature-visible]');
        var base = 'settings[' + list.getAttribute('data-features') + '][' + i + ']';
        if (k) k.name = base + '[key]';
        if (v) v.name = base + '[visible]';
      });
      refreshDirty();
    }
    list.addEventListener('click', function (e) {
      var row = e.target.closest('[data-feature]');
      if (!row) return;
      if (e.target.closest('[data-feature-eye]')) {
        var eye = e.target.closest('[data-feature-eye]');
        var vis = row.querySelector('[data-feature-visible]');
        var on = vis.value === '1';
        vis.value = on ? '0' : '1';
        eye.classList.toggle('is-off', on);
        eye.setAttribute('aria-pressed', on ? 'false' : 'true');
        refreshDirty();
      } else if (e.target.closest('[data-feature-up]')) {
        var prev = row.previousElementSibling;
        if (prev) { list.insertBefore(row, prev); renumber(); }
      } else if (e.target.closest('[data-feature-down]')) {
        var next = row.nextElementSibling;
        if (next) { list.insertBefore(next, row); renumber(); }
      }
    });
    var dragEl = null;
    list.addEventListener('dragstart', function (e) {
      dragEl = e.target.closest('[data-feature]');
      if (dragEl) dragEl.classList.add('is-dragging');
    });
    list.addEventListener('dragend', function () {
      if (dragEl) dragEl.classList.remove('is-dragging');
      dragEl = null;
      renumber();
    });
    list.addEventListener('dragover', function (e) {
      e.preventDefault();
      var over = e.target.closest('[data-feature]');
      if (!over || !dragEl || over === dragEl) return;
      var rect = over.getBoundingClientRect();
      var after = (e.clientY - rect.top) > rect.height / 2;
      list.insertBefore(dragEl, after ? over.nextSibling : over);
    });
  });

  // ---- Grade scale add/remove ----
  app.querySelectorAll('[data-grade-scale]').forEach(function (wrap) {
    var tbody = wrap.querySelector('[data-scale-rows]');
    var key = wrap.getAttribute('data-grade-scale');
    function renumber() {
      tbody.querySelectorAll('[data-scale-row]').forEach(function (row, i) {
        row.querySelectorAll('input').forEach(function (input) {
          input.name = input.name.replace(/\[\d+\]/, '[' + i + ']');
        });
      });
      refreshDirty();
    }
    wrap.querySelector('[data-scale-add]').addEventListener('click', function () {
      var i = tbody.querySelectorAll('[data-scale-row]').length;
      var tr = document.createElement('tr');
      tr.setAttribute('data-scale-row', '');
      tr.innerHTML = '<td><input type="text" name="settings[' + key + '][' + i + '][grade]" maxlength="3" data-setting="' + key + '"></td>' +
        '<td><input type="number" name="settings[' + key + '][' + i + '][min]" value="0" min="0" max="100" data-setting="' + key + '"></td>' +
        '<td><input type="number" name="settings[' + key + '][' + i + '][max]" value="100" min="0" max="100" data-setting="' + key + '"></td>' +
        '<td><button type="button" class="sv-set__mini sv-set__danger" data-scale-remove aria-label="Remove row">×</button></td>';
      tbody.appendChild(tr);
      renumber();
    });
    tbody.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-scale-remove]');
      if (btn) { btn.closest('[data-scale-row]').remove(); renumber(); }
    });
  });

  // ---- Media picker ----
  app.querySelectorAll('[data-media-pick]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var key = btn.getAttribute('data-media-pick');
      var frame = wp.media({ title: 'Select image', multiple: false, library: { type: 'image' } });
      frame.on('select', function () {
        var att = frame.state().get('selection').first().toJSON();
        var input = app.querySelector('[data-setting="' + key + '"]');
        var preview = app.querySelector('[data-media-preview="' + key + '"]');
        var clear = app.querySelector('[data-media-clear="' + key + '"]');
        if (input) input.value = att.id;
        if (preview) preview.innerHTML = '<img src="' + (att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url) + '" alt="">';
        if (clear) clear.hidden = false;
        refreshDirty();
      });
      frame.open();
    });
  });
  app.querySelectorAll('[data-media-clear]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var key = btn.getAttribute('data-media-clear');
      var input = app.querySelector('[data-setting="' + key + '"]');
      var preview = app.querySelector('[data-media-preview="' + key + '"]');
      if (input) input.value = '0';
      if (preview) preview.innerHTML = '<span class="sv-set__media-empty">No image</span>';
      btn.hidden = true;
      refreshDirty();
    });
  });

  // ---- Copy buttons (webhooks etc.) ----
  app.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-copy]');
    if (!btn) return;
    var target = document.querySelector(btn.getAttribute('data-copy'));
    if (!target) return;
    var text = target.textContent.trim();
    if (navigator.clipboard) {
      navigator.clipboard.writeText(text).then(function () { showToast(cfg.i18n ? cfg.i18n.copied : 'Copied'); });
    }
  });

  // ---- Gateway accordions ----
  app.addEventListener('click', function (e) {
    var head = e.target.closest('[data-gateway-toggle]');
    if (!head) return;
    var body = head.closest('.sv-set__gateway').querySelector('.sv-set__gateway-body');
    if (body) body.hidden = !body.hidden;
  });

  // Expose helpers for commerce/cert modules.
  window.SVSet = { toast: showToast, refreshDirty: refreshDirty, activateTab: activateTab };
})();
