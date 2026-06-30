/**
 * Registers the HandyPay payment method in the WooCommerce block checkout.
 * For the hosted (redirect) flow the block only needs to show a label +
 * description; the Store API honours the redirect returned by process_payment().
 */
( function () {
	'use strict';
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var wcSettings = window.wc && window.wc.wcSettings;
	var element = window.wp && window.wp.element;
	var htmlEntities = window.wp && window.wp.htmlEntities;
	if ( ! registry || ! wcSettings || ! element ) {
		return;
	}

	var el = element.createElement;
	var decode = htmlEntities ? htmlEntities.decodeEntities : function ( s ) { return s; };
	var data = wcSettings.getSetting( 'handypay_data', {} );
	var title = decode( data.title || 'HandyPay' );

	function Content() {
		return el( 'div', null, decode( data.description || '' ) );
	}
	function Label() {
		return el( 'span', { className: 'handypay-wc-label' }, title );
	}

	registry.registerPaymentMethod( {
		name: 'handypay',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( Content, null ),
		ariaLabel: title,
		canMakePayment: function () { return true; },
		supports: {
			features: ( data.supports ) || [ 'products' ]
		}
	} );
} )();
