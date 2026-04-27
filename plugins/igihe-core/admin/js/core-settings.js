jQuery( function ( $ ) {

	// PS interpretation select: show/hide split textarea.
	function togglePsSplitInputs( $select ) {
		var value = $select.val();
		var $cell = $select.closest( 'td' ).next( 'td' );
		var $wrap = $cell.find( '.igihe-ps-split-wrap' );
		var $textarea = $cell.find( '.igihe-ps-split-textarea' );
		var $placeholder = $cell.find( '.igihe-ps-split-placeholder' );

		if ( ! $wrap.length ) {
			return;
		}

		if ( value === 'split' ) {
			$wrap.show();
			var suggestion = $textarea.attr( 'data-split-suggestion' ) || '';
			if ( $.trim( $textarea.val() ) === '' && suggestion ) {
				$textarea.val( suggestion );
			}
			$textarea.prop( 'disabled', false );
			$placeholder.hide();
		} else {
			$wrap.hide();
			$textarea.prop( 'disabled', true );
			$placeholder.show();
		}
	}

	$( '.igihe-ps-interpretation-select' ).each( function () {
		togglePsSplitInputs( $( this ) );
	} );

	$( document ).on( 'change', '.igihe-ps-interpretation-select', function () {
		togglePsSplitInputs( $( this ) );
	} );

	// SPIP connection test.
	$( '#igihe-test-spip-connection' ).on( 'click', function ( e ) {
		e.preventDefault();

		var $result = $( '#igihe-test-connection-result' );
		var settings = {
			host:     $( '[name="igihe_spip_migrator_settings[spip_db_host]"]' ).val(),
			name:     $( '[name="igihe_spip_migrator_settings[spip_db_name]"]' ).val(),
			user:     $( '[name="igihe_spip_migrator_settings[spip_db_user]"]' ).val(),
			password: $( '[name="igihe_spip_migrator_settings[spip_db_password]"]' ).val()
		};

		$result.text( 'Testing...' ).css( 'color', '#666' );

		$.ajax( {
			url:  ajaxurl,
			type: 'POST',
			data: {
				action:   'igihe_test_spip_connection',
				nonce:    igihe_core_settings.spip_nonce,
				settings: settings
			},
			success: function ( response ) {
				if ( response && response.success ) {
					$result.text( response.data.message ).css( 'color', '#00a32a' );
					return;
				}
				var message = response && response.data && response.data.message
					? response.data.message
					: 'Connection failed.';
				$result.text( message ).css( 'color', '#d63638' );
			},
			error: function ( xhr, status, error ) {
				$result.text( 'Connection test failed: ' + error ).css( 'color', '#d63638' );
			}
		} );
	} );

} );
