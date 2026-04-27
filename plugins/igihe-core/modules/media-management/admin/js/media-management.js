(function ($) {
	'use strict';

	var state = {
		activeRunId: 0,
		afterRollbackMode: null,
		monitorTimer: null,
	};

	function setStatus(text) {
		$('#igihe-media-progress-text').text(text || '');
	}

	function setProgress(processed, total) {
		var pct = total > 0 ? Math.min(100, Math.round((processed / total) * 100)) : 100;
		$('#igihe-media-progress-fill').css('width', pct + '%');
	}

	function extractErrorMessage(response, fallback) {
		if (response && response.data) {
			if (typeof response.data.message === 'string' && response.data.message) {
				return response.data.message;
			}
			if (typeof response.data === 'string' && response.data) {
				return response.data;
			}
		}
		return fallback;
	}

	function extractAjaxError(jqXHR, fallback) {
		if (jqXHR && jqXHR.responseJSON) {
			return extractErrorMessage(jqXHR.responseJSON, fallback);
		}
		return fallback;
	}

	function buttonLoading($btn, loading) {
		if (!$btn || !$btn.length) {
			return;
		}
		if (loading) {
			if (!$btn.data('defaultText')) {
				$btn.data('defaultText', $btn.text());
			}
			$btn.prop('disabled', true).text(igiheMediaManagement.i18n.working || 'Working...');
		} else {
			$btn.prop('disabled', false).text($btn.data('defaultText') || $btn.text());
		}
	}

	function startRun(mode, $btn) {
		buttonLoading($btn, true);
		setStatus('Starting ' + mode + ' run. Background processing will continue if this tab is closed...');
		setProgress(0, 100);

		$.post(igiheMediaManagement.ajaxUrl, {
			action: 'igihe_media_start_run',
			nonce: igiheMediaManagement.nonce,
			mode: mode
		}).done(function (response) {
			if (!response || !response.success || !response.data || !response.data.run) {
				setStatus(extractErrorMessage(response, igiheMediaManagement.i18n.runFailed || 'Run failed.'));
				buttonLoading($btn, false);
				return;
			}

			state.activeRunId = parseInt(response.data.run.id, 10) || 0;
			if (state.activeRunId > 0) {
				monitorRunLoop(state.activeRunId, $btn, true);
			} else {
				setStatus('Run could not be started.');
				buttonLoading($btn, false);
			}
		}).fail(function (jqXHR) {
			setStatus(extractAjaxError(jqXHR, igiheMediaManagement.i18n.runFailed || 'Run failed.'));
			buttonLoading($btn, false);
		});
	}

	function startRollback(sourceRunId, $btn, afterRollbackMode) {
		buttonLoading($btn, true);
		setStatus('Starting rollback run. Background processing will continue if this tab is closed...');
		state.afterRollbackMode = afterRollbackMode || null;

		$.post(igiheMediaManagement.ajaxUrl, {
			action: 'igihe_media_start_rollback',
			nonce: igiheMediaManagement.nonce,
			source_run_id: sourceRunId || 0
		}).done(function (response) {
			if (!response || !response.success || !response.data || !response.data.run) {
				setStatus(extractErrorMessage(response, igiheMediaManagement.i18n.runFailed || 'Rollback failed.'));
				buttonLoading($btn, false);
				return;
			}

			state.activeRunId = parseInt(response.data.run.id, 10) || 0;
			if (state.activeRunId > 0) {
				monitorRunLoop(state.activeRunId, $btn, true);
			} else {
				setStatus('Rollback could not be started.');
				buttonLoading($btn, false);
			}
		}).fail(function (jqXHR) {
			setStatus(extractAjaxError(jqXHR, igiheMediaManagement.i18n.runFailed || 'Rollback failed.'));
			buttonLoading($btn, false);
		});
	}

	function processRunLoop(runId, $originBtn) {
		$.post(igiheMediaManagement.ajaxUrl, {
			action: 'igihe_media_process_run',
			nonce: igiheMediaManagement.nonce,
			run_id: runId
		}).done(function (response) {
			if (!response || !response.success || !response.data || !response.data.run) {
				setStatus(extractErrorMessage(response, igiheMediaManagement.i18n.runFailed || 'Run failed.'));
				buttonLoading($originBtn, false);
				return;
			}

			var run = response.data.run;
			setProgress(parseInt(run.processed_items || 0, 10), parseInt(run.total_items || 0, 10));
			setStatus(
				run.run_type + ' #' + run.id + ': ' + run.processed_items + '/' + run.total_items +
				' | success=' + run.success_items + ' | failed=' + run.failed_items +
				' | status=' + run.status
			);

			if (!response.data.done) {
				window.setTimeout(function () {
					processRunLoop(runId, $originBtn);
				}, 900);
				return;
			}

			buttonLoading($originBtn, false);
			setStatus((run.message || igiheMediaManagement.i18n.runCompleted || 'Run completed.') + ' Refreshing...');

			if (state.afterRollbackMode) {
				var mode = state.afterRollbackMode;
				state.afterRollbackMode = null;
				window.setTimeout(function () {
					startRun(mode, $('#igihe-media-reroll-last'));
				}, 300);
				return;
			}

			window.setTimeout(function () {
				window.location.reload();
			}, 800);
		}).fail(function (jqXHR) {
			setStatus(extractAjaxError(jqXHR, igiheMediaManagement.i18n.runFailed || 'Run failed.'));
			buttonLoading($originBtn, false);
		});
	}

	function monitorRunLoop(runId, $originBtn, kick) {
		window.clearTimeout(state.monitorTimer);

		$.post(igiheMediaManagement.ajaxUrl, {
			action: kick ? 'igihe_media_process_run' : 'igihe_media_get_run_status',
			nonce: igiheMediaManagement.nonce,
			run_id: runId
		}).done(function (response) {
			if (!response || !response.success) {
				setStatus(extractErrorMessage(response, igiheMediaManagement.i18n.runFailed || 'Run status check failed.'));
				buttonLoading($originBtn, false);
				return;
			}

			if (!response.data || !response.data.run) {
				buttonLoading($originBtn, false);
				setStatus('No active background run.');
				return;
			}

			var run = response.data.run;
			state.activeRunId = parseInt(run.id || 0, 10) || 0;
			setProgress(parseInt(run.processed_items || 0, 10), parseInt(run.total_items || 0, 10));
			setStatus(
				run.run_type + ' #' + run.id + ': ' + run.processed_items + '/' + run.total_items +
				' | success=' + run.success_items + ' | failed=' + run.failed_items +
				' | status=' + run.status + ' | background=active'
			);

			if (!response.data.done) {
				state.monitorTimer = window.setTimeout(function () {
					monitorRunLoop(runId, $originBtn, false);
				}, 5000);
				return;
			}

			buttonLoading($originBtn, false);
			setStatus((run.message || igiheMediaManagement.i18n.runCompleted || 'Run completed.') + ' Refreshing...');

			if (state.afterRollbackMode) {
				var mode = state.afterRollbackMode;
				state.afterRollbackMode = null;
				window.setTimeout(function () {
					startRun(mode, $('#igihe-media-reroll-last'));
				}, 300);
				return;
			}

			window.setTimeout(function () {
				window.location.reload();
			}, 1000);
		}).fail(function (jqXHR) {
			setStatus(extractAjaxError(jqXHR, igiheMediaManagement.i18n.runFailed || 'Run status check failed.'));
			buttonLoading($originBtn, false);
		});
	}

	function init() {
		$('#igihe-media-start-dry-run').on('click', function () {
			startRun('dry-run', $(this));
		});

		$('#igihe-media-start-execute').on('click', function () {
			startRun('execute', $(this));
		});

		$('#igihe-media-rollback-last').on('click', function () {
			startRollback(igiheMediaManagement.lastMigrationRunId || 0, $(this), null);
		});

		$('#igihe-media-reroll-last').on('click', function () {
			if (!window.confirm(igiheMediaManagement.i18n.confirmReroll || 'Proceed?')) {
				return;
			}
			startRollback(igiheMediaManagement.lastMigrationRunId || 0, $(this), 'execute');
		});

		$('.igihe-media-rollback-run').on('click', function () {
			var runId = parseInt($(this).data('run-id'), 10) || 0;
			if (runId <= 0) {
				return;
			}
			startRollback(runId, $(this), null);
		});

		if (igiheMediaManagement.activeRunId) {
			monitorRunLoop(parseInt(igiheMediaManagement.activeRunId, 10) || 0, null, false);
		}
	}

	$(init);
})(jQuery);
