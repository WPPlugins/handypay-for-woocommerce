<?php
/**
 * Plugin Name:       HandyPay for WooCommerce
 * Plugin URI:        https://handypay.me
 * Description:       Accept HandyPay card payments at WooCommerce checkout and settle to a local bank account - built for the Caribbean: Jamaica, Trinidad & Tobago, St. Lucia, Antigua, Guyana, the Bahamas and major markets. Customers pay on HandyPay's secure hosted page. Requires the HandyPay Payments plugin.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * Author:            HandyPay
 * License:           GPL v2 or later
 * Text Domain:       handypay-for-woocommerce
 * Requires Plugins:  woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HANDYPAY_WC_VERSION', '1.0.1' );
define( 'HANDYPAY_WC_FILE', __FILE__ );
define( 'HANDYPAY_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'HANDYPAY_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'HANDYPAY_WC_BASENAME', plugin_basename( __FILE__ ) );

// Brand this plugin's row in the Plugins list with the HandyPay logo.
add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'plugins.php' !== $hook ) {
			return;
		}
		wp_register_style( 'handypay-wc-plugin-row', false, array(), HANDYPAY_WC_VERSION );
		wp_enqueue_style( 'handypay-wc-plugin-row' );
		$css = sprintf(
			'tr[data-plugin="%s"] .plugin-title strong::before{content:"";display:inline-block;width:22px;height:22px;margin-right:9px;vertical-align:-6px;background:url(%s) center/contain no-repeat;}',
			esc_attr( HANDYPAY_WC_BASENAME ),
			esc_url( HANDYPAY_WC_URL . 'assets/img/logo-mark.svg' )
		);
		wp_add_inline_style( 'handypay-wc-plugin-row', $css );
	}
);

/**
 * Boot only when both dependencies are present:
 *   • WooCommerce (the gateway base class)
 *   • HandyPay Payments (the API client / connection / webhook / plan)
 */
add_action( 'plugins_loaded', 'handypay_wc_bootstrap', 20 );
function handypay_wc_bootstrap() {
	$missing = array();
	if ( ! class_exists( 'WooCommerce' ) ) {
		$missing[] = 'WooCommerce';
	}
	if ( ! class_exists( 'Handypay_Api_Client' ) ) {
		$missing[] = 'HandyPay Payments';
	}
	if ( $missing ) {
		add_action(
			'admin_notices',
			function () use ( $missing ) {
				// HandyPay Payments is distributed from handypay.me, not the
				// WordPress.org directory, so point people at the download
				// instead of relying on the Requires Plugins header.
				$notice = sprintf(
					/* translators: %s: list of missing plugin names */
					esc_html__( 'HandyPay for WooCommerce needs %s active to run.', 'handypay-for-woocommerce' ),
					esc_html( implode( ' + ', $missing ) )
				);
				if ( in_array( 'HandyPay Payments', $missing, true ) ) {
					$notice .= ' ' . sprintf(
						/* translators: %s: URL to download the HandyPay Payments plugin */
						wp_kses(
							__( 'Download the free HandyPay Payments plugin from <a href="%s" target="_blank" rel="noopener">handypay.me</a>.', 'handypay-for-woocommerce' ),
							array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) )
						),
						esc_url( 'https://tryhandypay.com/wordpress-plugin' )
					);
				}
				echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HandyPay for WooCommerce', 'handypay-for-woocommerce' ) . '</strong>: ' . wp_kses_post( $notice ) . '</p></div>';
			}
		);
		return;
	}

	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-gateway.php';

	// Register the gateway with WooCommerce.
	add_filter(
		'woocommerce_payment_gateways',
		function ( $gateways ) {
			$gateways[] = 'Handypay_WC_Gateway';
			return $gateways;
		}
	);

	// Register the gateway for the block-based Cart/Checkout (modern WooCommerce).
	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
				require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-blocks.php';
				$registry->register( new Handypay_WC_Blocks() );
			}
		}
	);

	// Confirm orders from the signed HandyPay webhook (reliable, server-to-server).
	add_action( 'handypay_webhook_event', 'handypay_wc_on_webhook', 10, 3 );
}

/**
 * React to a signed HandyPay webhook for the matching WooCommerce order.
 *
 * The order ID travels in the session/payment-intent metadata we set at
 * checkout (the canonical key is "wc_order_id"). We match the exact Stripe
 * event names the backend actually emits - the same names the bookings plugin
 * handles - rather than a loose "paid" substring that never matched.
 *
 * Handled events:
 *   • checkout.session.completed / payment_intent.succeeded → mark order paid
 *   • charge.refunded                                       → sync a WC refund
 *   • charge.dispute.created                                → note + on-hold
 *   • charge.dispute.closed                                 → note with outcome
 *
 * @param string $type  Stripe event type.
 * @param array  $data  Event payload (object/session node).
 * @param array  $event Full event envelope.
 */
function handypay_wc_on_webhook( $type, $data, $event = array() ) {
	$type = (string) $type;

	$completion_events = array( 'checkout.session.completed', 'payment_intent.succeeded' );
	$handled_events    = array_merge(
		$completion_events,
		array( 'charge.refunded', 'charge.dispute.created', 'charge.dispute.closed' )
	);
	if ( ! in_array( $type, $handled_events, true ) ) {
		return;
	}

	// The order id lives in metadata. For destination charges, refund/dispute
	// events carry no session metadata but the backend forwards order_ref +
	// order_type onto the PaymentIntent metadata, so check that too.
	$meta = array();
	foreach ( array( $data, $data['session'] ?? array(), $data['object'] ?? array() ) as $node ) {
		if ( is_array( $node ) && ! empty( $node['metadata'] ) && is_array( $node['metadata'] ) ) {
			$meta = $node['metadata'];
			break;
		}
	}

	$order_id = 0;
	if ( isset( $meta['wc_order_id'] ) ) {
		$order_id = (int) $meta['wc_order_id'];
	} elseif ( isset( $meta['order_ref'] ) && ( ! isset( $meta['order_type'] ) || 'woocommerce' === $meta['order_type'] ) ) {
		// Refund/dispute events on destination charges only carry the forwarded
		// order_ref. Treat it as a WC order id when it isn't tagged as another type.
		$order_id = (int) $meta['order_ref'];
	}
	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return; // not one of ours
	}

	if ( in_array( $type, $completion_events, true ) ) {
		// Idempotent: skip if the order is already paid (dedupe / redelivery safe).
		if ( $order->is_paid() ) {
			return;
		}
		$txn_id = isset( $meta['hp_session'] ) ? (string) $meta['hp_session'] : (string) ( $data['id'] ?? $data['object']['id'] ?? '' );
		$order->payment_complete( $txn_id );
		$order->add_order_note( __( 'Payment confirmed by HandyPay webhook.', 'handypay-for-woocommerce' ) );
		return;
	}

	if ( 'charge.refunded' === $type ) {
		handypay_wc_sync_refund( $order, $data );
		return;
	}

	if ( 'charge.dispute.created' === $type ) {
		if ( ! $order->has_status( 'on-hold' ) ) {
			$order->update_status(
				'on-hold',
				__( 'Payment disputed (chargeback opened) at HandyPay. Review in your HandyPay dashboard.', 'handypay-for-woocommerce' )
			);
		} else {
			$order->add_order_note( __( 'Payment disputed (chargeback opened) at HandyPay. Review in your HandyPay dashboard.', 'handypay-for-woocommerce' ) );
		}
		return;
	}

	if ( 'charge.dispute.closed' === $type ) {
		$outcome = (string) ( $data['status'] ?? $data['object']['status'] ?? '' );
		$order->add_order_note(
			$outcome
				? sprintf(
					/* translators: %s = dispute outcome, e.g. "won" or "lost". */
					__( 'HandyPay dispute closed: %s.', 'handypay-for-woocommerce' ),
					$outcome
				)
				: __( 'HandyPay dispute closed.', 'handypay-for-woocommerce' )
		);
		return;
	}
}

/**
 * Sync a refund issued from the HandyPay dashboard into WooCommerce.
 *
 * Creates a native WC refund for the refunded amount (so stock, reports and the
 * order total all reflect it). Idempotent on the HandyPay refund id: if a refund
 * carrying the same id already exists on the order, we skip. Amounts arrive in
 * the smallest currency unit (cents) and are converted to the order's major-unit
 * decimal for wc_create_refund().
 *
 * @param WC_Order $order The matched order.
 * @param array    $data  The charge.refunded payload (object node).
 */
function handypay_wc_sync_refund( $order, $data ) {
	if ( ! function_exists( 'wc_create_refund' ) ) {
		return;
	}

	$refund_id = (string) ( $data['refund_id'] ?? $data['id'] ?? $data['object']['id'] ?? '' );

	// Dedupe: bail if we already recorded a refund for this HandyPay refund id.
	if ( $refund_id ) {
		foreach ( $order->get_refunds() as $existing ) {
			if ( $existing->get_refunded_payment() && $refund_id === $existing->get_meta( '_handypay_refund_id' ) ) {
				return;
			}
		}
	}

	// Amount refunded in this event, in cents. Prefer the per-event amount, fall
	// back to the cumulative amount_refunded Stripe sends on a charge.
	$amount_cents = 0;
	foreach ( array( 'amount_refunded', 'amount', 'amount_cents' ) as $key ) {
		if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
			$amount_cents = (int) $data[ $key ];
			break;
		}
		if ( isset( $data['object'][ $key ] ) && is_numeric( $data['object'][ $key ] ) ) {
			$amount_cents = (int) $data['object'][ $key ];
			break;
		}
	}

	$order_total      = (float) $order->get_total();
	$already_refunded = (float) $order->get_total_refunded();

	// No usable amount → full refund of the remaining balance.
	$amount = $amount_cents > 0 ? round( $amount_cents / 100, wc_get_price_decimals() ) : ( $order_total - $already_refunded );

	// Never refund more than what is still outstanding on the order.
	$remaining = $order_total - $already_refunded;
	if ( $amount <= 0 || $remaining <= 0 ) {
		$order->add_order_note( __( 'HandyPay reported a refund, but the order is already fully refunded in WooCommerce.', 'handypay-for-woocommerce' ) );
		return;
	}
	if ( $amount > $remaining ) {
		$amount = $remaining;
	}

	$refund = wc_create_refund(
		array(
			'amount'     => $amount,
			'order_id'   => $order->get_id(),
			'reason'     => __( 'Refunded from HandyPay dashboard.', 'handypay-for-woocommerce' ),
			'refund_payment' => false, // already refunded at HandyPay; just record it.
		)
	);

	if ( is_wp_error( $refund ) ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s = error message. */
				__( 'HandyPay refund could not be recorded in WooCommerce: %s', 'handypay-for-woocommerce' ),
				$refund->get_error_message()
			)
		);
		return;
	}

	if ( $refund_id && is_a( $refund, 'WC_Order_Refund' ) ) {
		$refund->update_meta_data( '_handypay_refund_id', $refund_id );
		$refund->save();
	}

	$order->add_order_note(
		sprintf(
			/* translators: %s = formatted refund amount. */
			__( 'Refund of %s synced from HandyPay.', 'handypay-for-woocommerce' ),
			wc_price( $amount, array( 'currency' => $order->get_currency() ) )
		)
	);
}

// Declare HPOS (custom order tables) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HANDYPAY_WC_FILE, true );
		}
	}
);
