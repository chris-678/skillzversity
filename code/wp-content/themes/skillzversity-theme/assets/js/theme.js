/**
 * Skillzversity theme script — vanilla, deferred, no dependencies.
 * Dark toggle, mobile drawer, sticky header state, reveal-on-scroll,
 * course filtering, FAQ behaviour, newsletter feedback, back-to-top.
 */
(function () {
	'use strict';

	var root = document.documentElement;

	/* ---------- Account menu ---------- */
	document.querySelectorAll('[data-account-menu]').forEach(function (menu) {
		var toggle = menu.querySelector('[data-account-toggle]');
		var dropdown = menu.querySelector('[data-account-dropdown]');
		if (!toggle || !dropdown) { return; }
		function close() {
			menu.classList.remove('open');
			dropdown.hidden = true;
			toggle.setAttribute('aria-expanded', 'false');
		}
		function open() {
			dropdown.hidden = false;
			menu.classList.add('open');
			toggle.setAttribute('aria-expanded', 'true');
		}
		toggle.addEventListener('click', function (e) {
			e.stopPropagation();
			if (dropdown.hidden) { open(); } else { close(); }
		});
		toggle.addEventListener('keydown', function (e) {
			if (e.key === 'ArrowDown' && dropdown.hidden) {
				e.preventDefault();
				open();
				var first = dropdown.querySelector('a');
				if (first) { first.focus(); }
			}
		});
		dropdown.addEventListener('keydown', function (e) {
			var items = Array.prototype.slice.call(dropdown.querySelectorAll('a'));
			var idx = items.indexOf(document.activeElement);
			if (e.key === 'ArrowDown' && idx > -1) {
				e.preventDefault();
				items[Math.min(idx + 1, items.length - 1)].focus();
			} else if (e.key === 'ArrowUp' && idx > -1) {
				e.preventDefault();
				if (idx === 0) { toggle.focus(); } else { items[idx - 1].focus(); }
			}
		});
		menu.addEventListener('focusout', function (e) {
			if (!menu.contains(e.relatedTarget)) { close(); }
		});
		document.addEventListener('click', function (e) {
			if (!menu.contains(e.target)) { close(); }
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !dropdown.hidden) { close(); toggle.focus(); }
		});
	});

	/* ---------- Dark / light toggle ---------- */
	function currentTheme() {
		return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
	}
	function syncToggleState() {
		var pressed = currentTheme() === 'dark';
		document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
			btn.setAttribute('aria-pressed', pressed ? 'true' : 'false');
		});
	}
	document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var next = currentTheme() === 'dark' ? 'light' : 'dark';
			root.setAttribute('data-theme', next);
			try { localStorage.setItem('sv-theme', next); } catch (e) { /* private mode */ }
			syncToggleState();
		});
	});
	/* Follow the OS when the visitor has not chosen explicitly. */
	if (window.matchMedia) {
		var mq = window.matchMedia('(prefers-color-scheme: dark)');
		var onSchemeChange = function (e) {
			var saved = null;
			try { saved = localStorage.getItem('sv-theme'); } catch (err) { saved = null; }
			if (!saved) {
				root.setAttribute('data-theme', e.matches ? 'dark' : 'light');
				syncToggleState();
			}
		};
		if (mq.addEventListener) { mq.addEventListener('change', onSchemeChange); }
		else if (mq.addListener) { mq.addListener(onSchemeChange); }
	}
	syncToggleState();

	/* ---------- Toast ---------- */
	var toast = document.querySelector('[data-toast]');
	var toastTimer = null;
	function showToast(message) {
		if (!toast) { return; }
		toast.textContent = message;
		toast.classList.add('show');
		window.clearTimeout(toastTimer);
		toastTimer = window.setTimeout(function () { toast.classList.remove('show'); }, 3800);
	}

	/* ---------- Mobile drawer ---------- */
	var drawer = document.getElementById('mobile-drawer');
	var openBtn = document.querySelector('[data-drawer-open]');
	function setDrawer(open) {
		document.body.classList.toggle('drawer-open', open);
		if (drawer) { drawer.setAttribute('aria-hidden', open ? 'false' : 'true'); }
		if (openBtn) { openBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
		if (open && drawer) {
			var first = drawer.querySelector('button, a');
			if (first) { first.focus(); }
		} else if (!open && openBtn) {
			openBtn.focus();
		}
	}
	if (openBtn) {
		openBtn.addEventListener('click', function () { setDrawer(true); });
	}
	document.querySelectorAll('[data-drawer-close]').forEach(function (el) {
		el.addEventListener('click', function () { setDrawer(false); });
	});
	document.addEventListener('keydown', function (e) {
		if (!document.body.classList.contains('drawer-open')) { return; }
		if (e.key === 'Escape') {
			setDrawer(false);
			return;
		}
		/* Focus trap: keep Tab inside the open drawer. */
		if (e.key === 'Tab' && drawer) {
			var focusable = Array.prototype.slice.call(
				drawer.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])')
			).filter(function (el) { return el.offsetParent !== null || el === document.activeElement; });
			if (!focusable.length) { return; }
			var first = focusable[0];
			var last = focusable[focusable.length - 1];
			if (e.shiftKey && document.activeElement === first) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && document.activeElement === last) {
				e.preventDefault();
				first.focus();
			} else if (!drawer.contains(document.activeElement)) {
				e.preventDefault();
				first.focus();
			}
		}
	});
	if (drawer) {
		drawer.querySelectorAll('a').forEach(function (link) {
			link.addEventListener('click', function () { setDrawer(false); });
		});
	}

	/* ---------- Sticky header state + back to top ---------- */
	var header = document.getElementById('site-header');
	var toTop = document.querySelector('[data-back-to-top]');
	var ticking = false;
	function onScroll() {
		var y = window.scrollY || window.pageYOffset || 0;
		if (header) { header.classList.toggle('scrolled', y > 8); }
		if (toTop) { toTop.classList.toggle('show', y > 600); }
		ticking = false;
	}
	window.addEventListener('scroll', function () {
		if (!ticking) {
			window.requestAnimationFrame(onScroll);
			ticking = true;
		}
	}, { passive: true });
	onScroll();
	if (toTop) {
		toTop.addEventListener('click', function () {
			window.scrollTo({ top: 0, behavior: 'smooth' });
		});
	}

	/* ---------- Reveal on scroll ---------- */
	var revealEls = document.querySelectorAll('[data-reveal]');
	if ('IntersectionObserver' in window && revealEls.length) {
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (entry.isIntersecting) {
					entry.target.classList.add('in');
					io.unobserve(entry.target);
				}
			});
		}, { threshold: 0, rootMargin: '0px 0px -5% 0px' });
		revealEls.forEach(function (el) { io.observe(el); });
		/* Failsafe: never leave content hidden if the observer misses. */
		setTimeout(function () {
			revealEls.forEach(function (el) { el.classList.add('in'); });
		}, 1600);
	} else {
		revealEls.forEach(function (el) { el.classList.add('in'); });
	}

	/* ---------- Course filtering (client-side) ---------- */
	var filterRoot = document.querySelector('[data-course-filter]');
	if (filterRoot) {
		var searchInput = filterRoot.querySelector('[data-filter-search]');
		var pills = filterRoot.querySelectorAll('[data-filter-pill]');
		var grid = document.querySelector('[data-course-grid]');
		var cards = grid ? Array.prototype.slice.call(grid.querySelectorAll('.course-card')) : [];
		var emptyBox = document.querySelector('[data-filter-empty]');
		var countEl = filterRoot.querySelector('[data-results-count]');
		var activeCat = '';

		/* Seed the active category from the server-rendered pill. */
		pills.forEach(function (pill) {
			if (pill.classList.contains('active')) {
				activeCat = pill.getAttribute('data-filter-pill') || '';
			}
		});

		function applyFilter() {
			var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
			var visible = 0;
			cards.forEach(function (card) {
				var title = card.getAttribute('data-title') || '';
				var cats = (card.getAttribute('data-category') || '').split(/\s+/);
				var matchesText = !q || title.indexOf(q) !== -1;
				var matchesCat = !activeCat || cats.indexOf(activeCat) !== -1;
				var show = matchesText && matchesCat;
				card.hidden = !show;
				if (show) { visible++; }
			});
			if (emptyBox) { emptyBox.hidden = visible !== 0; }
			if (grid) { grid.style.display = visible === 0 ? 'none' : ''; }
			if (countEl) {
				countEl.textContent = visible === cards.length
					? ''
					: visible + (visible === 1 ? ' course' : ' courses');
			}
		}

		if (searchInput) {
			var debounce = null;
			searchInput.addEventListener('input', function () {
				window.clearTimeout(debounce);
				debounce = window.setTimeout(applyFilter, 120);
			});
		}

		/* On the full archive, pills filter in place; on a category
		   page they are plain links to the other category. */
		var isFullArchive = pills.length > 0 && (pills[0].getAttribute('data-filter-pill') === '') &&
			document.body.classList.contains('post-type-archive-sv_course');
		pills.forEach(function (pill) {
			pill.addEventListener('click', function (e) {
				if (!isFullArchive) { return; }
				e.preventDefault();
				pills.forEach(function (p) { p.classList.remove('active'); });
				pill.classList.add('active');
				activeCat = pill.getAttribute('data-filter-pill') || '';
				applyFilter();
			});
		});

		var resetBtn = document.querySelector('[data-filter-reset]');
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				if (searchInput) { searchInput.value = ''; }
				pills.forEach(function (p) { p.classList.toggle('active', (p.getAttribute('data-filter-pill') || '') === ''); });
				activeCat = '';
				applyFilter();
				if (searchInput) { searchInput.focus(); }
			});
		}

		applyFilter();
	}

	/* ---------- FAQ: one open at a time ---------- */
	document.querySelectorAll('[data-faq]').forEach(function (list) {
		var items = list.querySelectorAll('.faq-item');
		items.forEach(function (item) {
			item.addEventListener('toggle', function () {
				if (item.open) {
					items.forEach(function (other) {
						if (other !== item) { other.open = false; }
					});
				}
			});
		});
	});

	/* ---------- Newsletter: real POST with instant feedback ---------- */
	document.querySelectorAll('[data-newsletter]').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			var input = form.querySelector('input[type="email"]');
			var msg = document.querySelector('[data-newsletter-msg]');
			if (!input || !input.value || input.value.indexOf('@') === -1) {
				return; /* Let native validation handle it. */
			}
			e.preventDefault();
			var thanks = (window.svTheme && window.svTheme.newsletterThanks) || 'You are on the list. Welcome to Skillzversity!';
			var invalid = (window.svTheme && window.svTheme.newsletterInvalid) || 'Please enter a valid email address.';
			var fd = new FormData(form);
			/* form.action is shadowed by the hidden input named "action". */
			fetch(form.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function (resp) {
					if (resp && resp.url && resp.url.indexOf('sv_subscribed=1') !== -1) {
						if (msg) { msg.textContent = thanks; }
						showToast(thanks);
						form.reset();
						return;
					}
					if (resp && resp.url && resp.url.indexOf('sv_subscribed=0') !== -1) {
						if (msg) { msg.textContent = invalid; }
						return;
					}
					form.submit(); /* Unexpected response: native POST shows the real result. */
				})
				.catch(function () { form.submit(); }); /* Native POST fallback. */
		});
	});

	/* ---------- Quiz option selection (progressive enhancement) ---------- */
	document.querySelectorAll('.sv-quiz').forEach(function (quiz) {
		quiz.querySelectorAll('.sv-quiz-option').forEach(function (option) {
			option.addEventListener('click', function () {
				var group = option.closest('.sv-quiz-options') || quiz;
				group.querySelectorAll('.sv-quiz-option').forEach(function (o) {
					o.classList.remove('selected');
				});
				option.classList.add('selected');
				var radio = option.querySelector('input[type="radio"]');
				if (radio) { radio.checked = true; }
			});
		});
	});

	/* ---------- Smooth in-page anchors (respect reduced motion) ---------- */
	var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	if (!reduceMotion) {
		document.querySelectorAll('a[href^="#"]').forEach(function (link) {
			link.addEventListener('click', function (e) {
				var id = link.getAttribute('href');
				if (id.length > 1) {
					var target = document.querySelector(id);
					if (target) {
						e.preventDefault();
						target.scrollIntoView({ behavior: 'smooth', block: 'start' });
						history.replaceState(null, '', id);
					}
				}
			});
		});
	}
})();

/* ---------- Articles nav dropdowns (progressive enhancement) ---------- */
(function () {
	'use strict';
	var chevron = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
	function addToggle(item, label) {
		var link = item.querySelector(':scope > a');
		var sub = item.querySelector(':scope > .sub-menu');
		if (!link || !sub) { return null; }
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'submenu-toggle';
		btn.innerHTML = chevron;
		btn.setAttribute('aria-expanded', 'false');
		btn.setAttribute('aria-haspopup', 'true');
		btn.setAttribute('aria-label', label + ': ' + link.textContent.trim());
		link.after(btn);
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var open = item.classList.toggle('open');
			btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		});
		return btn;
	}
	document.querySelectorAll('.primary-nav .menu-item-has-children').forEach(function (item) {
		var btn = addToggle(item, 'Toggle submenu');
		if (!btn) { return; }
		item.addEventListener('focusout', function (e) {
			if (!item.contains(e.relatedTarget)) {
				item.classList.remove('open');
				btn.setAttribute('aria-expanded', 'false');
			}
		});
		document.addEventListener('click', function (e) {
			if (!item.contains(e.target)) {
				item.classList.remove('open');
				btn.setAttribute('aria-expanded', 'false');
			}
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && item.classList.contains('open')) {
				item.classList.remove('open');
				btn.setAttribute('aria-expanded', 'false');
				btn.focus();
			}
		});
	});
	document.querySelectorAll('.drawer .menu-item-has-children').forEach(function (item) {
		addToggle(item, 'Toggle submenu');
	});
})();

/* ---------- Hub QA fixes (2026-12-24) ---------- */
(function () {
	'use strict';
	/* Chat input: give it a real label, not placeholder only (HUB-15). */
	function labelChatInput() {
		document.querySelectorAll('.sv-chat-input, .sv-chat-panel input[type="text"], .sv-chat-panel textarea').forEach(function (input) {
			if (!input.getAttribute('aria-label') && !input.id) {
				input.setAttribute('aria-label', 'Ask Skillzversity a question');
			}
		});
	}
	labelChatInput();
	setTimeout(labelChatInput, 1500);

	/* Courses category filters: collapsed behind a toggle on phones (HUB-8). */
	var toggle = document.querySelector('[data-filter-toggle]');
	var pills = document.getElementById('sv-category-filters');
	if (toggle && pills) {
		toggle.addEventListener('click', function () {
			var open = pills.classList.toggle('open');
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		});
	}
})();
