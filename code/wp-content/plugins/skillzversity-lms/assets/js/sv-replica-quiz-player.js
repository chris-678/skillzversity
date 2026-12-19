/* Skillzversity LMS — extended quiz player (ordering, matching, subsets).
   Enqueued only on course/learn pages. Runs before the stepped-player
   script so subset/order adjustments are in place when it initializes.
   Multi-value answers are sent as JSON strings: the REST/AJAX submit
   endpoints sanitize non-scalar answers to '', and the grader decodes. */
(function () {
  'use strict';
  var cfg = window.svLms || {};
  var i18n = cfg.i18n || {};

  function qs(sel, root) { return (root || document).querySelector(sel); }
  function qsa(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function rest(path, body) {
    return fetch(cfg.restUrl + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
      body: JSON.stringify(body || {})
    }).then(function (r) {
      return r.json().then(function (data) {
        if (!r.ok) throw new Error((data && data.message) || 'Request failed.');
        return data;
      });
    });
  }

  function esc(text) {
    var div = document.createElement('div');
    div.textContent = text == null ? '' : String(text);
    return div.innerHTML;
  }

  /* ---------- Ordering controls (drag + arrows) ---------- */
  function initOrdering(list) {
    var dragged = null;
    qsa('li', list).forEach(function (li) {
      li.addEventListener('dragstart', function (e) {
        dragged = li;
        li.classList.add('is-dragging');
        if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move';
      });
      li.addEventListener('dragend', function () {
        li.classList.remove('is-dragging');
        dragged = null;
      });
      li.addEventListener('dragover', function (e) {
        e.preventDefault();
        if (!dragged || dragged === li) return;
        var rect = li.getBoundingClientRect();
        var after = (e.clientY - rect.top) > rect.height / 2;
        list.insertBefore(dragged, after ? li.nextSibling : li);
      });
    });
    list.addEventListener('click', function (e) {
      var up = e.target.closest('[data-svr-ord-up]');
      var down = e.target.closest('[data-svr-ord-down]');
      if (!up && !down) return;
      var li = e.target.closest('li');
      if (up && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
      if (down && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
    });
  }

  /* ---------- Character counters ---------- */
  function initCounters(scope) {
    qsa('[data-svr-char-count]', scope).forEach(function (counter) {
      var field = counter.parentElement.querySelector('input[type="text"], textarea');
      if (!field) return;
      var max = parseInt(field.getAttribute('maxlength') || '0', 10);
      function update() { counter.textContent = field.value.length + ' / ' + max; }
      field.addEventListener('input', update);
      update();
    });
  }

  /* ---------- Collect one fieldset's answer ---------- */
  function collectAnswer(fs) {
    var svr = qs('.svr-q', fs);
    var type = fs.getAttribute('data-question-type');
    if (!svr) {
      // Legacy fieldset (only reached when intercepting a mixed quiz).
      if (type === 'short') {
        var ta = fs.querySelector('textarea');
        return ta ? ta.value : '';
      }
      var checked = fs.querySelector('input[type="radio"]:checked');
      return checked ? checked.value : '';
    }
    switch (type) {
      case 'mcq':
      case 'image':
        if (svr.getAttribute('data-svr-multiple') === '1') {
          var picks = qsa('input[type="checkbox"]:checked', fs).map(function (c) { return parseInt(c.value, 10); });
          return picks.length ? JSON.stringify(picks) : '';
        }
        var radio = fs.querySelector('input[type="radio"]:checked');
        return radio ? radio.value : '';
      case 'truefalse': {
        var tf = fs.querySelector('input[type="radio"]:checked');
        return tf ? tf.value : '';
      }
      case 'short': {
        var input = qs('.svr-q__short', fs);
        return input ? input.value : '';
      }
      case 'essay': {
        var area = qs('.svr-q__essay', fs);
        return area ? area.value : '';
      }
      case 'fillblank': {
        var blanks = qsa('.svr-q__blank', fs).map(function (b) { return b.value; });
        return blanks.some(function (b) { return b.trim() !== ''; }) ? JSON.stringify(blanks) : '';
      }
      case 'matching': {
        var selects = qsa('select', fs).map(function (s) { return s.value === '' ? '' : parseInt(s.value, 10); });
        return selects.some(function (s) { return s !== ''; }) ? JSON.stringify(selects) : '';
      }
      case 'ordering': {
        var order = qsa('[data-svr-ordering] li', fs).map(function (li) { return parseInt(li.getAttribute('data-index'), 10); });
        return order.length ? JSON.stringify(order) : '';
      }
      default:
        return '';
    }
  }

  function isAnswered(fs, value) {
    if (value === '' || value === null || value === undefined) return false;
    var svr = qs('.svr-q', fs);
    if (!svr) return true;
    var type = fs.getAttribute('data-question-type');
    if (type === 'matching') {
      try { return JSON.parse(value).every(function (v) { return v !== ''; }); } catch (e) { return false; }
    }
    if (type === 'fillblank') {
      try { return JSON.parse(value).every(function (v) { return String(v).trim() !== ''; }); } catch (e) { return false; }
    }
    return true;
  }

  /* ---------- Per-quiz setup ---------- */
  qsa('[data-sv-quiz]').forEach(function (wrap) {
    var form = qs('[data-sv-quiz-form]', wrap);
    if (!form || !qs('.svr-q', form)) return; // legacy-only quiz: leave untouched

    var fieldsets = qsa('[data-question-id]', form);
    var firstSvr = qs('.svr-q', form);
    var hideNumber = firstSvr.getAttribute('data-svr-hide-number') === '1';
    var layout = firstSvr.getAttribute('data-svr-layout') || '';
    var order = firstSvr.getAttribute('data-svr-order') || 'sequential';
    var feedbackMode = firstSvr.getAttribute('data-svr-feedback-mode') || 'default';

    // Max-questions subset: drop non-presented questions before the
    // stepped-player script captures the list.
    fieldsets.forEach(function (fs) {
      var svr = qs('.svr-q', fs);
      if (svr && svr.getAttribute('data-svr-in-subset') === '0') fs.remove();
    });
    fieldsets = qsa('[data-question-id]', form);

    // Random question order.
    if (order === 'random' && fieldsets.length > 1) {
      var shuffled = fieldsets.slice();
      for (var i = shuffled.length - 1; i > 0; i--) {
        var j = Math.floor(Math.random() * (i + 1));
        var tmp = shuffled[i]; shuffled[i] = shuffled[j]; shuffled[j] = tmp;
      }
      var anchor = qs('[data-sv-quiz-nav]', form) || qs('[data-sv-quiz-submit]', form);
      shuffled.forEach(function (fs) { form.insertBefore(fs, anchor); });
      fieldsets = qsa('[data-question-id]', form);
    }

    // Hide question numbers / per-question points.
    fieldsets.forEach(function (fs) {
      var legend = qs('legend', fs);
      var svr = qs('.svr-q', fs);
      if (legend) {
        // Fill-in-the-blanks legends show the raw {blank} tokens.
        legend.childNodes.forEach(function (node) {
          if (node.nodeType === 3) node.textContent = node.textContent.replace(/\{blank\}/g, '____');
        });
        if (hideNumber) {
          legend.childNodes.forEach(function (node) {
            if (node.nodeType === 3) node.textContent = node.textContent.replace(/^\s*\d+\.\s*/, '');
          });
        }
      }
      if (svr && svr.getAttribute('data-svr-display-points') === '0') {
        var pts = qs('.sv-quiz__points', fs);
        if (pts) pts.style.display = 'none';
      }
    });
    if (hideNumber) {
      var stepLabel = qs('[data-sv-quiz-step-label]', form);
      if (stepLabel) stepLabel.style.display = 'none';
    }
    if (firstSvr.getAttribute('data-svr-hide-time') === '1') {
      var timer = qs('[data-sv-quiz-timer]', wrap);
      if (timer) timer.style.display = 'none';
    }

    // Layout overrides: 'single' un-steps a stepped player; 'stepped'
    // builds stepping when the global setting rendered a single page.
    var submitBtn = qs('[data-sv-quiz-submit]', form);
    if (layout === 'single') {
      wrap.setAttribute('data-sv-quiz-stepped', '0');
      fieldsets.forEach(function (fs) { fs.hidden = false; });
      var nav = qs('[data-sv-quiz-nav]', form);
      var stepper = qs('[data-sv-quiz-stepper]', form);
      if (nav) nav.style.display = 'none';
      if (stepper) stepper.style.display = 'none';
      if (submitBtn) submitBtn.hidden = false;
    } else if (layout === 'stepped' && wrap.getAttribute('data-sv-quiz-stepped') !== '1' && fieldsets.length > 1) {
      wrap.setAttribute('data-sv-quiz-stepped', '1');
      var current = 0;
      var navWrap = document.createElement('div');
      navWrap.className = 'sv-quiz__nav';
      navWrap.innerHTML = '<button type="button" class="sv-btn sv-btn--ghost" data-svr-prev>← Previous</button>' +
        '<button type="button" class="sv-btn sv-btn--ghost" data-svr-next>Next →</button>';
      form.insertBefore(navWrap, submitBtn);
      var prevBtn = qs('[data-svr-prev]', navWrap);
      var nextBtn = qs('[data-svr-next]', navWrap);
      function showStep(idx) {
        current = Math.max(0, Math.min(fieldsets.length - 1, idx));
        fieldsets.forEach(function (fs, i) { fs.hidden = i !== current; });
        prevBtn.disabled = current === 0;
        nextBtn.hidden = current === fieldsets.length - 1;
        if (submitBtn) submitBtn.hidden = current !== fieldsets.length - 1;
      }
      prevBtn.addEventListener('click', function () { showStep(current - 1); });
      nextBtn.addEventListener('click', function () { showStep(current + 1); });
      showStep(0);
      form.addEventListener('svr-quiz-graded', function () {
        fieldsets.forEach(function (fs) { fs.hidden = false; });
        if (submitBtn) submitBtn.hidden = false;
        navWrap.style.display = 'none';
      });
    }

    qsa('[data-svr-ordering]', form).forEach(initOrdering);
    initCounters(form);

    /* ---------- Submit (capture phase, replaces the legacy handler) ---------- */
    document.addEventListener('submit', function (e) {
      if (e.target !== form) return;
      e.preventDefault();
      e.stopPropagation();

      var answers = {};
      var invalid = null;
      qsa('[data-question-id]', form).forEach(function (fs) {
        var qid = fs.getAttribute('data-question-id');
        var value = collectAnswer(fs);
        answers[qid] = value;
        var svr = qs('.svr-q', fs);
        fs.classList.remove('svr-q--invalid');
        if (svr && svr.getAttribute('data-svr-required') === '1' && !isAnswered(fs, value)) {
          fs.classList.add('svr-q--invalid');
          if (!invalid) invalid = fs;
        }
      });

      var resultEl = qs('.sv-quiz__result', form);
      if (invalid) {
        invalid.hidden = false;
        invalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (resultEl) resultEl.textContent = 'Please answer the highlighted required question(s).';
        return;
      }

      var quizId = parseInt(wrap.getAttribute('data-sv-quiz'), 10);
      if (submitBtn) submitBtn.disabled = true;
      if (resultEl) resultEl.textContent = i18n.loading || 'Loading…';

      rest('quiz/submit', { quiz_id: quizId, answers: answers, submission_token: wrap.getAttribute('data-sv-quiz-token') || '' }).then(function (data) {
        // Fresh token for the next attempt; retries of THIS submit keep the old one.
        wrap.setAttribute('data-sv-quiz-token', 't' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
        (data.results || []).forEach(function (row) {
          var fs = qs('[data-question-id="' + row.id + '"]', form);
          if (!fs) return;
          fs.hidden = false;
          var fb = qs('.sv-quiz__feedback', fs);
          if (!fb) return;
          fb.hidden = false;
          fb.className = 'sv-quiz__feedback ' + (row.correct ? 'is-correct' : 'is-incorrect');
          var text = row.pending
            ? (i18n.pendingReview || 'Awaiting review.')
            : ((row.correct ? (i18n.correct || 'Correct') : (i18n.incorrect || 'Not quite')) + ' (' + row.earned + '/' + row.points + ')');
          if (row.feedback) text += '\n' + row.feedback;
          if (row.explanation) text += '\n' + row.explanation;
          fb.textContent = text;
        });
        if (resultEl) {
          if (data.status === 'pending_review') {
            resultEl.textContent = (i18n.pendingReview || 'Submitted. Short answers are awaiting review.') + ' Score so far: ' + data.score_percent + '%';
          } else {
            resultEl.textContent = (data.passed ? (i18n.passed || '🎉 You passed!') : (i18n.failed || 'Not passed yet.')) + ' Score: ' + data.score_percent + '%';
            if (data.passed && data.progress && data.progress.certificate) {
              resultEl.innerHTML += ' <a href="' + esc(data.progress.certificate.url) + '">View certificate</a>';
            }
          }
          // Feedback mode "retry": offer an immediate fresh attempt.
          if (feedbackMode === 'retry' && !data.passed && (data.attempts_remaining === null || data.attempts_remaining > 0)) {
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'sv-btn sv-btn--ghost';
            retry.textContent = 'Try again';
            retry.addEventListener('click', function () {
              qsa('.sv-quiz__feedback', form).forEach(function (fb) { fb.hidden = true; fb.textContent = ''; });
              resultEl.textContent = '';
              retry.remove();
              form.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
            resultEl.appendChild(document.createTextNode(' '));
            resultEl.appendChild(retry);
          }
        }
        if (data.progress) {
          var bar = qs('[data-sv-progress-bar]');
          var ptext = qs('[data-sv-progress-text]');
          if (bar) bar.style.width = data.progress.percent + '%';
          if (ptext) ptext.textContent = data.progress.percent + '% complete';
        }
        form.dispatchEvent(new Event('svr-quiz-graded'));
        if (submitBtn) submitBtn.disabled = false;
      }).catch(function (err) {
        if (submitBtn) submitBtn.disabled = false;
        if (resultEl) resultEl.textContent = err.message;
      });
    }, true);
  });
})();
