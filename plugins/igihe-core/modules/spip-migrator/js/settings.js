/**
 * SPIP Migrator Settings JavaScript
 *
 * @package Igihe_Core_V3
 */

(function($) {
	'use strict';

	var pollers = {};
	var startTimes = {};
	var elapsedOffsets = {};
	var serverTimers = {};
	var serverSummaries = {};
	var entityStatuses = {};
	var elapsedTicker = null;
	var bulkRunning = false;

	$(document).ready(function() {
		initRubriqueMappingHandlers();
		initMigrationHandlers();
		initLogHandlers();
		initTestConnectionHandler();
		hydrateMigrationStatus();
		startElapsedTicker();
	});

	function initRubriqueMappingHandlers() {
		$('#save-rubrique-mapping').on('click', function(e) {
			e.preventDefault();
			saveRubriqueMapping();
		});

		$('#reset-rubrique-mapping').on('click', function(e) {
			e.preventDefault();

			if (!confirm('Are you sure you want to reset the rubrique mapping to defaults? This will overwrite your current configuration.')) {
				return;
			}

			resetRubriqueMapping();
		});

		$('#add-rubrique-row').on('click', function(e) {
			e.preventDefault();
			addRubriqueRow();
		});

		$('#rubrique-mapping-rows').on('click', '.delete-rubrique-row', function(e) {
			e.preventDefault();
			$(this).closest('tr').remove();
			refreshRubriqueRowNumbers();
			markMappingDirty();
		});

		$('#rubrique-mapping-rows').on('input change', 'input, select', function() {
			markMappingDirty();
		});

		refreshRubriqueRowNumbers();
	}

	function initMigrationHandlers() {
		$('.migrate-button').on('click', function(e) {
			e.preventDefault();
			triggerMigration($(this).data('entity'));
		});

		$('.pause-button').on('click', function(e) {
			e.preventDefault();
			triggerPauseResume($(this).data('entity'));
		});

		$('.purge-button').on('click', function(e) {
			e.preventDefault();
			triggerPurge($(this).data('entity'));
		});

		$('.extra-action-button').on('click', function(e) {
			e.preventDefault();
			triggerExtraAction($(this));
		});

		$('.view-failed').on('click', function(e) {
			e.preventDefault();
			triggerViewFailed($(this).data('entity'));
		});

		$('#igihe-refresh-migration-status').on('click', function(e) {
			e.preventDefault();
			location.reload();
		});

		$('#igihe-migrate-all').on('click', function(e) {
			e.preventDefault();
			triggerBulkMigration();
		});

		$('#igihe-purge-all').on('click', function(e) {
			e.preventDefault();
			triggerBulkPurge();
		});
	}

	function initLogHandlers() {
		if (!$('#activity-log-container').length) {
			return;
		}

		loadLogs();

		$('.log-tab-button').on('click', function(e) {
			e.preventDefault();
			var tab = $(this).data('tab');

			$('.log-tab-button').removeClass('active');
			$(this).addClass('active');

			$('.log-container').hide();
			if (tab === 'errors') {
				$('#error-log-container').show();
			} else {
				$('#activity-log-container').show();
			}
		});

		$('#igihe-clear-logs').on('click', function(e) {
			e.preventDefault();
			if (!confirm('Clear all migration logs?')) {
				return;
			}

			$.ajax({
				url: igiheSpipMigrator.ajaxUrl,
				type: 'POST',
				data: {
					action: 'igihe_clear_migration_logs',
					nonce: igiheSpipMigrator.nonce,
					log_type: 'all'
				},
				success: function(response) {
					if (response.success) {
						loadLogs();
					}
				}
			});
		});

		$('#igihe-copy-logs').on('click', function(e) {
			e.preventDefault();
			var $activeContainer = $('#activity-log-container').is(':visible')
				? $('#activity-log-container')
				: $('#error-log-container');
			var text = $activeContainer.text().trim();
			if (!text) {
				return;
			}

			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text);
				return;
			}

			var $temp = $('<textarea>').val(text).appendTo('body').select();
			try {
				document.execCommand('copy');
			} catch (err) {
				// no-op
			}
			$temp.remove();
		});
	}

	function initTestConnectionHandler() {
		$('#igihe-test-spip-connection').on('click', function(e) {
			e.preventDefault();

			var $result = $('#igihe-test-connection-result');
			var settings = {
				host: $('[name="igihe_spip_migrator_settings[spip_db_host]"]').val(),
				name: $('[name="igihe_spip_migrator_settings[spip_db_name]"]').val(),
				user: $('[name="igihe_spip_migrator_settings[spip_db_user]"]').val(),
				password: $('[name="igihe_spip_migrator_settings[spip_db_password]"]').val()
			};

			$result.text('Testing...').css('color', '#666');

			$.ajax({
				url: igiheSpipMigrator.ajaxUrl,
				type: 'POST',
				data: {
					action: 'igihe_test_spip_connection',
					nonce: igiheSpipMigrator.nonce,
					settings: settings
				},
				success: function(response) {
					if (response.success) {
						$result.text(response.data.message).css('color', '#00a32a');
					} else {
						$result.text(response.data.message || 'Connection failed.').css('color', '#d63638');
					}
				},
				error: function(xhr, status, error) {
					$result.text('Connection test failed: ' + error).css('color', '#d63638');
				}
			});
		});
	}

	function loadLogs() {
		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_get_migration_logs',
				nonce: igiheSpipMigrator.nonce
			},
			success: function(response) {
				if (!response.success) {
					return;
				}

				renderLogs($('#activity-log-container'), response.data.activity || []);
				renderLogs($('#error-log-container'), response.data.errors || []);
			}
		});
	}

	function renderLogs($container, entries) {
		if (!$container.length) {
			return;
		}

		if (!entries.length) {
			$container.html('<div style="color:#666;">No log entries.</div>');
			return;
		}

	var html = '';
	entries.forEach(function(entry) {
		var time = entry.time_ago ? entry.time_ago + ' ago' : entry.timestamp;
		html += '<div style="padding:8px 0; border-bottom:1px solid #e0e0e0;">';
		html += '<div style="font-size:11px; color:#999; margin-bottom:2px;">' + escapeHtml(time) + '</div>';
		html += '<div style="font-weight:600; font-size:12px;">' + escapeHtml(entry.entity_type) + ' · ' + escapeHtml(entry.action) + '</div>';
		html += '<div style="font-size:12px; color:#333; word-break: break-word;">' + escapeHtml(entry.message) + '</div>';
		html += buildLogDetails(entry.data || null);
		if (entry.elapsed) {
			html += '<div style="font-size:11px; color:#666;">Elapsed: ' + escapeHtml(entry.elapsed) + '</div>';
		}
		html += '</div>';
	});
		$container.html(html);
	}

	function buildLogDetails(data) {
		if (!data || typeof data !== 'object') {
			return '';
		}

		var details = [];
		var scalarKeys = {
			post_type: 'Post Type',
			status_entity: 'Status Entity',
			spip_id: 'SPIP ID',
			collision_count: 'Collision Count',
			failed_count: 'Failed Count',
			skipped: 'Skipped',
			total: 'Total',
			processed: 'Processed',
			migrated: 'Migrated'
		};

		Object.keys(scalarKeys).forEach(function(key) {
			if (typeof data[key] === 'undefined' || data[key] === null || data[key] === '') {
				return;
			}
			if (key === 'spip_id' && String(data[key]) === '0') {
				return;
			}
			details.push({
				label: scalarKeys[key],
				value: String(data[key])
			});
		});

		if (Array.isArray(data.spip_ids) && data.spip_ids.length) {
			details.push({
				label: 'SPIP IDs',
				value: formatSpipIds(data.spip_ids, 30)
			});
		}

		if (Array.isArray(data.errors) && data.errors.length) {
			details.push({
				label: 'Error Samples',
				value: formatErrorSamples(data.errors, 5)
			});
		}

		if (!details.length) {
			return '';
		}

		var html = '<div style="margin-top:5px; padding:6px 8px; background:#fff; border:1px solid #e0e0e0; border-radius:3px; font-size:11px; color:#50575e;">';
		details.forEach(function(detail) {
			html += '<div style="margin:2px 0; word-break: break-word;"><strong>' + escapeHtml(detail.label) + ':</strong> ' + escapeHtml(detail.value) + '</div>';
		});
		html += '</div>';

		return html;
	}

	function formatSpipIds(ids, limit) {
		var clean = ids
			.map(function(id) { return parseInt(id, 10); })
			.filter(function(id) { return !isNaN(id) && id > 0; });

		if (!clean.length) {
			return '';
		}

		var visible = clean.slice(0, limit);
		var suffix = clean.length > limit ? ' ... (+' + (clean.length - limit) + ' more)' : '';
		return visible.join(', ') + suffix;
	}

	function formatErrorSamples(errors, limit) {
		var visible = errors.slice(0, limit).map(function(item) {
			if (item && typeof item === 'object') {
				var prefix = item.spip_id ? ('#' + item.spip_id + ' ') : '';
				if (item.error) {
					return prefix + String(item.error);
				}
				return prefix + JSON.stringify(item);
			}
			return String(item);
		});

		var suffix = errors.length > limit ? ' ... (+' + (errors.length - limit) + ' more)' : '';
		return visible.join(' | ') + suffix;
	}

	function hydrateMigrationStatus() {
		$('.migrate-button').each(function() {
			var entity = $(this).data('entity');
			fetchProgress(entity, true);
		});
	}

	function saveRubriqueMapping() {
		var $button = $('#save-rubrique-mapping');
		var $statusDiv = $('#rubrique-mapping-status');

		$button.prop('disabled', true).text('Saving...');

		var rows = [];
		$('#rubrique-mapping-rows tr.rubrique-row').each(function() {
			var $row = $(this);
			rows.push({
				post_type: $row.find('.rubrique-post-type').val(),
				rubrique_id: $row.find('.rubrique-id').val(),
				spip_field: $row.find('.rubrique-spip-field').val(),
				spip_value: $row.find('.rubrique-spip-value').val()
			});
		});

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_save_rubrique_mapping',
				nonce: igiheSpipMigrator.nonce,
				rows: rows
			},
			success: function(response) {
				if (response.success) {
					showStatus($statusDiv, 'success', response.data.message || 'Mapping saved successfully');

					if (response.data.post_type_preview) {
						updatePostTypePreview(response.data.post_type_preview);
					}

					$button.css('background-color', '').css('border-color', '');
				} else {
					showStatus($statusDiv, 'error', response.data.message || 'Failed to save mapping');
				}
			},
			error: function(xhr, status, error) {
				showStatus($statusDiv, 'error', 'AJAX error: ' + error);
			},
			complete: function() {
				$button.prop('disabled', false).text('Save Mapping');
			}
		});
	}

	function addRubriqueRow() {
		var template = document.getElementById('rubrique-row-template');
		if (!template) {
			return;
		}
		var $newRow = $(template.content.cloneNode(true));
		$('#rubrique-mapping-rows').append($newRow);
		refreshRubriqueRowNumbers();
		markMappingDirty();
	}

	function refreshRubriqueRowNumbers() {
		$('#rubrique-mapping-rows tr.rubrique-row').each(function(index) {
			$(this).find('td:first').text(index + 1);
		});
	}

	function markMappingDirty() {
		$('#save-rubrique-mapping').css('background-color', '#d63638').css('border-color', '#d63638');
	}

	function getMigrationConfig(entity) {
		var map = {
			users: { action: 'igihe_migrate_users', failed_entity: 'user' },
			categories: { action: 'igihe_migrate_categories', failed_entity: 'category' },
			tags: { action: 'igihe_migrate_tags', failed_entity: 'tag' },
			advertisement: { action: 'igihe_migrate_articles', post_type: 'advertisement', failed_entity: 'article_advertisement' },
			opinion: { action: 'igihe_migrate_articles', post_type: 'opinion', failed_entity: 'article_opinion' },
			announcement: { action: 'igihe_migrate_articles', post_type: 'announcement', failed_entity: 'article_announcement' },
			advertorial: { action: 'igihe_migrate_articles', post_type: 'advertorial', failed_entity: 'article_advertorial' },
			'fact-of-the-day': { action: 'igihe_migrate_articles', post_type: 'fact-of-the-day', failed_entity: 'article_fact-of-the-day' },
			post: { action: 'igihe_migrate_articles', post_type: 'post', failed_entity: 'article_post' },
			bylines: { action: 'igihe_migrate_bylines', failed_entity: 'byline' },
			media: { action: 'igihe_migrate_media', failed_entity: 'media' },
			comments: { action: 'igihe_migrate_comments', failed_entity: 'comment' }
		};
		return map[entity] || null;
	}

	function triggerMigration(entity, options) {
		options = options || {};
		var config = getMigrationConfig(entity);
		if (!config) {
			return;
		}

		var $row = getRow(entity);
		var $status = $row.find('.migration-status-line');
		var isContinuation = !!options.continuation;

		setRowBusy($row, true);
		if (!isContinuation) {
			resetElapsed(entity);
			markStart(entity);
			showProgress($row, { processed: 0, total: 0, percent: 0 }, entity);
			$status.text('Starting migration...');
		}
		setPauseButtonState($row, 'running');
		startPolling(entity);

		var payload = {
			action: config.action,
			nonce: igiheSpipMigrator.nonce
		};

		if (config.post_type) {
			payload.post_type = config.post_type;
		}

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: payload,
			success: function(response) {
				if (response.success) {
					if (response.data && response.data.status === 'in_progress') {
						$status.text(response.data.message || 'Continuing migration...');
						setTimeout(function() {
							triggerMigration(entity, $.extend({}, options, { continuation: true }));
						}, 150);
						return;
					}
					if (response.data && response.data.status === 'paused') {
						$status.text(response.data.message || 'Migration paused.');
						setPauseButtonState($row, 'paused');
						markPause(entity);
						setRowBusy($row, false);
						if (options.onDone) {
							options.onDone(true, response);
						}
						return;
					}
					markPause(entity);
					updateElapsedOnComplete($row, entity, response.data);
					$status.text(response.data.message || 'Migration completed.');
					setPauseButtonState($row, 'hidden');
					stopPolling(entity);
					setRowBusy($row, false);
					if (options.onDone) {
						options.onDone(true, response);
						return;
					}
					setTimeout(function() {
						location.reload();
					}, 800);
				} else {
					markPause(entity);
					updateElapsedOnComplete($row, entity, response.data);
					$status.text(response.data.message || 'Migration failed.');
					setPauseButtonState($row, 'hidden');
					stopPolling(entity);
					setRowBusy($row, false);
					if (options.onDone) {
						options.onDone(false, response);
					}
				}
			},
			error: function(xhr, status, error) {
				markPause(entity);
				updateElapsedOnComplete($row, entity, null);
				var detail = 'Request failed.';
				if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					detail = xhr.responseJSON.data.message;
				} else if (xhr && xhr.status) {
					detail = 'HTTP ' + xhr.status + (error ? ' (' + error + ')' : '');
					if (xhr.status === 404 || xhr.status === 502 || xhr.status === 503 || xhr.status === 0) {
						detail += ' — likely a server timeout. Increase PHP max_execution_time or server timeout limits.';
					}
				} else if (status === 'timeout') {
					detail = 'Request timed out. The server may still be processing. Check PHP error logs.';
				} else if (status) {
					detail = status;
				}
				$status.text('Migration error: ' + detail);
				setPauseButtonState($row, 'hidden');
				stopPolling(entity);
				setRowBusy($row, false);
				if (options.onDone) {
					options.onDone(false, { success: false, error: error });
				}
			}
		});
	}

	function triggerPauseResume(entity) {
		var $row = getRow(entity);
		var $button = $row.find('.pause-button');
		var state = $button.data('state');
		var action = state === 'paused' ? 'igihe_resume_migration' : 'igihe_pause_migration';
		var $status = $row.find('.migration-status-line');

		$button.prop('disabled', true);
		$status.text(state === 'paused' ? 'Resuming migration...' : 'Pausing migration...');

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: action,
				nonce: igiheSpipMigrator.nonce,
				entity: entity
			},
			success: function(response) {
				$button.prop('disabled', false);
				if (!response.success) {
					$status.text(response.data.message || 'Pause/resume failed.');
					return;
				}

				if (state === 'paused') {
					setPauseButtonState($row, 'running');
					markStart(entity);
					triggerMigration(entity);
				} else {
					setPauseButtonState($row, 'paused');
					markPause(entity);
				}
			},
			error: function(xhr, status, error) {
				$button.prop('disabled', false);
				$status.text('Pause/resume error: ' + error);
			}
		});
	}

	function triggerPurge(entity, options) {
		options = options || {};
		var $row = getRow(entity);
		var $status = $row.find('.migration-status-line');

		if (!options.skipConfirm && !confirm('Purge all migrated records for this content type?')) {
			return;
		}

		setRowBusy($row, true);
		resetElapsed(entity);
		markStart(entity);
		showProgress($row, null, entity);
		$status.text('Purging...');

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_purge_migrated',
				nonce: igiheSpipMigrator.nonce,
				entity: entity
			},
			success: function(response) {
				if (response.success) {
					markPause(entity);
					$status.text(response.data.message || 'Purge completed.');
					if (options.onDone) {
						options.onDone(true, response);
						setRowBusy($row, false);
						return;
					}
					setTimeout(function() {
						location.reload();
					}, 600);
				} else {
					markPause(entity);
					$status.text(response.data.message || 'Purge failed.');
					if (options.onDone) {
						options.onDone(false, response);
					}
				}
				setRowBusy($row, false);
			},
			error: function(xhr, status, error) {
				markPause(entity);
				$status.text('Purge error: ' + error);
				setRowBusy($row, false);
				if (options.onDone) {
					options.onDone(false, { success: false, error: error });
				}
			}
		});
	}

	function getBulkMigrationOrder() {
		return [
			'users',
			'categories',
			'tags',
			'advertisement',
			'opinion',
			'announcement',
			'advertorial',
			'fact-of-the-day',
			'post',
			'bylines',
			'media',
			'comments'
		];
	}

	function getBulkPurgeOrder() {
		return [
			'comments',
			'media',
			'bylines',
			'post',
			'fact-of-the-day',
			'advertorial',
			'announcement',
			'opinion',
			'advertisement',
			'tags',
			'categories',
			'users'
		];
	}

	function getSpipCount(entity) {
		var $row = getRow(entity);
		if (!$row.length) {
			return 0;
		}

		var raw = $.trim($row.find('.spip-count').first().text() || '0');
		raw = raw.replace(/,/g, '');
		var count = parseInt(raw, 10);
		return isNaN(count) ? 0 : count;
	}

	function getMigratedCount(entity) {
		var $row = getRow(entity);
		if (!$row.length) {
			return 0;
		}

		var raw = $.trim($row.find('.wp-migrated-count').first().text() || '0');
		raw = raw.replace(/,/g, '');
		var count = parseInt(raw, 10);
		return isNaN(count) ? 0 : count;
	}

	function runBulkSequence(entities, runner, done) {
		var index = 0;

		function next(stop, payload) {
			if (stop) {
				done(false, payload || null);
				return;
			}

			if (index >= entities.length) {
				done(true, null);
				return;
			}

			var entity = entities[index++];
			var $row = getRow(entity);
			if (!$row.length) {
				next();
				return;
			}

			runner(entity, function(shouldContinue, payload) {
				if (shouldContinue === false) {
					next(true, payload);
					return;
				}
				next(false, payload);
			});
		}

		next(false, null);
	}

	function setBulkBusy(busy) {
		bulkRunning = busy;
		$('#igihe-migrate-all, #igihe-purge-all, #igihe-refresh-migration-status').prop('disabled', busy);
	}

	function triggerBulkMigration() {
		if (bulkRunning) {
			return;
		}

		if (!confirm('Migrate all content types from Phase 1 through Phase 4?')) {
			return;
		}

		setBulkBusy(true);

		runBulkSequence(getBulkMigrationOrder(), function(entity, done) {
			if (getSpipCount(entity) <= 0) {
				done(true, { skipped: true, entity: entity });
				return;
			}

			triggerMigration(entity, {
				skipReload: true,
				onDone: function(success, response) {
					done(success !== false, { entity: entity, response: response });
				}
			});
		}, function(success, payload) {
			setBulkBusy(false);
			if (success === false) {
				var entity = payload && payload.entity ? payload.entity : 'migration';
				alert('Bulk migration stopped at ' + entity + '. Fix that phase before continuing.');
				return;
			}
			location.reload();
		});
	}

	function triggerBulkPurge() {
		if (bulkRunning) {
			return;
		}

		if (!confirm('Purge all migrated records from Phase 3 back to Phase 1?')) {
			return;
		}

		setBulkBusy(true);

		runBulkSequence(getBulkPurgeOrder(), function(entity, done) {
			if (getMigratedCount(entity) <= 0) {
				done(true, { skipped: true, entity: entity });
				return;
			}

			triggerPurge(entity, {
				skipConfirm: true,
				onDone: function(success, response) {
					if (response && response.success && response.data && parseInt(response.data.total || 0, 10) === 0) {
						done(true, { skipped: true, entity: entity, response: response });
						return;
					}
					done(success !== false, { entity: entity, response: response });
				}
			});
		}, function(success, payload) {
			setBulkBusy(false);
			if (success === false) {
				var entity = payload && payload.entity ? payload.entity : 'purge';
				alert('Bulk purge stopped at ' + entity + '. Fix that phase before continuing.');
				return;
			}
			location.reload();
		});
	}

	function triggerViewFailed(entity) {
		var config = getMigrationConfig(entity);
		if (!config || !config.failed_entity) {
			return;
		}

		var $row = getRow(entity);
		var $status = $row.find('.migration-status-line');
		$status.text('Loading failed records...');

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_get_failed_records',
				nonce: igiheSpipMigrator.nonce,
				entity: config.failed_entity
			},
			success: function(response) {
				if (response.success) {
					var failed = response.data.failed || [];
					if (failed.length === 0) {
						$status.text('No failed records.');
						return;
					}
					$status.text('Failed records: ' + failed.length);
					renderFailedRecords($row, failed);
				} else {
					$status.text(response.data.message || 'Failed to load records.');
				}
			},
			error: function(xhr, status, error) {
				$status.text('Failed records error: ' + error);
			}
		});
	}

	function triggerExtraAction($button) {
		var action = $button.data('action');
		var entity = $button.data('entity');
		var $row = getRow(entity);
		var $status = $row.find('.migration-status-line');

		if (!action) {
			return;
		}

		$button.prop('disabled', true);

		if (action === 'finalize_media_guids') {
			$status.text('Finalizing media URLs...');
		} else {
			$status.text('Running action...');
		}

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: action === 'finalize_media_guids' ? 'igihe_finalize_media_guids' : action,
				nonce: igiheSpipMigrator.nonce
			},
			success: function(response) {
				if (response.success) {
					$status.text(response.data.message || 'Action completed.');
					setTimeout(function() {
						location.reload();
					}, 800);
				} else {
					$status.text(response.data.message || 'Action failed.');
				}
			},
			error: function(xhr, status, error) {
				$status.text('Action error: ' + error);
			},
			complete: function() {
				$button.prop('disabled', false);
			}
		});
	}

	function renderFailedRecords($row, failed) {
		var $container = $row.find('.failed-records');
		if (!$container.length) {
			$container = $('<div class="failed-records" style="margin-top:8px; max-height:160px; overflow:auto; background:#f7f7f7; border:1px solid #e0e0e0; padding:8px; font-size:11px; font-family: Courier, monospace;"></div>');
			$row.find('.migration-status-details').append($container);
		}

	var html = '<div style="font-weight:600; margin-bottom:6px;">Failed Records</div>';
	failed.forEach(function(item) {
		html += '<div style="margin-bottom:4px;">#' + escapeHtml(item.spip_id) + ' — ' + escapeHtml(item.error) + '</div>';
	});

		$container.html(html).show();
	}

	function fetchProgress(entity, initial) {
		var $row = getRow(entity);
		if (!$row.length) {
			return;
		}

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_get_migration_stats',
				nonce: igiheSpipMigrator.nonce,
				entity: entity
			},
			success: function(response) {
				if (!response.success) {
					return;
				}

					var status = response.data.status || (startTimes[entity] ? 'in_progress' : 'pending');
					entityStatuses[entity] = status;
					var progress = response.data.progress || null;
				if (!progress && status === 'in_progress') {
					progress = { processed: 0, total: 1, percent: 0 };
				}
				serverSummaries[entity] = response.data.summary || null;
				serverTimers[entity] = response.data.timer || null;
				updateStatusFromStats($row, entity, status, progress);

				if (status === 'in_progress') {
					if (!pollers[entity]) {
						startPolling(entity);
					}
					if (!startTimes[entity] && !elapsedOffsets[entity]) {
						markStart(entity);
					}
					if (progress && progress.stage === 'Purging') {
						setPauseButtonState($row, 'hidden');
					} else {
						setPauseButtonState($row, 'running');
					}
				} else if (status === 'paused') {
					stopPolling(entity);
					markPause(entity);
					setPauseButtonState($row, 'paused');
				} else {
					stopPolling(entity);
					markPause(entity);
					updateElapsedOnComplete($row, entity, progress);
					setPauseButtonState($row, 'hidden');
				}
			},
			error: function() {
				if (!initial) {
					stopPolling(entity);
				}
			}
		});
	}

	function updateStatusFromStats($row, entity, status, progress) {
		var $status = $row.find('.migration-status-line');
		var summary = serverSummaries[entity] || null;
		if (status === 'completed') {
			if (summary && summary.skipped) {
				$status.text('Migration completed with skips: ' + summary.skipped + '.');
			} else {
				$status.text('Migration completed.');
			}
		} else if (status === 'failed') {
			$status.text('Migration failed.');
		} else if (status === 'paused') {
			$status.text('Migration paused.');
		} else if (status === 'in_progress') {
			if (progress && progress.stage) {
				$status.text(progress.stage + '...');
			} else {
				$status.text('Migration in progress...');
			}
		} else {
			$status.text('');
		}

		if (status === 'pending') {
			clearElapsedState(entity);
			progress = null;
		}

		if (!progress && summary && typeof summary.processed !== 'undefined' && (status === 'completed' || status === 'failed')) {
			progress = summary;
		}
		showProgress($row, progress, entity, status);
	}

	function showProgress($row, progress, entity, status) {
		var $container = $row.find('.migration-progress-container');
		var $bar = $row.find('.migration-progress-bar');
		var $text = $row.find('.migration-progress-text');
		var $processed = $row.find('.migration-processed');
		var $label = $processed.find('strong');
		var $elapsed = $row.find('.migration-elapsed');
		var processed = 0;
		var total = 0;
		var percent = 0;

		if (progress) {
			processed = parseInt(progress.processed, 10) || 0;
			total = parseInt(progress.total, 10) || 0;
			percent = parseFloat(progress.percent) || 0;
		}

		if (progress) {
			$container.show();
			$bar.css('width', percent + '%');
			$text.text(percent + '%');
			$processed.show();
			if ($label.length) {
				$label.text(progress.stage ? 'Stage:' : 'Processed:');
			}
			$processed.find('.processed-count').text(processed);
			$processed.find('.total-count').text(total);
		} else {
			$container.hide();
			$processed.hide();
		}

		var elapsedMs = entity ? getElapsed(entity) : 0;
		if (status !== 'pending' && elapsedMs > 0) {
			$elapsed.show();
			$elapsed.find('.elapsed-time').text(formatElapsed(elapsedMs));
		} else {
			$elapsed.hide();
		}
	}

	function startPolling(entity) {
		if (pollers[entity]) {
			return;
		}
		pollers[entity] = setInterval(function() {
			fetchProgress(entity, false);
		}, 3000);
	}

	function stopPolling(entity) {
		if (pollers[entity]) {
			clearInterval(pollers[entity]);
			delete pollers[entity];
		}
	}

	function startElapsedTicker() {
		if (elapsedTicker) {
			return;
		}
		elapsedTicker = setInterval(updateElapsedDisplays, 1000);
	}

	function updateElapsedDisplays() {
		$('tr[data-entity]').each(function() {
			var $row = $(this);
			var entity = $row.data('entity');
			if (!entity) {
				return;
			}
			var status = entityStatuses[entity] || 'pending';
			var elapsedMs = getElapsed(entity);
			var $elapsed = $row.find('.migration-elapsed');
			if (status !== 'pending' && elapsedMs > 0) {
				$elapsed.show();
				$elapsed.find('.elapsed-time').text(formatElapsed(elapsedMs));
			} else {
				$elapsed.hide();
			}
		});
	}

	function setPauseButtonState($row, state) {
		var $button = $row.find('.pause-button');
		if (!$button.length) {
			return;
		}

		if (state === 'running') {
			$button.text('Pause').data('state', 'running').show();
		} else if (state === 'paused') {
			$button.text('Resume').data('state', 'paused').show();
		} else {
			$button.data('state', '').hide();
		}
	}

	function setRowBusy($row, busy) {
		$row.find('.migrate-button, .purge-button').prop('disabled', busy);
	}

	function getRow(entity) {
		return $('tr[data-entity="' + entity + '"]');
	}

	function markStart(entity) {
		startTimes[entity] = Date.now();
	}

	function markPause(entity) {
		if (startTimes[entity]) {
			elapsedOffsets[entity] = (elapsedOffsets[entity] || 0) + (Date.now() - startTimes[entity]);
			delete startTimes[entity];
		}
	}

	function resetElapsed(entity) {
		delete startTimes[entity];
		delete elapsedOffsets[entity];
		delete serverTimers[entity];
		delete serverSummaries[entity];
		delete entityStatuses[entity];
	}

	function clearElapsedState(entity) {
		delete startTimes[entity];
		delete elapsedOffsets[entity];
		delete serverTimers[entity];
	}

	function getElapsed(entity) {
		if (startTimes[entity]) {
			var localTotal = elapsedOffsets[entity] || 0;
			localTotal += (Date.now() - startTimes[entity]);
			return localTotal;
		}

		var timer = serverTimers[entity];
		if (timer) {
			var elapsedSeconds = parseInt(timer.elapsed, 10) || 0;
			var startedAt = parseInt(timer.started_at, 10) || 0;
			if (startedAt) {
				var nowSeconds = Math.floor(Date.now() / 1000);
				elapsedSeconds += Math.max(0, nowSeconds - startedAt);
			}
			return elapsedSeconds * 1000;
		}

		var total = elapsedOffsets[entity] || 0;
		if (startTimes[entity]) {
			total += (Date.now() - startTimes[entity]);
		}
		return total;
	}

	function formatElapsed(ms) {
		var seconds = Math.floor(ms / 1000);
		var minutes = Math.floor(seconds / 60);
		var hours = Math.floor(minutes / 60);
		seconds = seconds % 60;
		minutes = minutes % 60;

		if (hours > 0) {
			return hours + 'h ' + minutes + 'm';
		}
		if (minutes > 0) {
			return minutes + 'm ' + seconds + 's';
		}
		return seconds + 's';
	}

	function updateElapsedOnComplete($row, entity, data) {
		var progress = null;
		if (data && typeof data.processed !== 'undefined') {
			var processed = parseInt(data.processed, 10) || 0;
			var total = parseInt(data.total, 10) || 0;
			var percent = total > 0 ? Math.round((processed / total) * 100) : 0;
			progress = { processed: processed, total: total, percent: percent };
		}
		showProgress($row, progress, entity);
	}

	function resetRubriqueMapping() {
		var $button = $('#reset-rubrique-mapping');
		var $statusDiv = $('#rubrique-mapping-status');

		$button.prop('disabled', true).text('Resetting...');

		$.ajax({
			url: igiheSpipMigrator.ajaxUrl,
			type: 'POST',
			data: {
				action: 'igihe_reset_rubrique_mapping',
				nonce: igiheSpipMigrator.nonce
			},
			success: function(response) {
				if (response.success) {
					showStatus($statusDiv, 'success', response.data.message || 'Mapping reset to defaults');

					if (response.data.post_type_preview) {
						updatePostTypePreview(response.data.post_type_preview);
					}

					setTimeout(function() {
						location.reload();
					}, 1000);
				} else {
					showStatus($statusDiv, 'error', response.data.message || 'Failed to reset mapping');
				}
			},
			error: function(xhr, status, error) {
				showStatus($statusDiv, 'error', 'AJAX error: ' + error);
			},
			complete: function() {
				$button.prop('disabled', false).text('Reset to Defaults');
			}
		});
	}

	function updatePostTypePreview(preview) {
		if (!preview) {
			return;
		}

		Object.keys(preview).forEach(function(postType) {
			var count = parseInt(preview[postType], 10) || 0;
			$('#post-type-preview .post-type-count[data-type="' + postType + '"]').text(count.toLocaleString());
		});
	}

	function escapeHtml(value) {
		return String(value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/\"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function showStatus($container, type, message) {
		var bgColor = type === 'success' ? '#d4edda' : '#f8d7da';
		var borderColor = type === 'success' ? '#28a745' : '#dc3545';
		var textColor = type === 'success' ? '#155724' : '#721c24';

		$container.html(
			'<div style="padding: 10px 15px; margin: 10px 0; background: ' + bgColor + '; border-left: 4px solid ' + borderColor + '; color: ' + textColor + ';">' +
			message +
			'</div>'
		);

		if (type === 'success') {
			setTimeout(function() {
				$container.fadeOut(function() {
					$container.empty().show();
				});
			}, 5000);
		}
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

	$(function () {
		initConfirmForms();
	});

})(jQuery);
