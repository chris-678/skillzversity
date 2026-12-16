/* Skillzversity LMS — player settings enforcement (progress, video gate,
   quiz stepping/timer, retake/complete-course, content protection).
   Complements sv-lms.js: mark-complete is intercepted here so the
   auto-load-next + manual-completion flows can run; quiz submission
   still goes through sv-lms.js (this file only steps/times the form). */
(function () {
	'use strict';
	var cfg = window.svPlayerSettings || {};
	var i18n = cfg.i18n || {};

	function ajax(action, data) {
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', cfg.nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) { return r.json(); }).then(function (res) {
			if (!res || !res.success) {
				throw new Error((res && res.data && res.data.message) || 'Request failed.');
			}
			return res.data;
		});
	}

	function esc(text) {
		var div = document.createElement('div');
		div.textContent = text == null ? '' : String(text);
		return div.innerHTML;
	}

	var learn = document.querySelector('.sv-learn');

	/* ---------------- Content protection ---------------- */
	if (cfg.protectContent && learn) {
		['contextmenu', 'copy', 'cut', 'selectstart', 'dragstart'].forEach(function (evt) {
			learn.addEventListener(evt, function (e) {
				var t = e.target;
				if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
				e.preventDefault();
			});
		});
	}

	/* ---------------- Mark complete (intercepted) ---------------- */
	function updateProgress(percent) {
		var bar = document.querySelector('[data-sv-progress-bar]');
		var text = document.querySelector('[data-sv-progress-text]');
		if (bar) bar.style.width = percent + '%';
		if (text) text.textContent = percent + '% complete';
	}

	function showCompleteCourseButton(courseId) {
		if (document.querySelector('[data-sv-complete-course]')) return;
		var actions = document.querySelector('.sv-learn__actions');
		if (!actions) return;
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'sv-btn sv-btn--primary';
		btn.setAttribute('data-sv-complete-course', courseId);
		btn.textContent = i18n.completeCourse || 'Complete course';
		actions.appendChild(btn);
	}

	// Capture phase on document so sv-lms.js's direct button handler never
	// runs for mark-complete (we own the full flow incl. next_url).
	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('[data-sv-complete]') : null;
		if (!btn) return;
		e.preventDefault();
		e.stopPropagation();
		if (btn.disabled) return;
		var itemId = parseInt(btn.getAttribute('data-sv-complete'), 10);
		btn.disabled = true;
		ajax('sv_mark_complete', { item_id: itemId }).then(function (data) {
			updateProgress(data.percent);
			var msgEl = document.querySelector('.sv-complete-msg');
			if (data.course_completed && data.certificate) {
				if (msgEl) msgEl.innerHTML = esc(i18n.courseComplete || 'Course complete!') + ' <a href="' + esc(data.certificate.url) + '">' + esc(i18n.viewCertificate || 'View your certificate') + ' (' + esc(data.certificate.code) + ')</a>';
			} else if (data.needs_manual_completion) {
				if (msgEl) msgEl.textContent = i18n.markedComplete || 'Marked complete.';
				var wrap = document.querySelector('[data-sv-course]');
				showCompleteCourseButton(wrap ? wrap.getAttribute('data-sv-course') : '');
			} else if (msgEl) {
				msgEl.textContent = i18n.markedComplete || 'Marked complete.';
			}
			btn.outerHTML = '<span class="sv-done-badge">✓ Completed</span>';
			// Unlock the Next button if strict locking hid it.
			var lockedNext = document.querySelector('.sv-btn--locked');
			if (lockedNext && data.next_url) {
				var a = document.createElement('a');
				a.className = 'sv-btn sv-btn--ghost';
				a.href = data.next_url;
				a.textContent = 'Next →';
				lockedNext.replaceWith(a);
			}
			if (cfg.autoLoadNext && data.next_url && !data.needs_manual_completion) {
				window.location.href = data.next_url;
			}
		}).catch(function (err) {
			btn.disabled = false;
			var msgEl = document.querySelector('.sv-complete-msg');
			if (msgEl) msgEl.textContent = err.message;
			else alert(err.message);
		});
	}, true);

	/* ---------------- Complete course / retake ---------------- */
	document.addEventListener('click', function (e) {
		var completeBtn = e.target.closest ? e.target.closest('[data-sv-complete-course]') : null;
		if (completeBtn) {
			var courseId = parseInt(completeBtn.getAttribute('data-sv-complete-course'), 10);
			completeBtn.disabled = true;
			ajax('sv_complete_course', { course_id: courseId }).then(function (data) {
				var msg = completeBtn.parentNode ? completeBtn.parentNode.querySelector('.sv-complete-course-msg') : null;
				var html = esc(i18n.courseComplete || 'Course complete!');
				if (data.certificate) html += ' <a href="' + esc(data.certificate.url) + '">' + esc(i18n.viewCertificate || 'View your certificate') + ' (' + esc(data.certificate.code) + ')</a>';
				if (msg) msg.innerHTML = html;
				completeBtn.remove();
				var completeMsg = document.querySelector('.sv-complete-msg');
				if (completeMsg) completeMsg.innerHTML = html;
			}).catch(function (err) {
				completeBtn.disabled = false;
				alert(err.message);
			});
			return;
		}
		var retakeBtn = e.target.closest ? e.target.closest('[data-sv-retake]') : null;
		if (retakeBtn) {
			if (!window.confirm(i18n.retakeConfirm || 'Retake this course? Your progress will be reset.')) return;
			var rcourseId = parseInt(retakeBtn.getAttribute('data-sv-retake'), 10);
			retakeBtn.disabled = true;
			ajax('sv_retake_course', { course_id: rcourseId }).then(function (data) {
				window.location.href = data.learn_url;
			}).catch(function (err) {
				retakeBtn.disabled = false;
				alert(err.message);
			});
		}
	});

	/* ---------------- Video progress + gate ---------------- */
	if (learn && cfg.videoControl) {
		var gateOn = learn.getAttribute('data-sv-video-gate') === '1';
		var required = parseInt(learn.getAttribute('data-sv-video-required') || '80', 10);
		var lessonId = parseInt(learn.getAttribute('data-sv-current-item') || '0', 10);
		var completeBtn = learn.querySelector('[data-sv-complete]');
		var hint = learn.querySelector('[data-sv-video-hint]');
		var lastSent = 0;
		var maxPct = parseFloat(learn.getAttribute('data-sv-video-pct') || '0');

		function applyGate() {
			if (!gateOn || !completeBtn) return;
			var met = maxPct >= required;
			completeBtn.disabled = !met;
			if (hint) {
				hint.hidden = met;
				if (!met) hint.textContent = (i18n.videoHint || 'Watch at least %1$d%% (you are at %2$d%%).').replace('%1$d', required).replace('%2$d', Math.floor(maxPct));
			}
		}
		applyGate();

		function report(pct) {
			if (!lessonId || !(pct > maxPct)) return;
			maxPct = Math.min(100, pct);
			applyGate();
			var now = Date.now();
			if (now - lastSent < 5000 && maxPct < required) return;
			lastSent = now;
			ajax('sv_video_progress', { lesson_id: lessonId, percent: maxPct.toFixed(2) }).then(function (data) {
				maxPct = Math.max(maxPct, parseFloat(data.percent));
				applyGate();
			}).catch(function () {});
		}

		var html5 = learn.querySelector('[data-sv-html5-video]');
		if (html5) {
			html5.addEventListener('timeupdate', function () {
				if (html5.duration > 0) report((html5.currentTime / html5.duration) * 100);
			});
			html5.addEventListener('ended', function () { report(100); });
		}

		// YouTube iframe API via postMessage (best effort).
		var yt = learn.querySelector('[data-sv-youtube]');
		if (yt) {
			var ytTimer = setInterval(function () {
				try {
					yt.contentWindow.postMessage(JSON.stringify({ event: 'listening', id: 'sv-player', channel: 'widget' }), '*');
					yt.contentWindow.postMessage(JSON.stringify({ event: 'command', func: 'getCurrentTime', args: [], id: 'sv-player', channel: 'widget' }), '*');
					yt.contentWindow.postMessage(JSON.stringify({ event: 'command', func: 'getDuration', args: [], id: 'sv-player', channel: 'widget' }), '*');
				} catch (err) {}
			}, 3000);
			var ytTime = 0, ytDur = 0;
			window.addEventListener('message', function (e) {
				if (!e.data || typeof e.data !== 'string') return;
				var msg;
				try { msg = JSON.parse(e.data); } catch (err) { return; }
				if (msg.event === 'infoDelivery' && msg.info) {
					if (typeof msg.info.currentTime === 'number') ytTime = msg.info.currentTime;
					if (typeof msg.info.duration === 'number' && msg.info.duration > 0) ytDur = msg.info.duration;
					if (ytDur > 0) report((ytTime / ytDur) * 100);
				}
			});
			window.addEventListener('beforeunload', function () { clearInterval(ytTimer); });
		}

		// Vimeo player events via postMessage (best effort).
		var vimeo = learn.querySelector('[data-sv-vimeo]');
		if (vimeo) {
			try {
				vimeo.contentWindow.postMessage(JSON.stringify({ method: 'addEventListener', value: 'timeupdate' }), '*');
			} catch (err) {}
			window.addEventListener('message', function (e) {
				if (!e.data || typeof e.data !== 'string') return;
				var msg;
				try { msg = JSON.parse(e.data); } catch (err) { return; }
				if (msg.event === 'timeupdate' && msg.data && msg.data.duration > 0) {
					report((msg.data.seconds / msg.data.duration) * 100);
				}
			});
		}
	}

	/* ---------------- Quiz stepping + timer + feedback hide ---------------- */
	document.querySelectorAll('[data-sv-quiz]').forEach(function (wrap) {
		var form = wrap.querySelector('[data-sv-quiz-form]');
		if (!form) return;
		var questions = Array.prototype.slice.call(form.querySelectorAll('[data-question-id]'));
		var stepped = wrap.getAttribute('data-sv-quiz-stepped') === '1' && questions.length > 1;
		var submitBtn = form.querySelector('[data-sv-quiz-submit]');
		var prevBtn = form.querySelector('[data-sv-quiz-prev]');
		var nextBtn = form.querySelector('[data-sv-quiz-next]');
		var stepLabel = form.querySelector('[data-sv-quiz-step-label]');
		var stepBar = form.querySelector('[data-sv-quiz-stepbar]');
		var current = 0;

		function showStep(idx) {
			current = Math.max(0, Math.min(questions.length - 1, idx));
			questions.forEach(function (q, i) { q.hidden = i !== current; });
			if (prevBtn) prevBtn.disabled = current === 0;
			if (nextBtn) nextBtn.hidden = current === questions.length - 1;
			if (submitBtn) submitBtn.hidden = current !== questions.length - 1;
			if (stepLabel) stepLabel.textContent = (i18n.questionOf || 'Question %1$d of %2$d').replace('%1$d', current + 1).replace('%2$d', questions.length);
			if (stepBar) stepBar.style.width = Math.round(((current + 1) / questions.length) * 100) + '%';
		}
		if (stepped) {
			showStep(0);
			if (prevBtn) prevBtn.addEventListener('click', function () { showStep(current - 1); });
			if (nextBtn) nextBtn.addEventListener('click', function () { showStep(current + 1); });
			// After grading, reveal every question's feedback.
			form.addEventListener('submit', function () {
				setTimeout(function () {
					questions.forEach(function (q) { q.hidden = false; });
					if (submitBtn) submitBtn.hidden = false;
				}, 50);
			});
		}

		// Timer.
		var limitSecs = parseInt(wrap.getAttribute('data-sv-quiz-time-limit') || '0', 10);
		var timerValue = wrap.querySelector('[data-sv-quiz-timer-value]');
		var expiredNote = wrap.querySelector('[data-sv-quiz-expired]');
		if (limitSecs > 0 && timerValue) {
			var remaining = limitSecs;
			var tick = setInterval(function () {
				remaining--;
				if (remaining <= 0) {
					clearInterval(tick);
					timerValue.textContent = '0:00';
					var mode = wrap.getAttribute('data-sv-quiz-expire-mode') || 'submit';
					if (mode === 'abandon') {
						form.querySelectorAll('input[type="radio"]').forEach(function (r) { r.checked = false; });
						form.querySelectorAll('textarea').forEach(function (t) { t.value = ''; });
						form.querySelectorAll('input,textarea,button').forEach(function (el) { el.disabled = true; });
						if (expiredNote) expiredNote.hidden = false;
					} else {
						var resultEl = form.querySelector('.sv-quiz__result');
						if (resultEl) resultEl.textContent = i18n.timeExpiredSubmit || 'Time expired — submitting…';
						if (form.requestSubmit) form.requestSubmit();
						else form.dispatchEvent(new Event('submit', { cancelable: true }));
					}
					return;
				}
				var m = Math.floor(remaining / 60), s = remaining % 60;
				timerValue.textContent = m + ':' + (s < 10 ? '0' : '') + s;
				if (remaining <= 30) timerValue.classList.add('is-low');
			}, 1000);
		}

		// Feedback auto-hide.
		var displaySecs = parseInt(wrap.getAttribute('data-sv-quiz-answer-display') || '0', 10);
		if (displaySecs > 0) {
			var resultEl2 = form.querySelector('.sv-quiz__result');
			var hideTimer = null;
			var observer = new MutationObserver(function () {
				var anyVisible = form.querySelector('.sv-quiz__feedback:not([hidden])');
				if (!anyVisible) return;
				clearTimeout(hideTimer);
				hideTimer = setTimeout(function () {
					form.querySelectorAll('.sv-quiz__feedback').forEach(function (fb) { fb.hidden = true; });
					if (resultEl2) resultEl2.hidden = true;
				}, displaySecs * 1000);
			});
			observer.observe(form, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'class'] });
		}
	});
})();
