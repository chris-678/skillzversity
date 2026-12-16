/* Skillzversity LMS replica — commerce bundle JS (Orders, Subscriptions, Coupons, taxonomy) */
(function () {
  'use strict';
  var SVR = window.SVR || {};
  var qs = SVR.qs || function (s, r) { return (r || document).querySelector(s); };
  var qsa = SVR.qsa || function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  function debounce(fn, wait) {
    var t;
    return function () {
      var args = arguments;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(null, args); }, wait || 250);
    };
  }

  document.addEventListener('DOMContentLoaded', function () {

    /* ---------- Taxonomy: category thumbnail picker ---------- */
    qsa('[data-svr-term-thumb]').forEach(function (wrap) {
      var input = qs('[data-svr-thumb-input]', wrap);
      var preview = qs('[data-svr-thumb-preview]', wrap);
      var pick = qs('[data-svr-thumb-pick]', wrap);
      var remove = qs('[data-svr-thumb-remove]', wrap);
      if (pick) {
        pick.addEventListener('click', function () {
          if (!window.wp || !wp.media) return;
          var frame = wp.media({ title: 'Select category thumbnail', button: { text: 'Use this image' }, multiple: false, library: { type: 'image' } });
          frame.on('select', function () {
            var att = frame.state().get('selection').first().toJSON();
            input.value = att.id;
            var url = (att.sizes && att.sizes.thumbnail) ? att.sizes.thumbnail.url : att.url;
            preview.innerHTML = '<img class="svr-term-thumb-img" src="' + url + '" alt="">';
            if (remove) remove.hidden = false;
          });
          frame.open();
        });
      }
      if (remove) {
        remove.addEventListener('click', function () {
          input.value = '0';
          preview.innerHTML = '';
          remove.hidden = true;
        });
      }
    });

    /* ---------- Orders: notes / comments ---------- */
    function postOrderNote(orderId, text) {
      if (!text.trim()) { SVR.toast('Write a note first.', 'error'); return; }
      SVR.ajax('svr_order_note', { id: orderId, note: text }).then(function (res) {
        SVR.toast(res.message || 'Note added.', 'success');
        window.location.reload();
      }).catch(function (err) { SVR.toast(err.message, 'error'); });
    }
    qsa('[data-svr-order-note]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var ta = qs('#svr-order-note-text');
        postOrderNote(btn.getAttribute('data-svr-order-note'), ta ? ta.value : '');
      });
    });
    qsa('[data-svr-order-comment]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var ta = qs('#svr-order-comment-text');
        postOrderNote(btn.getAttribute('data-svr-order-comment'), ta ? ta.value : '');
      });
    });

    /* ---------- Orders: refund ---------- */
    var refundBtn = qs('#svr-refund-confirm');
    if (refundBtn) {
      refundBtn.addEventListener('click', function () {
        var amount = parseFloat(qs('#svr-refund-amount').value || '0');
        var reason = qs('#svr-refund-reason').value || '';
        if (!(amount > 0)) { SVR.toast('Enter a refund amount.', 'error'); return; }
        SVR.confirm({ title: 'Refund this order?', body: 'Refund ' + amount.toFixed(2) + ' to the student. A full refund revokes course access from this order.', confirmText: 'Refund', danger: true }).then(function (ok) {
          if (!ok) return;
          refundBtn.disabled = true;
          SVR.ajax('svr_order_refund', { id: refundBtn.getAttribute('data-order-id'), amount: amount, reason: reason }).then(function (res) {
            SVR.toast(res.message || 'Refund processed.', 'success');
            window.location.reload();
          }).catch(function (err) {
            SVR.toast(err.message, 'error');
            refundBtn.disabled = false;
          });
        });
      });
    }

    /* ---------- Subscriptions: extend ---------- */
    qsa('[data-svr-sub-extend]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-svr-sub-extend');
        var daysInput = qs('#svr-sub-days-' + id);
        var days = daysInput ? parseInt(daysInput.value, 10) || 30 : 30;
        btn.disabled = true;
        SVR.ajax('svr_sub_extend', { id: id, days: days }).then(function (res) {
          SVR.toast(res.message || 'Extended.', 'success');
          window.location.reload();
        }).catch(function (err) {
          SVR.toast(err.message, 'error');
          btn.disabled = false;
        });
      });
    });

    /* ---------- Subscriptions: add (student search + create) ---------- */
    var studentSearch = qs('#svr-sub-student-search');
    if (studentSearch) {
      var results = qs('#svr-sub-student-results');
      var picked = qs('#svr-sub-student-picked');
      var hiddenId = qs('#svr-sub-student-id');
      var runSearch = debounce(function () {
        var q = studentSearch.value.trim();
        if (q.length < 2) { results.innerHTML = ''; return; }
        SVR.ajax('svr_student_search', { q: q }).then(function (res) {
          results.innerHTML = '';
          (res.students || []).forEach(function (s) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'svr-search-result';
            b.innerHTML = (s.avatar || '') + '<span>' + s.name + '<br><small>' + s.email + '</small></span>';
            b.addEventListener('click', function () {
              hiddenId.value = s.id;
              picked.textContent = 'Selected: ' + s.name + ' (' + s.email + ')';
              results.innerHTML = '';
              studentSearch.value = s.name;
            });
            results.appendChild(b);
          });
          if (!(res.students || []).length) {
            results.innerHTML = '<p class="sv-rp__muted">No students found.</p>';
          }
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      }, 300);
      studentSearch.addEventListener('input', runSearch);

      var createBtn = qs('#svr-sub-create');
      if (createBtn) {
        createBtn.addEventListener('click', function () {
          if (!hiddenId.value) { SVR.toast('Select a student first.', 'error'); return; }
          createBtn.disabled = true;
          SVR.ajax('svr_sub_create', {
            user_id: hiddenId.value,
            plan_id: qs('#svr-sub-plan').value,
            start: qs('#svr-sub-start').value,
            end: qs('#svr-sub-end').value
          }).then(function (res) {
            SVR.toast(res.message || 'Subscription granted.', 'success');
            window.location.reload();
          }).catch(function (err) {
            SVR.toast(err.message, 'error');
            createBtn.disabled = false;
          });
        });
      }
    }

    /* ---------- Coupons: editor ---------- */
    var couponIdEl = qs('#svr-coupon-id');
    if (couponIdEl) {
      var titleEl = qs('#svr-coupon-title');
      var codeEl = qs('#svr-coupon-code');
      var amountEl = qs('#svr-coupon-amount');
      var scopeEl = qs('#svr-coupon-scope');
      var startsEl = qs('#svr-coupon-starts');
      var endsEl = qs('#svr-coupon-ends');
      var hasEndEl = qs('#svr-coupon-has-end');
      var itemsWrap = qs('#svr-coupon-items-wrap');
      var itemsEl = qs('#svr-coupon-items');

      function methodVal() {
        var r = qs('input[name="svr-coupon-method"]:checked');
        return r ? r.value : 'code';
      }
      function typeVal() {
        var r = qs('input[name="svr-coupon-type"]:checked');
        return r ? r.value : 'percent';
      }
      function fmtDate(localVal) {
        if (!localVal) return '';
        var d = new Date(localVal);
        if (isNaN(d.getTime())) return localVal;
        return d.toLocaleString(undefined, { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' });
      }
      function updatePreview() {
        var amount = parseFloat(amountEl.value || '0');
        var discount;
        if (typeVal() === 'percent') {
          var pct = (amount % 1 === 0) ? String(amount) : String(amount).replace(/0+$/, '').replace(/\.$/, '');
          discount = (isNaN(amount) ? '0' : pct) + '% OFF';
        } else {
          discount = '$' + (isNaN(amount) ? '0.00' : amount.toFixed(2)) + ' OFF';
        }
        qs('#svr-preview-title').textContent = titleEl.value.trim() || 'Coupon title';
        qs('#svr-preview-discount').textContent = discount;
        qs('#svr-preview-code').textContent = methodVal() === 'automatic' ? 'Automatic' : (codeEl.value.trim() || 'CODE');
        var validity;
        if (hasEndEl && hasEndEl.checked && endsEl.value) {
          validity = 'Valid until ' + fmtDate(endsEl.value);
        } else if (startsEl.value && new Date(startsEl.value) > new Date()) {
          validity = 'Starts ' + fmtDate(startsEl.value);
        } else {
          validity = 'No expiry';
        }
        qs('#svr-preview-validity').textContent = validity;
        var hint = qs('#svr-coupon-amount-hint');
        if (hint) hint.textContent = typeVal() === 'percent' ? 'Percentage off (1–100).' : 'Fixed amount off each eligible item.';
      }
      [titleEl, codeEl, amountEl, startsEl, endsEl].forEach(function (el) {
        if (el) el.addEventListener('input', updatePreview);
      });
      qsa('input[name="svr-coupon-type"], input[name="svr-coupon-method"]').forEach(function (r) {
        r.addEventListener('change', function () {
          var codeWrap = qs('#svr-coupon-code-wrap');
          if (codeWrap) codeWrap.hidden = methodVal() === 'automatic';
          updatePreview();
        });
      });
      if (hasEndEl) {
        hasEndEl.addEventListener('change', function () {
          qs('#svr-coupon-ends-wrap').hidden = !hasEndEl.checked;
          updatePreview();
        });
      }
      if (scopeEl) {
        scopeEl.addEventListener('change', function () {
          var needs = scopeEl.value === 'specific' || scopeEl.value === 'specific_plans';
          if (itemsWrap) itemsWrap.hidden = !needs;
          loadItems('');
        });
      }
      qsa('input[name="svr-coupon-min-mode"]').forEach(function (r) {
        r.addEventListener('change', function () {
          qs('#svr-coupon-min-amount-wrap').hidden = r.value !== 'amount' || !r.checked;
          qs('#svr-coupon-min-qty-wrap').hidden = r.value !== 'qty' || !r.checked;
        });
      });
      var generateBtn = qs('#svr-coupon-generate');
      if (generateBtn) {
        generateBtn.addEventListener('click', function () {
          var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
          var code = 'SV-';
          for (var i = 0; i < 8; i++) code += chars.charAt(Math.floor(Math.random() * chars.length));
          codeEl.value = code;
          updatePreview();
        });
      }

      /* Items picker */
      var itemsResults = qs('#svr-coupon-items-results');
      var itemsSearch = qs('#svr-coupon-items-search');
      function selectedItems() {
        return qsa('.svr-chip', itemsEl).map(function (c) { return c.getAttribute('data-item'); });
      }
      function loadItems(q) {
        if (!itemsResults) return;
        SVR.ajax('svr_coupon_items_search', { scope: scopeEl.value, q: q || '' }).then(function (res) {
          itemsResults.innerHTML = '';
          var current = selectedItems();
          (res.items || []).forEach(function (item) {
            var label = document.createElement('label');
            label.className = 'svr-item-row';
            var cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = item.value;
            cb.checked = current.indexOf(item.value) !== -1;
            var name = document.createElement('span');
            name.textContent = item.label;
            var sub = document.createElement('small');
            sub.textContent = item.sub || '';
            label.appendChild(cb);
            label.appendChild(name);
            label.appendChild(sub);
            itemsResults.appendChild(label);
          });
          if (!(res.items || []).length) {
            itemsResults.innerHTML = '<p class="sv-rp__muted">No items found.</p>';
          }
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
      }
      if (itemsSearch) {
        itemsSearch.addEventListener('input', debounce(function () { loadItems(itemsSearch.value.trim()); }, 300));
      }
      qsa('[data-svr-open-modal="svr-coupon-items-modal"]').forEach(function (btn) {
        btn.addEventListener('click', function () { loadItems(''); });
      });
      var addItemsBtn = qs('#svr-coupon-items-add');
      if (addItemsBtn) {
        addItemsBtn.addEventListener('click', function () {
          var current = selectedItems();
          qsa('input[type="checkbox"]:checked', itemsResults).forEach(function (cb) {
            if (current.indexOf(cb.value) !== -1) return;
            var labelText = cb.closest('.svr-item-row').querySelector('span').textContent;
            var chip = document.createElement('span');
            chip.className = 'svr-chip';
            chip.setAttribute('data-item', cb.value);
            chip.innerHTML = labelText + '<button type="button" class="svr-chip-remove" aria-label="Remove">&times;</button>';
            itemsEl.appendChild(chip);
          });
          SVR.closeModal('svr-coupon-items-modal');
        });
      }
      if (itemsEl) {
        itemsEl.addEventListener('click', function (e) {
          if (e.target.classList.contains('svr-chip-remove')) {
            e.target.closest('.svr-chip').remove();
          }
        });
      }

      /* Save */
      var saveBtn = qs('#svr-coupon-save');
      if (saveBtn) {
        saveBtn.addEventListener('click', function () {
          var minMode = qs('input[name="svr-coupon-min-mode"]:checked');
          var params = {
            coupon_id: couponIdEl.value,
            title: titleEl.value.trim(),
            method: methodVal(),
            code: codeEl.value.trim(),
            type: typeVal(),
            amount: amountEl.value,
            scope: scopeEl.value,
            items: selectedItems(),
            active: qs('#svr-coupon-active').checked ? '1' : '',
            usage_limit_on: qs('#svr-coupon-limit-total-on').checked ? '1' : '',
            usage_limit: qs('#svr-coupon-limit-total').value,
            usage_limit_user_on: qs('#svr-coupon-limit-user-on').checked ? '1' : '',
            usage_limit_user: qs('#svr-coupon-limit-user').value,
            min_mode: minMode ? minMode.value : 'none',
            min_amount: qs('#svr-coupon-min-amount').value,
            min_qty: qs('#svr-coupon-min-qty').value,
            starts: startsEl.value,
            has_end: hasEndEl.checked ? '1' : '',
            ends: endsEl.value
          };
          saveBtn.disabled = true;
          SVR.ajax('svr_coupon_save', params).then(function (res) {
            SVR.toast(res.message || 'Coupon saved.', 'success');
            if (res.redirect) window.location.href = res.redirect;
          }).catch(function (err) {
            SVR.toast(err.message, 'error');
            saveBtn.disabled = false;
          });
        });
      }

      updatePreview();
    }
  });
})();
