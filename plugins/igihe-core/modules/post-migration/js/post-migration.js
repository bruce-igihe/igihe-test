(function () {
	'use strict';

	function initConfirmForms() {
		document.addEventListener('submit', function (e) {
			var form = e.target.closest('form[data-confirm]');
			if (!form) {
				return;
			}
			var msg = form.getAttribute('data-confirm');
			if (msg && !window.confirm(msg)) {
				e.preventDefault();
				return;
			}
			var btn = form.querySelector('[type="submit"]');
			if (btn) {
				btn.disabled = true;
				btn.textContent = 'Working\u2026';
			}
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		initConfirmForms();
	});
})();
