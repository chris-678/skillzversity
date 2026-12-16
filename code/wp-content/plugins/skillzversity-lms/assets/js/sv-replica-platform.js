/* Skillzversity LMS replica — platform bundle JS (Integrations, Addons, Tools) */
(function () {
  'use strict';
  if (!window.SVR) return;
  var qs = SVR.qs, qsa = SVR.qsa;

  function bindDropzone(zoneId, inputId, nameId, onFile) {
    var zone = document.getElementById(zoneId);
    var input = document.getElementById(inputId);
    var nameEl = document.getElementById(nameId);
    if (!zone || !input) return;
    function picked(file) {
      if (!file) return;
      if (nameEl) nameEl.textContent = file.name;
      onFile(file);
    }
    input.addEventListener('change', function () { picked(input.files[0]); });
    zone.addEventListener('click', function (e) { if (e.target !== input && e.target.tagName !== 'LABEL') input.click(); });
    ['dragover', 'dragenter'].forEach(function (ev) {
      zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-dragover'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-dragover'); });
    });
    zone.addEventListener('drop', function (e) {
      var f = e.dataTransfer && e.dataTransfer.files[0];
      if (f) { input.files = e.dataTransfer.files; picked(f); }
    });
  }

  function showResult(id, msg, ok) {
    var el = document.getElementById(id);
    if (el) el.innerHTML = '<div class="sv-rp__notice sv-rp__notice--' + (ok ? 'success' : 'error') + '"></div>';
    if (el) el.firstChild.textContent = msg;
  }

  document.addEventListener('DOMContentLoaded', function () {
    /* ---- Google Classroom ---- */
    var classroomFile = null;
    var loadBtn = document.getElementById('svr-classroom-load');
    bindDropzone('svr-classroom-dropzone', 'svr-classroom-file', 'svr-classroom-filename', function (f) {
      classroomFile = f;
      if (loadBtn) loadBtn.disabled = false;
    });
    if (loadBtn) {
      loadBtn.addEventListener('click', function () {
        if (!classroomFile) return;
        loadBtn.disabled = true;
        loadBtn.textContent = 'Loading…';
        SVR.ajax('svr_classroom_load', { credentials: classroomFile }).then(function (res) {
          SVR.toast(res.message || 'Connected.', 'success');
          if (res.reload) setTimeout(function () { location.reload(); }, 600);
        }).catch(function (err) {
          showResult('svr-classroom-result', err.message, false);
          SVR.toast(err.message, 'error');
          loadBtn.disabled = false;
          loadBtn.textContent = 'Load Credentials';
        });
      });
    }
    qsa('.svr-classroom-link-save').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var input = qs('.svr-classroom-link[data-course="' + btn.getAttribute('data-course') + '"]');
        SVR.ajax('svr_classroom_link_save', { course_id: btn.getAttribute('data-course'), url: input ? input.value : '' })
          .then(function (res) { SVR.toast(res.message || 'Saved.', 'success'); })
          .catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    });
    var syncBtn = document.getElementById('svr-classroom-sync');
    if (syncBtn) {
      syncBtn.addEventListener('click', function () {
        syncBtn.disabled = true;
        syncBtn.textContent = 'Syncing…';
        SVR.ajax('svr_classroom_sync', {}).then(function (res) {
          var box = document.getElementById('svr-classroom-sync-result');
          if (box) box.innerHTML = res.html || '';
          bindClassroomMap();
          SVR.toast(res.message || 'Sync complete.', 'success');
        }).catch(function (err) {
          showResult('svr-classroom-sync-result', err.message, false);
          SVR.toast(err.message, 'error');
        }).finally(function () {
          syncBtn.disabled = false;
          syncBtn.textContent = 'Sync courses';
        });
      });
    }
    function bindClassroomMap() {
      qsa('.svr-classroom-map-save').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var sel = qs('.svr-classroom-map-course[data-gid="' + btn.getAttribute('data-gid') + '"]');
          SVR.ajax('svr_classroom_map', {
            classroom_id: btn.getAttribute('data-gid'),
            course_id: sel ? sel.value : 0,
            url: sel ? sel.getAttribute('data-url') : ''
          }).then(function (res) {
            SVR.toast(res.message || 'Linked.', 'success');
            if (res.reload) setTimeout(function () { location.reload(); }, 600);
          }).catch(function (err) { SVR.toast(err.message, 'error'); });
        });
      });
    }

    /* ---- Zoom ---- */
    var zoomSave = document.getElementById('svr-zoom-save');
    if (zoomSave) {
      zoomSave.addEventListener('click', function () {
        zoomSave.disabled = true;
        SVR.ajax('svr_zoom_save', {
          account_id: qs('#svr-zoom-account').value,
          client_id: qs('#svr-zoom-client').value,
          client_secret: qs('#svr-zoom-secret').value
        }).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          if (res.reload) setTimeout(function () { location.reload(); }, 600);
        }).catch(function (err) {
          showResult('svr-zoom-result', err.message, false);
          SVR.toast(err.message, 'error');
          zoomSave.disabled = false;
        });
      });
    }
    var zoomTest = document.getElementById('svr-zoom-test');
    if (zoomTest) {
      zoomTest.addEventListener('click', function () {
        SVR.ajax('svr_zoom_test', {}).then(function (res) {
          showResult('svr-zoom-result', res.message || 'Connection works.', true);
          SVR.toast(res.message || 'Connection works.', 'success');
        }).catch(function (err) {
          showResult('svr-zoom-result', err.message, false);
          SVR.toast(err.message, 'error');
        });
      });
    }
    var zoomSettingsSave = document.getElementById('svr-zoom-settings-save');
    if (zoomSettingsSave) {
      zoomSettingsSave.addEventListener('click', function () {
        var params = { auto_recording: qs('#svr-zoom-recording').value };
        qsa('[data-zoom-setting]').forEach(function (t) {
          params[t.getAttribute('data-zoom-setting')] = t.checked ? 1 : 0;
        });
        SVR.ajax('svr_zoom_settings', params).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    }

    /* ---- Google Meet ---- */
    var meetFile = null;
    var meetBtn = document.getElementById('svr-meet-connect');
    bindDropzone('svr-meet-dropzone', 'svr-meet-file', 'svr-meet-filename', function (f) {
      meetFile = f;
      if (meetBtn) meetBtn.disabled = false;
    });
    if (meetBtn) {
      meetBtn.addEventListener('click', function () {
        meetBtn.disabled = true;
        var params = meetFile ? { credentials: meetFile } : {};
        SVR.ajax('svr_meet_save', params).then(function (res) {
          if (res.auth_url) { window.location.href = res.auth_url; return; }
          SVR.toast(res.message || 'Saved.', 'success');
        }).catch(function (err) {
          showResult('svr-meet-result', err.message, false);
          SVR.toast(err.message, 'error');
          meetBtn.disabled = false;
        });
      });
    }
    var copyBtn = document.getElementById('svr-meet-copy');
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        var input = qs('#svr-meet-redirect');
        if (!input) return;
        input.select();
        var done = function () { SVR.toast('Redirect URI copied.', 'success'); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(input.value).then(done).catch(function () { document.execCommand('copy'); done(); });
        } else { document.execCommand('copy'); done(); }
      });
    }
    var meetSettingsSave = document.getElementById('svr-meet-settings-save');
    if (meetSettingsSave) {
      meetSettingsSave.addEventListener('click', function () {
        var params = { default_duration: qs('#svr-meet-duration').value };
        qsa('[data-meet-setting]').forEach(function (t) {
          params[t.getAttribute('data-meet-setting')] = t.checked ? 1 : 0;
        });
        SVR.ajax('svr_meet_settings', params).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    }

    /* ---- FAQ accordions ---- */
    qsa('[data-svr-accordion]').forEach(function (head) {
      function toggle() {
        var body = head.nextElementSibling;
        var open = head.getAttribute('aria-expanded') === 'true';
        head.setAttribute('aria-expanded', open ? 'false' : 'true');
        if (body) body.hidden = open;
      }
      head.addEventListener('click', toggle);
      head.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    });

    /* ---- Addons ---- */
    var search = document.getElementById('svr-addon-search');
    if (search) {
      search.addEventListener('input', function () {
        var q = search.value.trim().toLowerCase();
        var visible = 0;
        qsa('[data-addon-card]').forEach(function (card) {
          var show = !q || card.getAttribute('data-name').indexOf(q) !== -1;
          card.style.display = show ? '' : 'none';
          if (show) visible++;
        });
        var none = document.getElementById('svr-addon-noresults');
        if (none) none.hidden = visible > 0;
      });
    }
    qsa('.svr-addon-toggle').forEach(function (toggle) {
      toggle.addEventListener('change', function () {
        var key = toggle.getAttribute('data-addon');
        var enabled = toggle.checked ? 1 : 0;
        toggle.disabled = true;
        SVR.ajax('svr_addon_toggle', { addon: key, enabled: enabled }).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          var card = toggle.closest('[data-addon-card]');
          var state = card ? qs('.svr-addon-state', card) : null;
          if (state) state.textContent = enabled ? 'Active' : 'Inactive';
          toggle.disabled = false;
          setTimeout(function () { location.reload(); }, 700);
        }).catch(function (err) {
          toggle.checked = !enabled;
          toggle.disabled = false;
          SVR.toast(err.message, 'error');
        });
      });
    });

    /* ---- Tools: import dropzone ---- */
    var importBtn = document.getElementById('svr-import-submit');
    bindDropzone('svr-import-dropzone', 'svr-import-file', 'svr-import-filename', function () {
      if (importBtn) importBtn.disabled = false;
    });

    /* ---- Tools: pages ---- */
    var pagesSave = document.getElementById('svr-pages-save');
    if (pagesSave) {
      pagesSave.addEventListener('click', function () {
        var assignments = {};
        qsa('.svr-page-assign').forEach(function (sel) {
          assignments[sel.getAttribute('data-key')] = sel.value;
        });
        // SVR.ajax flattens arrays; send as JSON-ish pairs via individual params.
        var params = {};
        Object.keys(assignments).forEach(function (k) { params['assignments[' + k + ']'] = assignments[k]; });
        SVR.ajax('svr_pages_save', params).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          if (res.reload) setTimeout(function () { location.reload(); }, 600);
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      });
    }
    qsa('.svr-page-create').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var mode = btn.getAttribute('data-mode');
        var run = function () {
          SVR.ajax('svr_page_create', { key: btn.getAttribute('data-key'), mode: mode }).then(function (res) {
            SVR.toast(res.message || 'Done.', 'success');
            if (res.reload) setTimeout(function () { location.reload(); }, 600);
          }).catch(function (err) { SVR.toast(err.message, 'error'); });
        };
        if (mode === 'regenerate') {
          SVR.confirm({ body: 'Regenerate this page? Its content will be replaced with the LMS shortcode.', danger: true }).then(function (ok) { if (ok) run(); });
        } else { run(); }
      });
    });

    /* ---- Tools: REST API keys ---- */
    var genBtn = document.getElementById('svr-api-generate');
    if (genBtn) {
      genBtn.addEventListener('click', function () {
        var perm = qs('input[name="svr-api-permission"]:checked');
        genBtn.disabled = true;
        SVR.ajax('svr_api_key_generate', {
          user_id: qs('#svr-api-user').value,
          label: qs('#svr-api-label').value,
          permission: perm ? perm.value : 'read'
        }).then(function (res) {
          var box = document.getElementById('svr-api-generated');
          box.hidden = false;
          box.innerHTML = '';
          var p = document.createElement('p');
          p.textContent = res.message || 'Copy your secret now — it is shown only once.';
          box.appendChild(p);
          [['API Key', res.api_key], ['API Secret', res.secret]].forEach(function (pair) {
            var label = document.createElement('strong');
            label.textContent = pair[0];
            box.appendChild(label);
            var code = document.createElement('code');
            code.textContent = pair[1];
            box.appendChild(code);
            var copy = document.createElement('button');
            copy.type = 'button';
            copy.className = 'sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm';
            copy.textContent = 'Copy ' + pair[0];
            copy.addEventListener('click', function () {
              if (navigator.clipboard) navigator.clipboard.writeText(pair[1]).then(function () { SVR.toast('Copied.', 'success'); });
            });
            box.appendChild(copy);
          });
          var done = document.createElement('button');
          done.type = 'button';
          done.className = 'sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm';
          done.textContent = 'Done';
          done.addEventListener('click', function () { location.reload(); });
          box.appendChild(done);
          genBtn.disabled = false;
        }).catch(function (err) {
          SVR.toast(err.message, 'error');
          genBtn.disabled = false;
        });
      });
    }
  });
})();
