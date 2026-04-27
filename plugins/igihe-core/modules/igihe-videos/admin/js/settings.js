(function($) {
	'use strict';
	$(document).ready(function() {
		var $button = $('#igihe-videos-test-connection');
		var $result = $('#igihe-videos-test-result');
		var $sourcesBody = $('#igihe-yt-sources-body');
		var $addSource = $('#igihe-yt-add-source');
		var template = document.getElementById('igihe-yt-source-template');
		var $logButtons = $('.igihe-tab-btn');
		if ($button.length) {
			$button.on('click', function(e) {
				e.preventDefault();
				var apiKey = $('input[name="igh_yt_settings[api_key]"]').val();
				$result.text('Testing...').css('color', '#666');

				$.ajax({
					url: igiheVideosSettings.ajaxUrl,
					type: 'POST',
					data: {
						action: 'igihe_videos_test_connection',
						nonce: igiheVideosSettings.nonce,
						api_key: apiKey
					},
					success: function(response) {
						if (response.success) {
							$result.text(response.data.message).css('color', '#00a32a');
						} else {
							$result.text(response.data.message || 'Connection failed.').css('color', '#d63638');
						}
					},
					error: function(xhr, status, error) {
						var message = error || 'Connection failed.';
						if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							message = xhr.responseJSON.data.message;
						}
						$result.text(message).css('color', '#d63638');
					}
				});
			});
		}

		if ($addSource.length && template && $sourcesBody.length) {
			$addSource.on('click', function(e) {
				e.preventDefault();
				var index = $sourcesBody.find('tr').length;
				var clone = $(template.content.cloneNode(true));
				clone.find('.yt-source-label').attr('name', 'sources[' + index + '][label]');
				clone.find('.yt-source-type').attr('name', 'sources[' + index + '][type]');
				clone.find('.yt-source-id').attr('name', 'sources[' + index + '][id]');
				clone.find('.yt-source-limit').attr('name', 'sources[' + index + '][limit]');
				$sourcesBody.append(clone);
			});

			$sourcesBody.on('click', '.delete-yt-source', function(e) {
				e.preventDefault();
				$(this).closest('tr').remove();
			});
		}

		if ($logButtons.length) {
			$logButtons.on('click', function(e) {
				e.preventDefault();
				var tab = $(this).data('tab');
				$logButtons.removeClass('active');
				$(this).addClass('active');
				if (tab === 'errors') {
					$('#igihe-log-activity').hide();
					$('#igihe-log-errors').show();
				} else {
					$('#igihe-log-errors').hide();
					$('#igihe-log-activity').show();
				}
			});
		}
	});
})(jQuery);
