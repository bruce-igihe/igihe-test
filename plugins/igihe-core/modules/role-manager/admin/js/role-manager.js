/* global jQuery */
(function ($) {
	'use strict';

	function initRoleSelect() {
		$('[data-rm-role-select]').on('change', function () {
			var $form = $(this).closest('form');
			if ($form.length) {
				$form.submit();
			}
		});
	}

	function initCapabilityFilter() {
		var $input = $('[data-rm-filter="caps"]');
		if (! $input.length) {
			return;
		}

		$input.on('input', function () {
			var query = $(this).val().toLowerCase();
			$('.rm-cap-item').each(function () {
				var text = $(this).text().toLowerCase();
				$(this).toggle(text.indexOf(query) !== -1);
			});
		});
	}

	function initGroupToggles() {
		$('.rm-cap-group').each(function () {
			var $group = $(this);
			$group.find('[data-rm-toggle]').on('click', function () {
				var action = $(this).data('rm-toggle');
				$group.find('input[type="checkbox"]').each(function () {
					if (this.disabled) {
						return;
					}
					this.checked = (action === 'on');
				});
				updateHighRisk();
			});
		});
	}

	function updateHighRisk() {
		var hasHigh = $('.rm-cap-item[data-risk="high"] input:checked').length > 0;
		var $panel = $('[data-rm-high-risk]');
		if (! $panel.length) {
			return;
		}
		$panel.toggleClass('is-hidden', !hasHigh);
	}

	function initHighRiskWatcher() {
		$(document).on('change', '.rm-cap-item input[type="checkbox"]', function () {
			updateHighRisk();
		});
		updateHighRisk();
	}

	function getDashboardParentToggles(parentSlug) {
		return $('.rm-menu-parent-toggle').filter(function () {
			return String($(this).attr('data-rm-menu-parent')) === String(parentSlug);
		});
	}

	function getDashboardChildToggles(parentSlug) {
		return $('.rm-menu-child-toggle').filter(function () {
			return String($(this).attr('data-rm-menu-child')) === String(parentSlug);
		});
	}

	function updateDashboardParentState(parentSlug) {
		var $parent = getDashboardParentToggles(parentSlug);
		var $children = getDashboardChildToggles(parentSlug);
		if (! $parent.length || ! $children.length) {
			return;
		}

		var total = $children.length;
		var checked = $children.filter(':checked').length;

		if (checked > 0 && checked < total) {
			$parent.prop('indeterminate', true);
			return;
		}

		$parent.prop('indeterminate', false);
	}

	function initDashboardMenuBulkToggles() {
		var $parents = $('.rm-menu-parent-toggle');
		if (! $parents.length) {
			return;
		}

		$parents.on('change', function () {
			var $parent = $(this);
			var parentSlug = $parent.attr('data-rm-menu-parent');
			var checked = $parent.is(':checked');
			getDashboardChildToggles(parentSlug).each(function () {
				this.checked = checked;
			});
			$parent.prop('indeterminate', false);
		});

		$('.rm-menu-child-toggle').on('change', function () {
			var parentSlug = $(this).attr('data-rm-menu-child');
			updateDashboardParentState(parentSlug);
		});

		$parents.each(function () {
			updateDashboardParentState($(this).attr('data-rm-menu-parent'));
		});
	}

	function initConfirmForms() {
		$(document).on('submit', 'form[data-confirm]', function (e) {
			var msg = $(this).data('confirm');
			if (msg && !window.confirm(msg)) {
				e.preventDefault();
				return false;
			}
			var $btn = $(this).find('[type="submit"]');
			$btn.prop('disabled', true).text('Working\u2026');
		});
	}

	function initConfirmLinks() {
		$(document).on('click', 'a[data-confirm]', function (e) {
			var msg = $(this).data('confirm');
			if (msg && !window.confirm(msg)) {
				e.preventDefault();
				return false;
			}
		});
	}

	$(function () {
		initRoleSelect();
		initCapabilityFilter();
		initGroupToggles();
		initHighRiskWatcher();
		initDashboardMenuBulkToggles();
		initConfirmForms();
		initConfirmLinks();
	});
})(jQuery);
