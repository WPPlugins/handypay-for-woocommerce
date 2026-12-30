<?php
/**
 * Plugin Name:       HandyPay for WooCommerce
 * Plugin URI:        https://handypay.me
 * Description:       Accept one-time and subscription payments at WooCommerce checkout with HandyPay. Customers pay on HandyPay's secure hosted page. Requires the HandyPay Payments plugin.
 * Version:           1.3.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * Author:            HandyPay
 * License:           GPL v2 or later
 * Text Domain:       handypay-for-woocommerce
 * Requires Plugins:  woocommerce, handypay-payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HANDYPAY_WC_VERSION', '1.3.0' );
/** Oldest HandyPay Payments this plugin can take payments with. */
define( 'HANDYPAY_WC_MIN_PAYMENTS', '1.2.0' );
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
 * True when the installed HandyPay Payments plugin exposes the subscription
 * management calls (1.2.0 or newer). Checkout still works on older versions;
 * only cancel / resume / manage from WordPress need the newer client.
 */
function handypay_wc_api_supports_subscriptions() {
	return class_exists( 'Handypay_Api_Client' ) && method_exists( 'Handypay_Api_Client', 'get_subscription' );
}

/** Is the installed HandyPay Payments new enough to take payments with? */
function handypay_wc_payments_is_current() {
	return defined( 'HANDYPAY_VERSION' ) && version_compare( HANDYPAY_VERSION, HANDYPAY_WC_MIN_PAYMENTS, '>=' );
}

/** Test mode arrived in HandyPay Payments 1.2.0; anything older is always live. */
function handypay_wc_is_test_mode() {
	return class_exists( 'Handypay_Settings' ) && method_exists( 'Handypay_Settings', 'is_test_mode' ) && Handypay_Settings::is_test_mode();
}

/**
 * Theme helper: does the user have an active HandyPay subscription, optionally
 * to a specific product? Defaults to the current user.
 */
function handypay_wc_user_has_active_subscription( $user_id = 0, $product_id = 0 ) {
	return class_exists( 'Handypay_WC_Access' ) && Handypay_WC_Access::user_has_active_subscription( $user_id, $product_id );
}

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
				$notice = sprintf(
					/* translators: %s: list of missing plugin names */
					esc_html__( 'HandyPay for WooCommerce needs %s active to run.', 'handypay-for-woocommerce' ),
					esc_html( implode( ' + ', $missing ) )
				);
				if ( in_array( 'HandyPay Payments', $missing, true ) ) {
					$notice .= ' ' . sprintf(
						/* translators: %s: URL to download the HandyPay Payments plugin */
						wp_kses(
							__( 'Install the free HandyPay Payments plugin from <a href="%s" target="_blank" rel="noopener">WordPress.org</a>.', 'handypay-for-woocommerce' ),
							array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) )
						),
						esc_url( 'https://wordpress.org/plugins/handypay-payments/' )
					);
				}
				echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HandyPay for WooCommerce', 'handypay-for-woocommerce' ) . '</strong>: ' . wp_kses_post( $notice ) . '</p></div>';
			}
		);
		return;
	}

	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-product.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-subscription.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-settlement.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-webhooks.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-access.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-order-check.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-admin.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-my-account.php';
	require_once HANDYPAY_WC_DIR . 'includes/class-handypay-wc-gateway.php';

	Handypay_WC_Product::init();
	Handypay_WC_Subscription::init();
	Handypay_WC_Webhooks::init();
	Handypay_WC_Access::init();
	Handypay_WC_My_Account::init();
	if ( is_admin() ) {
		Handypay_WC_Admin::init();
	}

	// Updating only this plugin must not break checkout: with an older
	// HandyPay Payments the payment method is not offered until that is updated.
	if ( ! handypay_wc_payments_is_current() ) {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'update_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'HandyPay for WooCommerce', 'handypay-for-woocommerce' ) . '</strong>: '
					. esc_html(
						sprintf(
							/* translators: %s: version number */
							__( 'HandyPay is not offered at checkout until you update HandyPay Payments to %s or newer.', 'handypay-for-woocommerce' ),
							HANDYPAY_WC_MIN_PAYMENTS
						)
					)
					. ' <a href="' . esc_url( admin_url( 'plugins.php?plugin_status=upgrade' ) ) . '">' . esc_html__( 'Update now', 'handypay-for-woocommerce' ) . '</a></p></div>';
			}
		);
		return;
	}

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

	// A subscription signup always goes through HandyPay, even when nothing is
	// due today (free trial): WooCommerce must not skip the payment step.
	add_filter(
		'woocommerce_cart_needs_payment',
		function ( $needs_payment, $cart ) {
			if ( $needs_payment || ! $cart ) {
				return $needs_payment;
			}
			foreach ( $cart->get_cart() as $item ) {
				if ( ! empty( $item['data'] ) && Handypay_WC_Product::is_subscription( $item['data'] ) ) {
					return true;
				}
			}
			return $needs_payment;
		},
		10,
		2
	);
	add_filter(
		'woocommerce_order_needs_payment',
		function ( $needs_payment, $order ) {
			if ( $needs_payment || ! $order || $order->get_meta( Handypay_WC_Subscription::META_ID ) ) {
				return $needs_payment;
			}
			$line = Handypay_WC_Product::order_subscription_line( $order );
			return ( $line && ! is_wp_error( $line ) && $order->has_status( array( 'pending', 'failed' ) ) ) ? true : $needs_payment;
		},
		10,
		2
	);

	// New My Account endpoint: flush permalinks once per plugin version.
	if ( get_option( 'handypay_wc_version' ) !== HANDYPAY_WC_VERSION ) {
		add_action(
			'init',
			function () {
				Handypay_WC_Order_Check::offer_after_upgrade( get_option( 'handypay_wc_version' ) );
				flush_rewrite_rules();
				update_option( 'handypay_wc_version', HANDYPAY_WC_VERSION, false );
			},
			99
		);
	}
}

register_activation_hook(
	__FILE__,
	function () {
		add_rewrite_endpoint( 'handypay-subscriptions', EP_ROOT | EP_PAGES );
		flush_rewrite_rules();
		// The version is written by the first page load, which still has to see
		// which one the store comes from.
	}
);
register_deactivation_hook( __FILE__, 'flush_rewrite_rules' );

// Declare HPOS (custom order tables) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HANDYPAY_WC_FILE, true );
		}
	}
);
