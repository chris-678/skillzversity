/* Skillzversity LMS replica — Reports bundle JS (segments 13–16) */
(function () {
  'use strict';
  var SVR = window.SVR;
  if (!SVR) return;
  var qs = SVR.qs, qsa = SVR.qsa;

  document.addEventListener('DOMContentLoaded', function () {

    /* ---- Date-range picker: preset submits, custom reveals dates ---- */
    qsa('[data-svr-range-form]').forEach(function (form) {
      var select = qs('[data-svr-range-select]', form);
      var custom = qs('[data-svr-range-custom]', form);
      if (!select) return;
      select.addEventListener('change', function () {
        if (select.value === 'custom') {
          if (custom) custom.hidden = false;
        } else {
          form.submit();
        }
      });
    });

    /* ---- Report charts: metric toggles via AJAX ---- */
    qsa('[data-svr-chart]').forEach(function (card) {
      var body = qs('[data-svr-chart-body]', card);
      var totalEl = qs('[data-svr-chart-total]', card);
      qsa('[data-svr-metric]', card).forEach(function (btn) {
        btn.addEventListener('click', function () {
          qsa('[data-svr-metric]', card).forEach(function (b) { b.classList.remove('is-active'); });
          btn.classList.add('is-active');
          btn.disabled = true;
          SVR.ajax('svr_report_series', {
            metric: btn.getAttribute('data-svr-metric'),
            course_id: card.getAttribute('data-course-id') || '',
            range: card.getAttribute('data-range') || '30',
            from: card.getAttribute('data-from') || '',
            to: card.getAttribute('data-to') || ''
          }).then(function (res) {
            if (body && res.html) body.innerHTML = res.html;
            if (totalEl && res.total) totalEl.textContent = res.total;
          }).catch(function (err) {
            SVR.toast(err.message, 'error');
          }).finally(function () { btn.disabled = false; });
        });
      });
    });

    /* ---- Student detail: toggle item completion ---- */
    qsa('[data-svr-toggle-item]').forEach(function (box) {
      box.addEventListener('change', function () {
        var courseId = box.getAttribute('data-course-id');
        box.disabled = true;
        SVR.ajax('svr_student_toggle_item', {
          student_id: box.getAttribute('data-student-id'),
          course_id: courseId,
          item_id: box.getAttribute('data-item-id'),
          completed: box.checked ? '1' : '0'
        }).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          var row = qs('[data-svr-student-course="' + courseId + '"]');
          if (row) {
            var bar = qs('[data-svr-progress-bar]', row);
            var text = qs('[data-svr-progress-text]', row);
            if (bar) bar.style.width = (res.percent || 0) + '%';
            if (text) text.textContent = (res.percent || 0) + '%';
            if (res.counts) {
              Object.keys(res.counts).forEach(function (key) {
                var cell = qs('[data-svr-count="' + key + '"]', row);
                if (cell) cell.textContent = res.counts[key];
              });
            }
          }
        }).catch(function (err) {
          box.checked = !box.checked;
          SVR.toast(err.message, 'error');
        }).finally(function () { box.disabled = false; });
      });
    });

    /* ---- Grade settings: band modal ---- */
    var bandModal = qs('#svr-band-modal');
    if (bandModal) {
      var bandSave = qs('#svr-band-save');
      var bandError = qs('#svr-band-error');
      var setBandError = function (msg) {
        if (bandError) { bandError.textContent = msg || ''; bandError.hidden = !msg; }
      };
      qsa('[data-svr-band-add]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          qs('#svr-band-index').value = '';
          qs('#svr-band-grade').value = '';
          qs('#svr-band-min').value = '';
          qs('#svr-band-max').value = '';
          qs('#svr-band-point').value = '';
          qs('#svr-band-title').textContent = 'Add New Grade';
          bandSave.textContent = 'Add Grade';
          setBandError('');
        });
      });
      qsa('[data-svr-band-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          qs('#svr-band-index').value = btn.getAttribute('data-index');
          qs('#svr-band-grade').value = btn.getAttribute('data-grade');
          qs('#svr-band-min').value = btn.getAttribute('data-min');
          qs('#svr-band-max').value = btn.getAttribute('data-max');
          qs('#svr-band-point').value = btn.getAttribute('data-point');
          qs('#svr-band-title').textContent = 'Edit Grade';
          bandSave.textContent = 'Save Grade';
          setBandError('');
          SVR.openModal('svr-band-modal');
        });
      });
      bandSave.addEventListener('click', function () {
        bandSave.disabled = true;
        SVR.ajax('svr_grade_band_save', {
          index: qs('#svr-band-index').value,
          grade: qs('#svr-band-grade').value,
          min: qs('#svr-band-min').value,
          max: qs('#svr-band-max').value,
          point: qs('#svr-band-point').value
        }).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          window.location.reload();
        }).catch(function (err) {
          setBandError(err.message);
        }).finally(function () { bandSave.disabled = false; });
      });
    }

    /* ---- Instructors: add/edit modal ---- */
    var instModal = qs('#svr-instructor-modal');
    if (instModal) {
      var instSave = qs('#svr-inst-save');
      var instError = qs('#svr-inst-error');
      var setInstError = function (msg) {
        if (instError) { instError.textContent = msg || ''; instError.hidden = !msg; }
      };
      var clearFieldErrors = function () {
        qsa('.svr-field-error', instModal).forEach(function (el) { el.classList.remove('svr-field-error'); });
        qsa('.svr-field-error-msg', instModal).forEach(function (el) { el.remove(); });
      };
      var showFieldErrors = function (errors) {
        clearFieldErrors();
        Object.keys(errors || {}).forEach(function (field) {
          var input = qs('[data-field="' + field + '"]', instModal);
          if (!input) return;
          input.classList.add('svr-field-error');
          var msg = document.createElement('span');
          msg.className = 'svr-field-error-msg';
          msg.textContent = errors[field];
          input.parentNode.appendChild(msg);
        });
      };
      var setBio = function (html) {
        var ta = qs('#svr-inst-bio');
        if (ta) ta.value = html || '';
        if (window.tinymce && tinymce.get('svr-inst-bio')) {
          tinymce.get('svr-inst-bio').setContent(html || '');
        }
      };
      var getBio = function () {
        if (window.tinymce && tinymce.get('svr-inst-bio')) {
          return tinymce.get('svr-inst-bio').getContent();
        }
        var ta = qs('#svr-inst-bio');
        return ta ? ta.value : '';
      };
      var setMedia = function (kind, id, url) {
        var idEl = qs('#svr-inst-' + kind + '-id');
        var urlEl = qs('#svr-inst-' + kind + '-url');
        var preview = qs('#svr-inst-' + kind + '-preview');
        if (idEl) idEl.value = id || '';
        if (urlEl) urlEl.value = url || '';
        if (preview) {
          if (url) { preview.src = url; preview.hidden = false; }
          else { preview.removeAttribute('src'); preview.hidden = true; }
        }
      };
      var resetForm = function (creating) {
        clearFieldErrors();
        setInstError('');
        qs('#svr-inst-id').value = '';
        ['first-name', 'last-name', 'username', 'email', 'phone', 'job-title', 'password', 'password-confirm'].forEach(function (k) {
          var el = qs('#svr-inst-' + k);
          if (el) el.value = '';
        });
        qs('#svr-inst-commission-type').value = 'default';
        qs('#svr-inst-commission-value').value = '';
        qs('#svr-inst-status').value = 'approved';
        qs('#svr-inst-send-email').checked = true;
        setBio('');
        setMedia('photo', '', '');
        setMedia('cover', '', '');
        var username = qs('#svr-inst-username');
        if (username) username.disabled = !creating;
        var createOnly = qs('[data-svr-create-only]', instModal);
        if (createOnly) createOnly.hidden = !creating;
        qs('#svr-instructor-title').textContent = creating ? 'Add New Instructor' : 'Edit Instructor';
        instSave.textContent = creating ? 'Create Instructor' : 'Update';
      };

      qsa('[data-svr-instructor-add]').forEach(function (btn) {
        btn.addEventListener('click', function () { resetForm(true); });
      });
      qsa('[data-svr-instructor-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          resetForm(false);
          btn.disabled = true;
          SVR.ajax('svr_instructor_get', { id: btn.getAttribute('data-id') }).then(function (res) {
            var i = res.instructor || {};
            qs('#svr-inst-id').value = i.id || '';
            qs('#svr-inst-first-name').value = i.first_name || '';
            qs('#svr-inst-last-name').value = i.last_name || '';
            qs('#svr-inst-username').value = i.username || '';
            qs('#svr-inst-email').value = i.email || '';
            qs('#svr-inst-phone').value = i.phone || '';
            qs('#svr-inst-job-title').value = i.job_title || '';
            qs('#svr-inst-commission-type').value = i.commission_type || 'default';
            qs('#svr-inst-commission-value').value = (i.commission_value === '' || i.commission_value === null || i.commission_value === undefined) ? '' : i.commission_value;
            setBio(i.bio || '');
            setMedia('photo', i.photo_id || '', i.photo_url || '');
            setMedia('cover', i.cover_id || '', i.cover_url || '');
            SVR.openModal('svr-instructor-modal');
          }).catch(function (err) {
            SVR.toast(err.message, 'error');
          }).finally(function () { btn.disabled = false; });
        });
      });

      qsa('[data-svr-media]', instModal).forEach(function (btn) {
        btn.addEventListener('click', function () {
          var kind = btn.getAttribute('data-svr-media');
          if (!window.wp || !wp.media) { SVR.toast('Media library unavailable.', 'error'); return; }
          var frame = wp.media({ title: 'Select image', multiple: false, library: { type: 'image' } });
          frame.on('select', function () {
            var att = frame.state().get('selection').first().toJSON();
            setMedia(kind, att.id, att.url);
          });
          frame.open();
        });
      });
      qsa('[data-svr-media-clear]', instModal).forEach(function (btn) {
        btn.addEventListener('click', function () { setMedia(btn.getAttribute('data-svr-media-clear'), '', ''); });
      });

      instSave.addEventListener('click', function () {
        clearFieldErrors();
        setInstError('');
        var id = qs('#svr-inst-id').value;
        var creating = !id;
        var params = {
          id: id,
          first_name: qs('#svr-inst-first-name').value,
          last_name: qs('#svr-inst-last-name').value,
          username: qs('#svr-inst-username').value,
          email: qs('#svr-inst-email').value,
          phone: qs('#svr-inst-phone').value,
          job_title: qs('#svr-inst-job-title').value,
          commission_type: qs('#svr-inst-commission-type').value,
          commission_value: qs('#svr-inst-commission-value').value,
          bio: getBio(),
          photo_id: qs('#svr-inst-photo-id').value,
          photo_url: qs('#svr-inst-photo-url').value,
          cover_id: qs('#svr-inst-cover-id').value,
          cover_url: qs('#svr-inst-cover-url').value
        };
        if (creating) {
          params.password = qs('#svr-inst-password').value;
          params.password_confirm = qs('#svr-inst-password-confirm').value;
          params.status = qs('#svr-inst-status').value;
          params.send_email = qs('#svr-inst-send-email').checked ? '1' : '0';
        }
        instSave.disabled = true;
        // Own fetch (not SVR.ajax) so field-level errors survive.
        var body = new FormData();
        body.append('action', creating ? 'svr_instructor_create' : 'svr_instructor_save');
        body.append('nonce', (window.SVRData || {}).nonce || '');
        Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
        fetch((window.SVRData || {}).ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
          .then(function (r) { return r.json(); })
          .then(function (json) {
            if (json && json.success) {
              SVR.toast((json.data && json.data.message) || 'Saved.', 'success');
              window.location.reload();
              return;
            }
            var data = (json && json.data) || {};
            setInstError(data.message || 'Something went wrong. Please try again.');
            if (data.errors) showFieldErrors(data.errors);
          })
          .catch(function () { setInstError('Something went wrong. Please try again.'); })
          .finally(function () { instSave.disabled = false; });
      });
    }

    /* ---- Withdrawals: details + actions ---- */
    qsa('[data-svr-withdraw-view]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var body = qs('#svr-withdraw-details-body');
        if (body) body.innerHTML = '<p class="sv-rp__muted">Loading…</p>';
        SVR.openModal('svr-withdraw-details-modal');
        SVR.ajax('svr_withdraw_details', { id: btn.getAttribute('data-id') }).then(function (res) {
          if (!body) return;
          var html = '<dl class="sv-rp__kv-list">';
          (res.fields || []).forEach(function (f) {
            html += '<div class="sv-rp__kv"><dt>' + escapeHtml(f.label) + '</dt><dd>' + escapeHtml(f.value) + '</dd></div>';
          });
          html += '</dl><h4>Payout details</h4>';
          if (res.payout && res.payout.length) {
            html += '<dl class="sv-rp__kv-list">';
            res.payout.forEach(function (f) {
              html += '<div class="sv-rp__kv"><dt>' + escapeHtml(f.label) + '</dt><dd>' + escapeHtml(f.value) + '</dd></div>';
            });
            html += '</dl>';
          } else {
            html += '<p class="sv-rp__muted">' + escapeHtml(res.payout_empty || 'No payout details on file.') + '</p>';
          }
          body.innerHTML = html;
        }).catch(function (err) {
          if (body) body.innerHTML = '<p class="sv-rp__error">' + escapeHtml(err.message) + '</p>';
        });
      });
    });

    var withdrawConfirm = qs('#svr-withdraw-confirm');
    if (withdrawConfirm) {
      var titles = { approve: 'Approve withdrawal', reject: 'Reject withdrawal', paid: 'Mark withdrawal as paid' };
      var bodies = {
        approve: 'The amount stays committed from the instructor balance until you mark it paid.',
        reject: 'The amount will be returned to the instructor\u2019s withdrawable balance.',
        paid: 'Confirm the payout has been sent outside the site.'
      };
      qsa('[data-svr-withdraw-act]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var action = btn.getAttribute('data-svr-withdraw-act');
          qs('#svr-withdraw-id').value = btn.getAttribute('data-id');
          qs('#svr-withdraw-action').value = action;
          qs('#svr-withdraw-action-title').textContent = titles[action] || 'Withdrawal';
          qs('#svr-withdraw-action-body').textContent = bodies[action] || '';
          qs('#svr-withdraw-reference').value = '';
          qs('#svr-withdraw-note').value = '';
          var err = qs('#svr-withdraw-error');
          if (err) { err.textContent = ''; err.hidden = true; }
          withdrawConfirm.textContent = action === 'reject' ? 'Reject' : (action === 'paid' ? 'Mark Paid' : 'Approve');
          withdrawConfirm.className = 'sv-rp__btn ' + (action === 'reject' ? 'sv-rp__btn--danger' : 'sv-rp__btn--primary');
          SVR.openModal('svr-withdraw-action-modal');
        });
      });
      withdrawConfirm.addEventListener('click', function () {
        withdrawConfirm.disabled = true;
        SVR.ajax('svr_withdraw_action', {
          id: qs('#svr-withdraw-id').value,
          action: qs('#svr-withdraw-action').value,
          reference: qs('#svr-withdraw-reference').value,
          note: qs('#svr-withdraw-note').value
        }).then(function (res) {
          SVR.toast(res.message || 'Saved.', 'success');
          window.location.reload();
        }).catch(function (err) {
          var errEl = qs('#svr-withdraw-error');
          if (errEl) { errEl.textContent = err.message; errEl.hidden = false; }
        }).finally(function () { withdrawConfirm.disabled = false; });
      });
    }

    function escapeHtml(str) {
      var div = document.createElement('div');
      div.textContent = str === null || str === undefined ? '' : String(str);
      return div.innerHTML;
    }
  });
})();
