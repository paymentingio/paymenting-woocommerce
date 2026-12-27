/**
 * Paymenting payment method for the WooCommerce block checkout.
 * Plain ES5, no build step.
 */
( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wc.wcSettings || ! window.wp || ! window.wp.element ) {
		return;
	}

	var registry = window.wc.wcBlocksRegistry;
	var settings = window.wc.wcSettings.getSetting( 'cryptogate_data', {} );
	var el       = window.wp.element.createElement;
	var decode   = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( s ) { return s; };

	var title       = decode( settings.title || 'Crypto' );
	var description = decode( settings.description || '' );

	function Label( props ) {
		var Text = props && props.components && props.components.PaymentMethodLabel;

		return el(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px', width: '100%' } },
			Text ? el( Text, { text: title } ) : title,
			settings.icon ? el( 'img', { src: settings.icon, alt: '', style: { height: '22px', width: 'auto', marginInlineStart: 'auto' } } ) : null
		);
	}

	function Content() {
		return description ? el( 'div', { className: 'cryptogate-description' }, description ) : null;
	}

	registry.registerPaymentMethod( {
		name: 'cryptogate',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( Content, null ),
		canMakePayment: function () { return true; },
		ariaLabel: title,
		supports: { features: settings.supports && settings.supports.length ? settings.supports : [ 'products' ] }
	} );
} )();
