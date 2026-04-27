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
		var url = new URL(window.location.href);
		if (url.searchParams.has('nc_notice') || url.searchParams.has('nc_error')) {
			url.searchParams.delete('nc_notice');
			url.searchParams.delete('nc_error');
			url.searchParams.delete('nc_section');
			window.history.replaceState({}, document.title, url.toString());
		}

		initConfirmForms();
	});
})();
