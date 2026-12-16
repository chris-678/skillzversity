/* Skillzversity LMS replica — shared admin JS (vanilla, no jQuery) */
(function () {
  'use strict';
  var data = window.SVRData || {};
  var i18n = data.i18n || {};

  function qs(sel, root) { return (root || document).querySelector(sel); }
  function qsa(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  /* Toast */
  function toast(message, type) {
    var wrap = qs('.sv-rp__toasts');
    if (!wrap) { wrap = document.createElement('div'); wrap.className = 'sv-rp__toasts'; document.body.appendChild(wrap); }
    var el = document.createElement('div');
    el.className = 'sv-rp__toast sv-rp__toast--' + (type || 'success');
    el.textContent = message;
    wrap.appendChild(el);
    setTimeout(function () { el.remove(); }, 4200);
  }

  /* Confirm modal -> Promise<boolean> */
  function confirmDialog(opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      var backdrop = qs('#svr-confirm-backdrop');
      if (!backdrop) { resolve(window.confirm(opts.body || i18n.areYouSure || 'Are you sure?')); return; }
      qs('#svr-confirm-title').textContent = opts.title || i18n.areYouSure || 'Are you sure?';
      qs('#svr-confirm-body').textContent = opts.body || '';
      var ok = qs('#svr-confirm-ok');
      var cancel = qs('#svr-confirm-cancel');
      ok.textContent = opts.confirmText || i18n.confirm || 'Confirm';
      ok.className = 'sv-rp__btn ' + (opts.danger ? 'sv-rp__btn--danger' : 'sv-rp__btn--primary');
      backdrop.hidden = false;
      function done(v) {
        backdrop.hidden = true;
        ok.removeEventListener('click', onOk);
        cancel.removeEventListener('click', onCancel);
        backdrop.removeEventListener('click', onBackdrop);
        resolve(v);
      }
      function onOk() { done(true); }
      function onCancel() { done(false); }
      function onBackdrop(e) { if (e.target === backdrop) done(false); }
      ok.addEventListener('click', onOk);
      cancel.addEventListener('click', onCancel);
      backdrop.addEventListener('click', onBackdrop);
      ok.focus();
    });
  }

  /* AJAX helper -> Promise<data> */
  function ajax(action, params) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', data.nonce || '');
    Object.keys(params || {}).forEach(function (k) {
      var v = params[k];
      if (Array.isArray(v)) { v.forEach(function (item) { body.append(k + '[]', item); }); }
      else if (v !== null && v !== undefined) { body.append(k, v); }
    });
    return fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (json && json.success) return json.data || {};
        var msg = (json && json.data && json.data.message) || i18n.failed || 'Something went wrong.';
        throw new Error(msg);
      });
  }

  /* Generic modal open/close by id */
  function openModal(id) { var m = document.getElementById(id); if (m) m.hidden = false; }
  function closeModal(id) { var m = document.getElementById(id); if (m) m.hidden = true; }

  window.SVR = { toast: toast, confirm: confirmDialog, ajax: ajax, openModal: openModal, closeModal: closeModal, qs: qs, qsa: qsa };

  document.addEventListener('DOMContentLoaded', function () {
    /* Filter popovers */
    qsa('[data-svr-filter-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var pop = qs('[data-svr-filter-popover]', btn.closest('.sv-rp__filter-wrap'));
        var open = pop && !pop.hidden;
        qsa('[data-svr-filter-popover]').forEach(function (p) { p.hidden = true; });
        if (pop) { pop.hidden = open; btn.setAttribute('aria-expanded', open ? 'false' : 'true'); }
      });
    });
    qsa('[data-svr-filter-close]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var pop = qs('[data-svr-filter-popover]', btn.closest('.sv-rp__filter-wrap'));
        if (pop) pop.hidden = true;
      });
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.sv-rp__filter-wrap')) {
        qsa('[data-svr-filter-popover]').forEach(function (p) { p.hidden = true; });
      }
      if (!e.target.closest('.sv-rp__kebab-wrap')) {
        qsa('.sv-rp__kebab-menu').forEach(function (m) { m.hidden = true; });
      }
    });

    /* Kebab menus */
    qsa('[data-svr-kebab]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var menu = qs('.sv-rp__kebab-menu', btn.closest('.sv-rp__kebab-wrap'));
        var open = menu && !menu.hidden;
        qsa('.sv-rp__kebab-menu').forEach(function (m) { m.hidden = true; });
        if (menu) { menu.hidden = open; btn.setAttribute('aria-expanded', open ? 'false' : 'true'); }
      });
    });

    /* Select-all + bulk */
    qsa('[data-svr-select-all]').forEach(function (box) {
      box.addEventListener('change', function () {
        qsa('input[name="svr_ids[]"]').forEach(function (cb) { cb.checked = box.checked; });
      });
    });
    var bulkApply = qs('#svr-bulk-apply');
    if (bulkApply) {
      bulkApply.addEventListener('click', function () {
        var sel = qs('#svr-bulk-action');
        var action = sel ? sel.value : '';
        if (!action) { toast(i18n.selectBulk || 'Select a bulk action first.', 'error'); return; }
        var ids = qsa('input[name="svr_ids[]"]:checked').map(function (cb) { return cb.value; });
        if (!ids.length) { toast(i18n.selectItems || 'Select at least one item.', 'error'); return; }
        var form = bulkApply.closest('form');
        var danger = /trash|delete/i.test(action);
        var proceed = function () {
          if (form) {
            var hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = 'svr_bulk_action'; hidden.value = action;
            form.appendChild(hidden);
            form.submit();
          }
        };
        if (danger) {
          confirmDialog({ title: i18n.areYouSure, body: '', danger: true }).then(function (ok) { if (ok) proceed(); });
        } else { proceed(); }
      });
    }

    /* Inline status dropdowns */
    qsa('[data-svr-status-dropdown]').forEach(function (sel) {
      sel.addEventListener('change', function () {
        var params = { id: sel.getAttribute('data-id'), status: sel.value };
        Array.prototype.forEach.call(sel.attributes, function (attr) {
          if (attr.name.indexOf('data-') === 0 && ['data-action', 'data-id'].indexOf(attr.name) === -1 && attr.name !== 'data-svr-status-dropdown') {
            params[attr.name.slice(5).replace(/-/g, '_')] = attr.value;
          }
        });
        sel.disabled = true;
        ajax(sel.getAttribute('data-action'), params).then(function (res) {
          toast(res.message || i18n.saved || 'Saved.', 'success');
          if (res.reload) window.location.reload();
        }).catch(function (err) {
          toast(err.message, 'error');
          window.location.reload();
        }).finally(function () { sel.disabled = false; });
      });
    });

    /* Confirm-then-AJAX buttons: data-svr-action, data-id, data-confirm, data-reload */
    qsa('[data-svr-action]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var run = function () {
          var params = { id: btn.getAttribute('data-id') || '' };
          Array.prototype.forEach.call(btn.attributes, function (attr) {
            if (attr.name.indexOf('data-') === 0 && ['data-svr-action', 'data-id', 'data-confirm', 'data-reload'].indexOf(attr.name) === -1) {
              params[attr.name.slice(5).replace(/-/g, '_')] = attr.value;
            }
          });
          btn.disabled = true;
          ajax(btn.getAttribute('data-svr-action'), params).then(function (res) {
            toast(res.message || i18n.saved || 'Saved.', 'success');
            if (btn.getAttribute('data-reload') === '1' || res.reload) window.location.reload();
          }).catch(function (err) { toast(err.message, 'error'); })
            .finally(function () { btn.disabled = false; });
        };
        var confirmText = btn.getAttribute('data-confirm');
        if (confirmText) {
          confirmDialog({ body: confirmText, danger: btn.classList.contains('is-danger') || btn.classList.contains('sv-rp__btn--danger') }).then(function (ok) { if (ok) run(); });
        } else { run(); }
      });
    });

    /* Modal triggers */
    qsa('[data-svr-open-modal]').forEach(function (btn) {
      btn.addEventListener('click', function () { openModal(btn.getAttribute('data-svr-open-modal')); });
    });
    qsa('[data-svr-close-modal]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var m = btn.closest('.sv-rp__modal-backdrop');
        if (m) m.hidden = true;
      });
    });
    qsa('.sv-rp__modal-backdrop').forEach(function (backdrop) {
      backdrop.addEventListener('click', function (e) { if (e.target === backdrop) backdrop.hidden = true; });
    });

    /* Accordions */
    qsa('[data-svr-accordion]').forEach(function (head) {
      head.addEventListener('click', function (e) {
        if (e.target.closest('input,select,button,a,label')) return;
        var body = qs('[data-svr-accordion-body]', head.closest('.sv-rp__accordion'));
        if (body) body.hidden = !body.hidden;
      });
    });

    /* Expandable rows */
    qsa('[data-svr-expand]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var row = document.getElementById(btn.getAttribute('data-svr-expand'));
        if (row) row.hidden = !row.hidden;
      });
    });
  });
})();
