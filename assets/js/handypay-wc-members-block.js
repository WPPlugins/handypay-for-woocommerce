/**
 * "Members only (HandyPay)" block: wraps inner blocks that only customers with
 * an active HandyPay subscription can see. Rendering happens server-side.
 */
( function () {
	'use strict';
	if ( ! window.wp || ! wp.blocks || ! wp.element || ! wp.blockEditor ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InnerBlocks = wp.blockEditor.InnerBlocks;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;

	wp.blocks.registerBlockType( 'handypay/members-only', {
		title: __( 'Members only (HandyPay)', 'handypay-for-woocommerce' ),
		description: __( 'Show this content only to customers with an active HandyPay subscription.', 'handypay-for-woocommerce' ),
		icon: 'lock',
		category: 'widgets',
		attributes: {
			productId: { type: 'number', default: 0 },
			message: { type: 'string', default: '' }
		},
		edit: function ( props ) {
			return el(
				wp.element.Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Access', 'handypay-for-woocommerce' ) },
						el( TextControl, {
							label: __( 'Subscription product ID', 'handypay-for-woocommerce' ),
							help: __( '0 unlocks for any active HandyPay subscription.', 'handypay-for-woocommerce' ),
							type: 'number',
							value: props.attributes.productId,
							onChange: function ( v ) { props.setAttributes( { productId: parseInt( v, 10 ) || 0 } ); }
						} ),
						el( TextControl, {
							label: __( 'Message for non-subscribers', 'handypay-for-woocommerce' ),
							value: props.attributes.message,
							onChange: function ( v ) { props.setAttributes( { message: v } ); }
						} )
					)
				),
				el(
					'div',
					{ className: 'handypay-wc-members-block', style: { border: '1px dashed #c9d2cb', borderRadius: '6px', padding: '12px' } },
					el( 'p', { style: { margin: '0 0 8px', fontSize: '12px', color: '#101318', fontWeight: 600, display: 'flex', alignItems: 'center', gap: '6px' } },
						el( 'span', { 'aria-hidden': true, style: { width: '6px', height: '6px', borderRadius: '50%', background: '#11ac35', display: 'inline-block' } } ),
						__( 'Members only (HandyPay subscription)', 'handypay-for-woocommerce' )
					),
					el( InnerBlocks, null )
				)
			);
		},
		save: function () {
			return el( InnerBlocks.Content, null );
		}
	} );
} )();
