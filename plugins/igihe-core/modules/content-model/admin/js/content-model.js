(function($) {
	'use strict';

	function bindMediaPicker() {
		$(document).on('click', '.igihe-media-select', function(event) {
			event.preventDefault();

			var $button = $(this);
			var target = $button.data('target');
			var libraryType = $button.data('library') || '';
			var $input = $('#' + target);

			if (!$input.length || typeof wp === 'undefined' || !wp.media) {
				return;
			}

			var frame = wp.media({
				title: $button.text(),
				button: { text: 'Use selected media' },
				multiple: false,
				library: libraryType ? { type: libraryType } : {}
			});

			frame.on('select', function() {
				var attachment = frame.state().get('selection').first().toJSON();
				if (!attachment || !attachment.id) {
					return;
				}

				$input.val(attachment.id).trigger('change');
				updateMediaField(target, attachment);
			});

			frame.open();
		});
	}

	function bindMediaClear() {
		$(document).on('click', '.igihe-media-clear', function(event) {
			event.preventDefault();

			var target = $(this).data('target');
			var $input = $('#' + target);
			if ($input.length) {
				$input.val('').trigger('change');
			}

			updateMediaField(target, null);
		});
	}

	function updateMediaField(target, attachment) {
		var $field = $('.igihe-media-field[data-name="' + target + '"]');
		if (!$field.length) {
			return;
		}

		var $display = $('#' + target + '_display');
		var $current = $field.find('.igihe-media-current');
		var $preview = $field.find('.igihe-media-preview');

		if (!attachment || !attachment.id) {
			$display.val('');
			$current.text('No attachment selected.');
			$preview.empty();
			return;
		}

		$display.val('#' + attachment.id);

		if (attachment.url) {
			var title = attachment.title || 'View current attachment';
			$current.html(
				'<a href="' + escapeHtml(attachment.url) + '" target="_blank" rel="noopener noreferrer">' +
					escapeHtml(title) +
				'</a>'
			);
		} else {
			$current.text('Attachment selected.');
		}

		if (attachment.type === 'image' && attachment.sizes) {
			var thumb = attachment.sizes.thumbnail ? attachment.sizes.thumbnail.url : attachment.url;
			if (thumb) {
				$preview.html('<img class="igihe-media-thumb" src="' + escapeHtml(thumb) + '" alt="" />');
			}
		} else {
			$preview.empty();
		}
	}

	function escapeHtml(value) {
		return String(value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function initPostLimitRules() {
		var $tableBody = $('#igihe-post-limit-rules-body');
		if (!$tableBody.length) {
			return;
		}

		function reindexRows() {
			$tableBody.find('tr.igihe-post-limit-rule-row').each(function(index) {
				$(this).find('input, select, textarea').each(function() {
					var $field = $(this);
					var name = $field.attr('name');
					if (!name) {
						return;
					}
					$field.attr('name', name.replace(/post_limit_rules\[\d+\]/, 'post_limit_rules[' + index + ']'));
				});
			});
		}

		function syncRowState($row) {
			var mode = $row.find('.igihe-post-limit-match-mode').val();
			var action = $row.find('.igihe-post-limit-action').val();
			var $terms = $row.find('.igihe-post-limit-term-ids');
			var $fallback = $row.find('.igihe-post-limit-fallback-term');

			var disableTerms = (mode === 'all_terms');
			$terms.prop('disabled', disableTerms);
			if (disableTerms) {
				$terms.val('');
			}

			var needsFallback = (action === 'move_to_term');
			$fallback.prop('disabled', !needsFallback);
			if (!needsFallback) {
				$fallback.val('');
			}
		}

		function syncAllRows() {
			$tableBody.find('tr.igihe-post-limit-rule-row').each(function() {
				syncRowState($(this));
			});
		}

		$('#igihe-add-post-limit-rule').on('click', function(e) {
			e.preventDefault();
			var $last = $tableBody.find('tr.igihe-post-limit-rule-row:last');
			if (!$last.length) {
				return;
			}

			var $clone = $last.clone();
			$clone.find('input[type="checkbox"][name$="[enabled]"]').prop('checked', true);
			$clone.find('select.igihe-post-limit-match-mode').val('all_terms');
			$clone.find('select.igihe-post-limit-action').val('draft_post');
			$clone.find('.igihe-post-limit-term-ids').val('');
			$clone.find('.igihe-post-limit-fallback-term').val('');
			$clone.find('input[name$="[limit]"]').val('1');
			$tableBody.append($clone);
			reindexRows();
			syncRowState($clone);
		});

		$tableBody.on('click', '.igihe-remove-post-limit-rule', function(e) {
			e.preventDefault();
			if ($tableBody.find('tr.igihe-post-limit-rule-row').length <= 1) {
				return;
			}
			$(this).closest('tr.igihe-post-limit-rule-row').remove();
			reindexRows();
		});

		$tableBody.on('change', '.igihe-post-limit-match-mode, .igihe-post-limit-action', function() {
			syncRowState($(this).closest('tr.igihe-post-limit-rule-row'));
		});

		syncAllRows();
		reindexRows();
	}

	function initPsImport() {
		var $btn = $('#igihe-ps-import-start');
		if (!$btn.length) {
			return;
		}

		var $wrap  = $('#igihe-ps-import-progress-wrap');
		var $bar   = $('#igihe-ps-import-bar');
		var $label = $('#igihe-ps-import-label');
		var running = false;

		function setProgress(done, total) {
			var pct = total > 0 ? Math.round((done / total) * 100) : 0;
			$bar.css('width', pct + '%').attr('aria-valuenow', pct);
			$label.text('Importing\u2026 ' + done.toLocaleString() + ' / ' + total.toLocaleString() + ' (' + pct + '%)');
		}

		function runBatch() {
			$.ajax({
				url: igihePsImport.ajaxUrl,
				type: 'POST',
				data: { action: 'igihe_ps_import_batch', nonce: igihePsImport.nonce },
				success: function(resp) {
					if (!resp.success) {
						$label.text('Error: ' + (resp.data && resp.data.message ? resp.data.message : 'Unknown error.'));
						$btn.prop('disabled', false).text('Retry Import');
						running = false;
						return;
					}
					setProgress(resp.data.processed, resp.data.total);
					if (resp.data.done) {
						$label.text('Import complete. Reloading\u2026');
						setTimeout(function() { window.location.reload(); }, 1200);
					} else {
						runBatch();
					}
				},
				error: function() {
					$label.text('Request failed. Click to retry.');
					$btn.prop('disabled', false).text('Resume Import');
					running = false;
				}
			});
		}

		$btn.on('click', function() {
			if (running) {
				return;
			}
			running = true;
			$btn.prop('disabled', true).text('Importing\u2026');
			$wrap.show();
			$bar.css('width', '0%');
			$label.text('Starting\u2026');

			$.ajax({
				url: igihePsImport.ajaxUrl,
				type: 'POST',
				data: { action: 'igihe_ps_import_start', nonce: igihePsImport.nonce },
				success: function(resp) {
					if (!resp.success) {
						$label.text('Error: ' + (resp.data && resp.data.message ? resp.data.message : 'Could not start import.'));
						$btn.prop('disabled', false).text('Import PS from SPIP');
						running = false;
						return;
					}
					setProgress(0, resp.data.total);
					runBatch();
				},
				error: function() {
					$label.text('Request failed.');
					$btn.prop('disabled', false).text('Import PS from SPIP');
					running = false;
				}
			});
		});
	}

	function initPsMappingSelect() {
		function initBylineAutocomplete($input) {
			if (!$input.length || $input.data('igiheAutocompleteReady')) {
				return;
			}

			var $wrap = $input.closest('.igihe-ps-existing-wrap');
			var $idField = $wrap.find('.igihe-ps-existing-id');
			if (!$idField.length || typeof $.fn.autocomplete !== 'function' || typeof igihePsImport === 'undefined') {
				return;
			}

			if ($input.val().trim() !== '' && parseInt($idField.val(), 10) > 0) {
				$input.data('selectedName', $input.val().trim());
			}

			$input.autocomplete({
				minLength: 1,
				delay: 180,
				source: function(request, response) {
					$.ajax({
						url: igihePsImport.ajaxUrl,
						type: 'GET',
						dataType: 'json',
						data: {
							action: 'igihe_ps_search_bylines',
							nonce: igihePsImport.bylineSearchNonce,
							q: request.term
						},
						success: function(resp) {
							if (!resp || !resp.success || !resp.data || !$.isArray(resp.data.items)) {
								response([]);
								return;
							}

							response($.map(resp.data.items, function(item) {
								var title = String(item.label || '');
								var count = parseInt(item.count, 10);
								return {
									label: count > 0 ? title + ' (' + count + ')' : title,
									value: title,
									bylineId: parseInt(item.id, 10) || 0
								};
							}));
						},
						error: function() {
							response([]);
						}
					});
				},
				focus: function() {
					return false;
				},
				select: function(event, ui) {
					if (!ui || !ui.item) {
						return false;
					}
					$input.val(ui.item.value);
					$idField.val(ui.item.bylineId || 0);
					$input.data('selectedName', ui.item.value);
					return false;
				}
			});

			$input.on('input', function() {
				var current = $(this).val().trim();
				var selectedName = String($(this).data('selectedName') || '').trim();
				if (current !== selectedName) {
					$idField.val('');
				}
			});

			$input.data('igiheAutocompleteReady', true);
		}

		function syncMappingRow($select) {
			var mode = $select.val();
			var $cell = $select.closest('td');
			var $newInput = $cell.find('.igihe-ps-new-name-input');
			var $existingWrap = $cell.find('.igihe-ps-existing-wrap');
			var $searchInput = $existingWrap.find('.igihe-ps-byline-search');

			if (mode === 'new') {
				$existingWrap.hide();
				$newInput.show();
				return;
			}

			if (mode === 'existing') {
				$newInput.hide();
				$existingWrap.show();
				initBylineAutocomplete($searchInput);
				$searchInput.trigger('focus');
				return;
			}

			$newInput.hide();
			$existingWrap.hide();
		}

		$(document).on('focus', '.igihe-ps-byline-search', function() {
			initBylineAutocomplete($(this));
		});

		$(document).on('change', '.igihe-ps-mapping-mode', function() {
			syncMappingRow($(this));
		});

		$('.igihe-ps-mapping-mode').each(function() {
			syncMappingRow($(this));
		});
	}

	function initConfirmForms() {
		$(document).on('submit', 'form[data-confirm]', function(e) {
			var msg = $(this).data('confirm');
			if (msg && !window.confirm(msg)) {
				e.preventDefault();
				return false;
			}
			var $btn = $(this).find('[type="submit"]');
			$btn.prop('disabled', true).data('original-text', $btn.text()).text('Working\u2026');
		});
	}

	$(function() {
		bindMediaPicker();
		bindMediaClear();
		initPostLimitRules();
		initPsImport();
		initPsMappingSelect();
		initConfirmForms();
	});
})(jQuery);
