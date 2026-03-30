jQuery( function( $ ) {
	'use strict';

	var selectors = {
		testMode: '#woocommerce_busha_testmode',
		sandboxPublicKey: '#woocommerce_busha_sandbox_public_key',
		sandboxWebhookSecret: '#woocommerce_busha_sandbox_webhook_secret',
		livePublicKey: '#woocommerce_busha_live_public_key',
		liveWebhookSecret: '#woocommerce_busha_live_webhook_secret'
	};

	function toggleCredentialRows() {
		var isSandbox = $( selectors.testMode ).is( ':checked' );

		$( selectors.sandboxPublicKey ).closest( 'tr' ).toggle( isSandbox );
		$( selectors.sandboxWebhookSecret ).closest( 'tr' ).toggle( isSandbox );
		$( selectors.livePublicKey ).closest( 'tr' ).toggle( ! isSandbox );
		$( selectors.liveWebhookSecret ).closest( 'tr' ).toggle( ! isSandbox );
	}

	$( document.body ).on( 'change', selectors.testMode, toggleCredentialRows );

	toggleCredentialRows();
} );
