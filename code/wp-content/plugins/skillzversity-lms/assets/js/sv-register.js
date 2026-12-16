/* Skillzversity registration form: show/hide password toggles. */
(function () {
	'use strict';
	var toggles = document.querySelectorAll('[data-sv-toggle-pass]');
	toggles.forEach(function (btn) {
		btn.addEventListener('click', function () {
			var input = document.getElementById(btn.getAttribute('data-sv-toggle-pass'));
			if (!input) {
				return;
			}
			var show = input.type === 'password';
			input.type = show ? 'text' : 'password';
			btn.setAttribute('aria-pressed', show ? 'true' : 'false');
			btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
			input.focus();
		});
	});
})();
