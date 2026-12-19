/* Skillzversity LMS — vanilla JS (no jQuery). Progressive enhancement over REST + AJAX. */
(function () {
	'use strict';

	var cfg = window.svLms || {};
	var i18n = cfg.i18n || {};

	function rest(path, body) {
		return fetch(cfg.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify(body || {})
		}).then(function (r) {
			return r.json().then(function (data) {
				if (!r.ok) {
					var msg = (data && data.message) ? data.message : 'Request failed.';
					throw new Error(msg);
				}
				return data;
			});
		});
	}

	function esc(text) {
		var div = document.createElement('div');
		div.textContent = text == null ? '' : String(text);
		return div.innerHTML;
	}

	/* ---------------- Marketplace filter ---------------- */
	var searchInput = document.querySelector('[data-sv-search]');
	var catSelect = document.querySelector('[data-sv-category]');
	var grid = document.querySelector('[data-sv-grid]');
	var emptyNote = document.querySelector('[data-sv-empty]');

	function filterGrid() {
		if (!grid) return;
		var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
		var cat = catSelect ? catSelect.value : '';
		var visible = 0;
		grid.querySelectorAll('.sv-course-card').forEach(function (card) {
			var title = card.getAttribute('data-title') || '';
			var cats = card.getAttribute('data-categories') || '';
			var show = (!q || title.indexOf(q) !== -1) && (!cat || cats.split(',').indexOf(cat) !== -1);
			card.style.display = show ? '' : 'none';
			if (show) visible++;
		});
		if (emptyNote) emptyNote.hidden = visible !== 0;
	}
	if (searchInput) searchInput.addEventListener('input', filterGrid);
	if (catSelect) catSelect.addEventListener('change', filterGrid);

	/* ---------------- Enroll ---------------- */
	document.querySelectorAll('[data-sv-enroll]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var courseId = parseInt(btn.getAttribute('data-sv-enroll'), 10);
			var msg = btn.closest('.sv-card, .sv-course-landing, .sv-learn') ;
			var msgEl = document.querySelector('.sv-enroll-msg');
			btn.disabled = true;
			rest('enroll', { course_id: courseId }).then(function (data) {
				if (msgEl) msgEl.textContent = i18n.enrolled || 'Enrolled!';
				window.location.href = data.learn_url;
			}).catch(function (err) {
				btn.disabled = false;
				if (msgEl) msgEl.textContent = err.message;
				else alert(err.message);
			});
		});
	});

	/* ---------------- Mark complete ---------------- */
	document.querySelectorAll('[data-sv-complete]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var itemId = parseInt(btn.getAttribute('data-sv-complete'), 10);
			btn.disabled = true;
			rest('progress/complete', { item_id: itemId }).then(function (data) {
				var bar = document.querySelector('[data-sv-progress-bar]');
				var text = document.querySelector('[data-sv-progress-text]');
				if (bar) bar.style.width = data.percent + '%';
				if (text) text.textContent = data.percent + '% complete';
				var msgEl = document.querySelector('.sv-complete-msg');
				if (data.course_completed && data.certificate) {
					if (msgEl) msgEl.innerHTML = '🎉 Course complete! <a href="' + esc(data.certificate.url) + '">View your certificate (' + esc(data.certificate.code) + ')</a>';
				} else if (msgEl) {
					msgEl.textContent = '✓ Marked complete.';
				}
				btn.outerHTML = '<span class="sv-done-badge">✓ Completed</span>';
			}).catch(function (err) {
				btn.disabled = false;
				alert(err.message);
			});
		});
	});

	/* ---------------- Quiz submit ---------------- */
	document.querySelectorAll('[data-sv-quiz-form]').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var wrap = form.closest('[data-sv-quiz]');
			var quizId = parseInt(wrap.getAttribute('data-sv-quiz'), 10);
			var answers = {};
			form.querySelectorAll('[data-question-id]').forEach(function (fs) {
				var qid = fs.getAttribute('data-question-id');
				var type = fs.getAttribute('data-question-type');
				if (type === 'short') {
					var ta = fs.querySelector('textarea');
					answers[qid] = ta ? ta.value : '';
				} else {
					var checked = fs.querySelector('input[type="radio"]:checked');
					answers[qid] = checked ? checked.value : '';
				}
			});
			var resultEl = form.querySelector('.sv-quiz__result');
			var submitBtn = form.querySelector('button[type="submit"]');
			submitBtn.disabled = true;
			if (resultEl) resultEl.textContent = i18n.loading || 'Loading…';

			rest('quiz/submit', { quiz_id: quizId, answers: answers, submission_token: wrap.getAttribute('data-sv-quiz-token') || '' }).then(function (data) {
				// Fresh token for the next attempt; retries of THIS submit keep the old one.
				wrap.setAttribute('data-sv-quiz-token', 't' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
				(data.results || []).forEach(function (row) {
					var fs = form.querySelector('[data-question-id="' + row.id + '"]');
					if (!fs) return;
					var fb = fs.querySelector('.sv-quiz__feedback');
					if (!fb) return;
					fb.hidden = false;
					fb.className = 'sv-quiz__feedback ' + (row.correct ? 'is-correct' : 'is-incorrect');
					var text = row.pending ? (i18n.pendingReview || 'Awaiting review.') : ((row.correct ? (i18n.correct || 'Correct') : (i18n.incorrect || 'Not quite')) + ' (' + row.earned + '/' + row.points + ')');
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
				}
				submitBtn.disabled = false;
				if (data.progress) {
					var bar = document.querySelector('[data-sv-progress-bar]');
					var ptext = document.querySelector('[data-sv-progress-text]');
					if (bar) bar.style.width = data.progress.percent + '%';
					if (ptext) ptext.textContent = data.progress.percent + '% complete';
				}
			}).catch(function (err) {
				submitBtn.disabled = false;
				if (resultEl) resultEl.textContent = err.message;
			});
		});
	});

	/* ---------------- AI summary / explain ---------------- */
	document.querySelectorAll('[data-sv-ai]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var mode = btn.getAttribute('data-sv-ai');
			var lessonId = parseInt(btn.getAttribute('data-lesson'), 10);
			var out = document.querySelector('[data-sv-ai-output]');
			btn.disabled = true;
			if (out) out.textContent = i18n.loading || 'Loading…';
			rest('ai/summarize', { lesson_id: lessonId, mode: mode }).then(function (data) {
				if (out) out.textContent = data.text;
				btn.disabled = false;
			}).catch(function () {
				if (out) out.textContent = i18n.aiUnavailable || 'AI is unavailable right now.';
				btn.disabled = false;
			});
		});
	});

	/* ---------------- AI tutor chat ---------------- */
	var tutorSend = document.querySelector('[data-sv-tutor-send]');
	var tutorInput = document.querySelector('[data-sv-tutor-input]');
	var tutorLog = document.querySelector('[data-sv-tutor-log]');

	function tutorAsk() {
		if (!tutorInput || !tutorLog) return;
		var question = tutorInput.value.trim();
		if (!question) return;
		var lessonId = parseInt(tutorInput.getAttribute('data-lesson'), 10);
		var userMsg = document.createElement('div');
		userMsg.className = 'sv-tutor__msg sv-tutor__msg--user';
		userMsg.textContent = question;
		tutorLog.appendChild(userMsg);
		tutorInput.value = '';
		var aiMsg = document.createElement('div');
		aiMsg.className = 'sv-tutor__msg sv-tutor__msg--ai';
		aiMsg.textContent = i18n.loading || 'Loading…';
		tutorLog.appendChild(aiMsg);
		tutorLog.scrollTop = tutorLog.scrollHeight;
		rest('ai/tutor', { lesson_id: lessonId, question: question }).then(function (data) {
			aiMsg.textContent = data.answer;
			tutorLog.scrollTop = tutorLog.scrollHeight;
		}).catch(function () {
			aiMsg.textContent = i18n.aiUnavailable || 'AI is unavailable right now.';
		});
	}
	if (tutorSend) tutorSend.addEventListener('click', tutorAsk);
	if (tutorInput) tutorInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') tutorAsk(); });

	/* ---------------- AI outline (instructor) ---------------- */
	var outlineBtn = document.querySelector('[data-sv-outline-btn]');
	if (outlineBtn) {
		outlineBtn.addEventListener('click', function () {
			var topic = document.querySelector('[data-sv-outline-topic]').value.trim();
			var out = document.querySelector('[data-sv-outline-output]');
			if (!topic) return;
			outlineBtn.disabled = true;
			out.textContent = i18n.loading || 'Loading…';
			rest('ai/outline', { topic: topic, level: 'beginner' }).then(function (data) {
				var html = '';
				(data.outline || []).forEach(function (t) {
					html += '<h4>' + esc(t.title) + '</h4><ul>';
					(t.lessons || []).forEach(function (l) { html += '<li>' + esc(l) + '</li>'; });
					html += '</ul>';
				});
				out.innerHTML = html || esc(i18n.aiUnavailable || 'AI is unavailable right now.');
				outlineBtn.disabled = false;
			}).catch(function () {
				out.textContent = i18n.aiUnavailable || 'AI is unavailable right now.';
				outlineBtn.disabled = false;
			});
		});
	}

	/* ---------------- Curriculum builder (admin) ---------------- */
	var builder = document.getElementById('sv-curriculum-builder');
	if (builder) {
		var curriculum = [];
		var lessons = [];
		var quizzes = [];
		try { curriculum = JSON.parse(builder.getAttribute('data-curriculum') || '[]'); } catch (e) { curriculum = []; }
		try { lessons = JSON.parse(builder.getAttribute('data-lessons') || '[]'); } catch (e) { lessons = []; }
		try { quizzes = JSON.parse(builder.getAttribute('data-quizzes') || '[]'); } catch (e) { quizzes = []; }
		var topicsWrap = builder.querySelector('[data-sv-topics]');
		var hidden = builder.querySelector('[data-sv-curriculum-json]');

		function uid() { return 't' + Math.random().toString(36).slice(2, 10); }

		function sync() { hidden.value = JSON.stringify(curriculum); }

		function itemOptions(selectedId, type) {
			var list = type === 'quiz' ? quizzes : lessons;
			var html = '<option value="0">— New (type title below) —</option>';
			list.forEach(function (o) {
				html += '<option value="' + o.id + '"' + (parseInt(o.id, 10) === parseInt(selectedId, 10) ? ' selected' : '') + '>' + esc(o.title) + '</option>';
			});
			return html;
		}

		function render() {
			topicsWrap.innerHTML = '';
			curriculum.forEach(function (topic, ti) {
				var row = document.createElement('div');
				row.className = 'sv-topic-row';
				var itemsHtml = '';
				(topic.items || []).forEach(function (item, ii) {
					itemsHtml += '<div class="sv-item-row" data-ti="' + ti + '" data-ii="' + ii + '">' +
						'<select data-sv-item-type><option value="lesson"' + (item.type === 'lesson' ? ' selected' : '') + '>Lesson</option><option value="quiz"' + (item.type === 'quiz' ? ' selected' : '') + '>Quiz</option></select>' +
						'<select data-sv-item-id>' + itemOptions(item.id, item.type) + '</select>' +
						'<input type="text" data-sv-item-new placeholder="New title (if creating)" value="' + esc(item.new_title || '') + '">' +
						'<button type="button" class="button" data-sv-item-up>↑</button>' +
						'<button type="button" class="button" data-sv-item-remove>✕</button>' +
						'</div>';
				});
				row.innerHTML =
					'<div class="sv-topic-row__head"><input type="text" data-sv-topic-title value="' + esc(topic.title || '') + '" placeholder="Topic title">' +
					'<button type="button" class="button" data-sv-topic-up>↑</button>' +
					'<button type="button" class="button" data-sv-topic-remove>Remove topic</button></div>' +
					itemsHtml +
					'<button type="button" class="button" data-sv-add-item>+ Add lesson/quiz</button>';
				row.querySelector('[data-sv-topic-title]').addEventListener('input', function (e) { topic.title = e.target.value; sync(); });
				row.querySelector('[data-sv-topic-remove]').addEventListener('click', function () { curriculum.splice(ti, 1); render(); });
				row.querySelector('[data-sv-topic-up]').addEventListener('click', function () {
					if (ti > 0) { var t = curriculum[ti - 1]; curriculum[ti - 1] = curriculum[ti]; curriculum[ti] = t; render(); }
				});
				row.querySelector('[data-sv-add-item]').addEventListener('click', function () {
					topic.items = topic.items || [];
					topic.items.push({ type: 'lesson', id: 0, new_title: '' });
					render();
				});
				row.querySelectorAll('.sv-item-row').forEach(function (itemRow) {
					var ii = parseInt(itemRow.getAttribute('data-ii'), 10);
					itemRow.querySelector('[data-sv-item-type]').addEventListener('change', function (e) {
						topic.items[ii].type = e.target.value; topic.items[ii].id = 0; render();
					});
					itemRow.querySelector('[data-sv-item-id]').addEventListener('change', function (e) {
						topic.items[ii].id = parseInt(e.target.value, 10); sync();
					});
					itemRow.querySelector('[data-sv-item-new]').addEventListener('input', function (e) {
						topic.items[ii].new_title = e.target.value; sync();
					});
					itemRow.querySelector('[data-sv-item-remove]').addEventListener('click', function () {
						topic.items.splice(ii, 1); render();
					});
					itemRow.querySelector('[data-sv-item-up]').addEventListener('click', function () {
						if (ii > 0) { var t = topic.items[ii - 1]; topic.items[ii - 1] = topic.items[ii]; topic.items[ii] = t; render(); }
					});
				});
				topicsWrap.appendChild(row);
			});
			sync();
		}
		builder.querySelector('[data-sv-add-topic]').addEventListener('click', function () {
			curriculum.push({ id: uid(), title: '', items: [] });
			render();
		});
		render();
	}

	/* ---------------- Quiz builder (admin) ---------------- */
	var quizBuilder = document.getElementById('sv-quiz-builder');
	if (quizBuilder) {
		var questions = [];
		try { questions = JSON.parse(quizBuilder.getAttribute('data-questions') || '[]'); } catch (e) { questions = []; }
		var qWrap = quizBuilder.querySelector('[data-sv-questions]');
		var qHidden = quizBuilder.querySelector('[data-sv-questions-json]');

		function qid() { return 'q' + Math.random().toString(36).slice(2, 10); }
		function qSync() { qHidden.value = JSON.stringify(questions); }

		function renderQuestions() {
			qWrap.innerHTML = '';
			questions.forEach(function (q, qi) {
				var row = document.createElement('div');
				row.className = 'sv-question-row';
				var optionsHtml = '';
				if (q.type === 'mcq') {
					(q.options || []).forEach(function (opt, oi) {
						optionsHtml += '<div class="sv-option-row"><input type="radio" name="correct_' + qi + '" data-sv-correct value="' + oi + '"' + (parseInt(q.answer, 10) === oi ? ' checked' : '') + '><input type="text" data-sv-option data-oi="' + oi + '" value="' + esc(opt) + '" placeholder="Option"><button type="button" class="button" data-sv-option-remove data-oi="' + oi + '">✕</button></div>';
					});
					optionsHtml += '<button type="button" class="button" data-sv-option-add>+ Add option</button>';
				}
				var answerHtml = '';
				if (q.type === 'truefalse') {
					answerHtml = '<label>Correct answer <select data-sv-tf><option value="true"' + (q.answer === true ? ' selected' : '') + '>True</option><option value="false"' + (q.answer === false ? ' selected' : '') + '>False</option></select></label>';
				} else if (q.type === 'short') {
					answerHtml = '<label>Expected answer / key points <textarea data-sv-short-answer rows="2">' + esc(q.answer || '') + '</textarea></label>';
				}
				row.innerHTML =
					'<div class="sv-question-row__head"><strong>Question ' + (qi + 1) + '</strong>' +
					'<select data-sv-qtype><option value="mcq"' + (q.type === 'mcq' ? ' selected' : '') + '>Multiple choice</option><option value="truefalse"' + (q.type === 'truefalse' ? ' selected' : '') + '>True / False</option><option value="short"' + (q.type === 'short' ? ' selected' : '') + '>Short answer</option></select>' +
					'<label>Points <input type="number" data-sv-points min="1" value="' + (q.points || 1) + '" style="width:70px"></label>' +
					'<button type="button" class="button" data-sv-q-remove>Remove</button></div>' +
					'<label>Question <textarea data-sv-qtext rows="2">' + esc(q.question || '') + '</textarea></label>' +
					optionsHtml + answerHtml +
					'<label>Explanation <textarea data-sv-explanation rows="2">' + esc(q.explanation || '') + '</textarea></label>';

				row.querySelector('[data-sv-qtype]').addEventListener('change', function (e) {
					q.type = e.target.value;
					if (q.type === 'mcq') { q.options = q.options && q.options.length ? q.options : ['', '']; q.answer = 0; }
					if (q.type === 'truefalse') q.answer = true;
					if (q.type === 'short') q.answer = '';
					renderQuestions();
				});
				row.querySelector('[data-sv-qtext]').addEventListener('input', function (e) { q.question = e.target.value; qSync(); });
				row.querySelector('[data-sv-points]').addEventListener('input', function (e) { q.points = parseInt(e.target.value, 10) || 1; qSync(); });
				row.querySelector('[data-sv-explanation]').addEventListener('input', function (e) { q.explanation = e.target.value; qSync(); });
				row.querySelector('[data-sv-q-remove]').addEventListener('click', function () { questions.splice(qi, 1); renderQuestions(); });
				row.querySelectorAll('[data-sv-option]').forEach(function (input) {
					input.addEventListener('input', function (e) { q.options[parseInt(e.target.getAttribute('data-oi'), 10)] = e.target.value; qSync(); });
				});
				row.querySelectorAll('[data-sv-correct]').forEach(function (radio) {
					radio.addEventListener('change', function (e) { q.answer = parseInt(e.target.value, 10); qSync(); });
				});
				row.querySelectorAll('[data-sv-option-remove]').forEach(function (btn) {
					btn.addEventListener('click', function () { q.options.splice(parseInt(btn.getAttribute('data-oi'), 10), 1); renderQuestions(); });
				});
				var addOpt = row.querySelector('[data-sv-option-add]');
				if (addOpt) addOpt.addEventListener('click', function () { q.options.push(''); renderQuestions(); });
				var tf = row.querySelector('[data-sv-tf]');
				if (tf) tf.addEventListener('change', function (e) { q.answer = e.target.value === 'true'; qSync(); });
				var shortAns = row.querySelector('[data-sv-short-answer]');
				if (shortAns) shortAns.addEventListener('input', function (e) { q.answer = e.target.value; qSync(); });

				qWrap.appendChild(row);
			});
			qSync();
		}

		quizBuilder.querySelector('[data-sv-add-question]').addEventListener('click', function () {
			questions.push({ id: qid(), type: 'mcq', question: '', options: ['', ''], answer: 0, points: 1, explanation: '' });
			renderQuestions();
		});

		var aiQuizBtn = quizBuilder.querySelector('[data-sv-ai-quiz]');
		if (aiQuizBtn) {
			aiQuizBtn.addEventListener('click', function () {
				var msg = quizBuilder.querySelector('[data-sv-ai-quiz-msg]');
				var courseSelect = document.querySelector('select[name="sv_course_id"]');
				var courseId = courseSelect ? parseInt(courseSelect.value, 10) : 0;
				if (!courseId) { if (msg) msg.textContent = 'Select a course first, then generate from its first lesson.'; return; }
				aiQuizBtn.disabled = true;
				if (msg) msg.textContent = i18n.loading || 'Loading…';
				fetch(cfg.restUrl + 'courses/' + courseId, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
					.then(function (r) { return r.json(); })
					.then(function (course) {
						var firstLesson = 0;
						(course.curriculum || []).forEach(function (t) {
							(t.items || []).forEach(function (it) { if (!firstLesson && it.type === 'lesson') firstLesson = it.id; });
						});
						if (!firstLesson) throw new Error('No lesson found in this course yet.');
						return rest('ai/quiz-generate', { lesson_id: firstLesson, count: 5 });
					})
					.then(function (data) {
						(data.questions || []).forEach(function (q) { if (!q.id) q.id = qid(); questions.push(q); });
						renderQuestions();
						if (msg) msg.textContent = 'Added ' + (data.questions || []).length + ' AI questions — review before saving.';
						aiQuizBtn.disabled = false;
					})
					.catch(function (err) {
						if (msg) msg.textContent = err.message || (i18n.aiUnavailable || 'AI is unavailable right now.');
						aiQuizBtn.disabled = false;
					});
			});
		}
		renderQuestions();
	}
})();
