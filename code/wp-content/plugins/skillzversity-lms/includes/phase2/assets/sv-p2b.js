/* Skillzversity LMS Phase 2B — learning interactions (vanilla JS, no jQuery) */
(function () {
	'use strict';
	if (typeof svP2B === 'undefined') return;

	function api(path, options) {
		options = options || {};
		options.headers = options.headers || {};
		options.headers['X-WP-Nonce'] = svP2B.nonce;
		options.credentials = 'same-origin';
		return fetch(svP2B.restUrl + path, options).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (data) {
				if (!res.ok) {
					var msg = (data && data.message) ? data.message : svP2B.i18n.error;
					var err = new Error(msg);
					err.data = data;
					throw err;
				}
				return data;
			});
		});
	}

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text != null) n.textContent = text;
		return n;
	}

	/* ---------------- Drip lock badges in the player sidebar ---------------- */
	document.querySelectorAll('[data-sv-p2-locked]').forEach(function (link) {
		var badge = el('span', 'sv-p2-lock-badge', '🔒');
		badge.title = svP2B.i18n.locked + (link.getAttribute('data-sv-p2-unlock') ? ' · ' + link.getAttribute('data-sv-p2-unlock') : '');
		link.appendChild(badge);
		var li = link.closest('li');
		if (li) li.classList.add('is-locked');
	});

	/* ---------------- Live session join-state tick ---------------- */
	function tickLive() {
		var now = Math.floor(Date.now() / 1000);
		document.querySelectorAll('[data-sv-p2-live-session]').forEach(function (item) {
			var starts = parseInt(item.getAttribute('data-starts'), 10);
			var ends = parseInt(item.getAttribute('data-ends'), 10);
			var live = now >= starts - 600 && now <= ends;
			item.classList.toggle('is-live', live);
			item.classList.toggle('is-upcoming', !live && now <= ends);
			var pending = item.querySelector('[data-sv-p2-join-pending]');
			if (live && pending) {
				// Server rendered the pending state; reload once to get the join link.
				if (!item.getAttribute('data-sv-p2-reloaded')) {
					item.setAttribute('data-sv-p2-reloaded', '1');
					window.location.reload();
				}
			}
		});
	}
	if (document.querySelector('[data-sv-p2-live-session]')) {
		tickLive();
		setInterval(tickLive, 30000);
	}

	/* ---------------- Assignments ---------------- */
	document.querySelectorAll('[data-sv-p2-assignment]').forEach(function (section) {
		var form = section.querySelector('[data-sv-p2-assignment-form]');
		if (!form) return;
		var msg = section.querySelector('[data-sv-p2-assignment-msg]');
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = form.querySelector('button[type="submit"]');
			btn.disabled = true;
			msg.textContent = svP2B.i18n.sending;
			var fd = new FormData(form);
			fd.append('lesson_id', section.getAttribute('data-lesson'));
			api('assignments/submit', { method: 'POST', body: fd }).then(function (data) {
				msg.textContent = data.message || svP2B.i18n.saved;
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				msg.textContent = err.message;
				btn.disabled = false;
			});
		});
	});

	/* Instructor grading (frontend shortcode) */
	document.querySelectorAll('[data-sv-p2-grade-form]').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var msg = form.querySelector('.sv-p2-msg');
			var fd = new FormData(form);
			var payload = {
				submission_id: parseInt(fd.get('submission_id'), 10),
				score: parseFloat(fd.get('score')),
				feedback: fd.get('feedback') || ''
			};
			api('assignments/grade', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(payload)
			}).then(function (data) {
				msg.textContent = data.message || svP2B.i18n.saved;
				var card = form.closest('[data-submission]');
				if (card) setTimeout(function () { card.remove(); }, 900);
			}).catch(function (err) { msg.textContent = err.message; });
		});
	});

	/* ---------------- Q&A ---------------- */
	document.querySelectorAll('[data-sv-p2-qa]').forEach(function (section) {
		var lessonId = section.getAttribute('data-lesson');
		var currentUser = parseInt(section.getAttribute('data-user'), 10);
		var canManage = section.getAttribute('data-manage') === '1';
		var threadsBox = section.querySelector('[data-sv-p2-qa-threads]');
		var askForm = section.querySelector('[data-sv-p2-qa-ask]');
		var askMsg = section.querySelector('[data-sv-p2-qa-msg]');

		function postNode(post, isReply) {
			var wrap = el('div', 'sv-p2-qa__post' + (isReply ? ' is-reply' : ''));
			wrap.setAttribute('data-post', post.id);
			var head = el('p', 'sv-p2-qa__head');
			head.appendChild(el('strong', '', post.author));
			if (post.is_instructor) head.appendChild(el('span', 'sv-p2-badge', 'Instructor'));
			head.appendChild(el('span', 'sv-muted', ' · ' + post.created_label));
			if (!isReply && post.resolved) head.appendChild(el('span', 'sv-p2-badge is-resolved', '✓ Resolved'));
			wrap.appendChild(head);
			var body = el('p', 'sv-p2-qa__body');
			body.textContent = post.body;
			wrap.appendChild(body);
			var actions = el('p', 'sv-p2-qa__actions');
			if (!isReply) {
				var replyBtn = el('button', 'sv-btn sv-btn--ghost sv-btn--sm', 'Reply');
				replyBtn.type = 'button';
				replyBtn.addEventListener('click', function () { toggleReply(wrap, post.id); });
				actions.appendChild(replyBtn);
				if (post.user_id === currentUser || canManage) {
					var resolveBtn = el('button', 'sv-btn sv-btn--ghost sv-btn--sm', post.resolved ? 'Reopen' : 'Mark resolved');
					resolveBtn.type = 'button';
					resolveBtn.addEventListener('click', function () {
						api('qa/' + post.id + '/resolve', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json' },
							body: JSON.stringify({ resolved: !post.resolved })
						}).then(load).catch(function (err) { askMsg.textContent = err.message; });
					});
					actions.appendChild(resolveBtn);
				}
			}
			if (post.user_id === currentUser || canManage) {
				var delBtn = el('button', 'sv-btn sv-btn--ghost sv-btn--sm', 'Delete');
				delBtn.type = 'button';
				delBtn.addEventListener('click', function () {
					if (!window.confirm(svP2B.i18n.confirmDel)) return;
					api('qa/' + post.id, { method: 'DELETE' }).then(load).catch(function (err) { askMsg.textContent = err.message; });
				});
				actions.appendChild(delBtn);
			}
			wrap.appendChild(actions);
			return wrap;
		}

		function toggleReply(wrap, parentId) {
			var existing = wrap.querySelector('[data-sv-p2-reply-form]');
			if (existing) { existing.remove(); return; }
			var form = el('form', 'sv-p2-qa__reply-form');
			form.setAttribute('data-sv-p2-reply-form', '');
			var ta = el('textarea');
			ta.name = 'body';
			ta.rows = 3;
			ta.placeholder = 'Write a reply…';
			form.appendChild(ta);
			var btn = el('button', 'sv-btn sv-btn--primary sv-btn--sm', 'Post reply');
			btn.type = 'submit';
			form.appendChild(btn);
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				btn.disabled = true;
				api('qa', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ lesson_id: parseInt(lessonId, 10), body: ta.value, parent_id: parentId })
				}).then(load).catch(function (err) { askMsg.textContent = err.message; btn.disabled = false; });
			});
			wrap.appendChild(form);
			ta.focus();
		}

		function load() {
			return api('qa?lesson_id=' + lessonId).then(function (data) {
				threadsBox.innerHTML = '';
				if (!data.threads || !data.threads.length) {
					threadsBox.appendChild(el('p', 'sv-muted', svP2B.i18n.askFirst));
					return;
				}
				data.threads.forEach(function (thread) {
					var t = el('div', 'sv-p2-qa__thread' + (thread.question.resolved ? ' is-resolved' : ''));
					t.appendChild(postNode(thread.question, false));
					(thread.replies || []).forEach(function (reply) { t.appendChild(postNode(reply, true)); });
					threadsBox.appendChild(t);
				});
			}).catch(function (err) {
				threadsBox.innerHTML = '';
				threadsBox.appendChild(el('p', 'sv-muted', err.message));
			});
		}

		askForm.addEventListener('submit', function (e) {
			e.preventDefault();
			var ta = askForm.querySelector('textarea[name="body"]');
			var btn = askForm.querySelector('button[type="submit"]');
			btn.disabled = true;
			askMsg.textContent = svP2B.i18n.sending;
			api('qa', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ lesson_id: parseInt(lessonId, 10), body: ta.value })
			}).then(function () {
				ta.value = '';
				askMsg.textContent = '';
				btn.disabled = false;
				load();
			}).catch(function (err) { askMsg.textContent = err.message; btn.disabled = false; });
		});

		load();
	});

	/* ---------------- Reviews ---------------- */
	document.querySelectorAll('[data-sv-p2-reviews]').forEach(function (section) {
		var form = section.querySelector('[data-sv-p2-review-form]');
		if (!form) return;
		var msg = section.querySelector('[data-sv-p2-review-msg]');
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var fd = new FormData(form);
			var btn = form.querySelector('button[type="submit"]');
			btn.disabled = true;
			msg.textContent = svP2B.i18n.sending;
			api('reviews', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					course_id: parseInt(section.getAttribute('data-course'), 10),
					rating: parseInt(fd.get('rating'), 10),
					title: fd.get('title') || '',
					body: fd.get('body') || ''
				})
			}).then(function (data) {
				msg.textContent = data.message || svP2B.i18n.saved;
				if (data.review && data.review.status === 'approved') {
					setTimeout(function () { window.location.reload(); }, 900);
				} else {
					btn.disabled = false;
				}
			}).catch(function (err) { msg.textContent = err.message; btn.disabled = false; });
		});
	});
})();
