(function ($) {
	'use strict';

	var ajaxUrl = igiheCmt.ajaxUrl;
	var nonce   = igiheCmt.nonce;

	// -------------------------------------------------------------------------
	// Test target DB connection
	// -------------------------------------------------------------------------

	$('#igihe-cmt-test-db').on('click', function () {
		var $btn    = $(this);
		var $result = $('#igihe-cmt-test-db-result');
		var data    = {
			action:   'igihe_comments_test_db',
			nonce:    nonce,
			host:     $('#igh_cmt_host').val(),
			port:     $('#igh_cmt_port').val(),
			name:     $('#igh_cmt_name').val(),
			user:     $('#igh_cmt_user').val(),
			password: $('#igh_cmt_pass').val(),
			prefix:   $('#igh_cmt_prefix').val(),
		};

		$btn.prop('disabled', true);
		$result.text('Testing…').css('color', '#50575e');

		$.post(ajaxUrl, data, function (resp) {
			if (resp.success) {
				$result.text('✓ ' + resp.data.message).css('color', '#00733a');
			} else {
				$result.text('✗ ' + (resp.data || 'Connection failed.')).css('color', '#d63638');
			}
		}).fail(function () {
			$result.text('✗ Request failed.').css('color', '#d63638');
		}).always(function () {
			$btn.prop('disabled', false);
		});
	});

	// -------------------------------------------------------------------------
	// Test source (Commentics) connection
	// -------------------------------------------------------------------------

	$('#igihe-cmt-test-source').on('click', function () {
		var $btn    = $(this);
		var $result = $('#igihe-cmt-test-source-result');
		var data    = {
			action:   'igihe_comments_test_source',
			nonce:    nonce,
			host:     $('#igh_src_host').val(),
			port:     $('#igh_src_port').val(),
			name:     $('#igh_src_name').val(),
			user:     $('#igh_src_user').val(),
			password: $('#igh_src_pass').val(),
			prefix:   $('#igh_src_prefix').val(),
		};

		$btn.prop('disabled', true);
		$result.text('Testing…').css('color', '#50575e');

		$.post(ajaxUrl, data, function (resp) {
			if (resp.success) {
				$result.text('✓ ' + resp.data.message).css('color', '#00733a');
			} else {
				$result.text('✗ ' + (resp.data || 'Connection failed.')).css('color', '#d63638');
			}
		}).fail(function () {
			$result.text('✗ Request failed.').css('color', '#d63638');
		}).always(function () {
			$btn.prop('disabled', false);
		});
	});

	// -------------------------------------------------------------------------
	// Import flow
	// -------------------------------------------------------------------------

	var importRunning = false;

	function setImportUI(running) {
		importRunning = running;
		$('#igihe-cmt-import-start').text(running ? 'Importing…' : 'Start import').prop('disabled', running);
		$('#igihe-cmt-import-stop').toggle(running);
	}

	function updateProgress(imported, total) {
		var pct = total > 0 ? Math.min(100, Math.round(imported / total * 100)) : 0;
		$('#igihe-cmt-progress-bar').css('width', pct + '%');
		$('#igihe-cmt-progress-label').text(imported.toLocaleString() + ' / ' + total.toLocaleString() + ' imported (' + pct + '%)');
		$('#igihe-cmt-import-progress').show();
	}

	function runBatch() {
		if (!importRunning) return;

		$.post(ajaxUrl, { action: 'igihe_comments_import_batch', nonce: nonce }, function (resp) {
			if (!resp.success) {
				showImportError(resp.data || 'Batch failed.');
				setImportUI(false);
				return;
			}

			var d = resp.data;
			updateProgress(d.imported, d.total);

			if (d.done) {
				setImportUI(false);
				$('#igihe-cmt-import-done-msg').text(
					'Import complete. ' + d.imported.toLocaleString() + ' imported, ' +
					d.skipped.toLocaleString() + ' skipped, ' + d.failed.toLocaleString() + ' failed.'
				);
				$('#igihe-cmt-import-done').show();
			} else {
				// Next batch after short pause to be kind to the server
				setTimeout(runBatch, 300);
			}
		}).fail(function () {
			showImportError('Network error during batch. Refresh and resume.');
			setImportUI(false);
		});
	}

	$('#igihe-cmt-import-start').on('click', function () {
		$('#igihe-cmt-import-done').hide();
		$('#igihe-cmt-import-error').hide();

		var batchSize = parseInt($('#igh_import_batch').val(), 10) || 200;

		// Start the import
		$.post(ajaxUrl, {
			action:     'igihe_comments_import_start',
			nonce:      nonce,
			batch_size: batchSize,
		}, function (resp) {
			if (!resp.success) {
				showImportError(resp.data || 'Could not start import.');
				return;
			}

			var d = resp.data;
			setImportUI(true);
			updateProgress(0, d.total);
			runBatch();
		}).fail(function () {
			showImportError('Could not start import. Check source credentials.');
		});
	});

	$('#igihe-cmt-import-stop').on('click', function () {
		setImportUI(false);
		$.post(ajaxUrl, { action: 'igihe_comments_import_stop', nonce: nonce });
	});

	function showImportError(msg) {
		$('#igihe-cmt-import-error-msg').text(msg);
		$('#igihe-cmt-import-error').show();
	}

	// Resume if import was running when page loaded
	(function checkResumeOnLoad() {
		$.post(ajaxUrl, { action: 'igihe_comments_import_status', nonce: nonce }, function (resp) {
			if (resp.success && resp.data && resp.data.running) {
				setImportUI(true);
				updateProgress(resp.data.imported || 0, resp.data.total || 0);
				runBatch();
			}
		});
	}());

	// -------------------------------------------------------------------------
	// Moderation actions
	// -------------------------------------------------------------------------

	$(document).on('click', '.igihe-cmt-mod-btn', function () {
		var $btn    = $(this);
		var $wrap   = $btn.closest('.igihe-cmt-mod-actions');
		var $row    = $btn.closest('tr');
		var id      = parseInt($wrap.data('id'), 10);
		var action  = $btn.data('action');

		$wrap.find('.igihe-cmt-mod-btn').prop('disabled', true);
		$row.addClass('igihe-cmt-row-fading');

		$.post(ajaxUrl, {
			action: 'igihe_comments_moderate',
			nonce:  nonce,
			id:     id,
			mod_action: action,
		}, function (resp) {
			if (resp.success) {
				$row.fadeOut(300, function () { $(this).remove(); });
			} else {
				$row.removeClass('igihe-cmt-row-fading');
				$wrap.find('.igihe-cmt-mod-btn').prop('disabled', false);
				alert('Action failed: ' + (resp.data || 'Unknown error.'));
			}
		}).fail(function () {
			$row.removeClass('igihe-cmt-row-fading');
			$wrap.find('.igihe-cmt-mod-btn').prop('disabled', false);
		});
	});

})(jQuery);
