<?php
/**
 * Customer self-service: a "Subscriptions" tab in My Account where customers
 * see their HandyPay subscriptions, open the HandyPay manage page to update
 * their card, and cancel or resume.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_My_Account {

	const ENDPOINT = 'handypay-subscriptions';
	const NONCE    = 'handypay_wc_customer_sub';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoint' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( __CLASS__, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_post' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
	}

	public static function add_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	public static function title() {
		return __( 'Subscriptions', 'handypay-for-woocommerce' );
	}

	/** Show the tab only to customers who have a subscription. */
	public static function menu_item( $items ) {
		if ( ! is_user_logged_in() || ! self::customer_orders() ) {
			return $items;
		}
		$new = array();
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'orders' === $key ) {
				$new[ self::ENDPOINT ] = self::title();
			}
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = self::title();
		}
		return $new;
	}

	/** The current customer's signup orders, memoised per request. */
	private static function customer_orders() {
		static $cache = null;
		if ( null === $cache ) {
			$user  = wp_get_current_user();
			$cache = $user && $user->ID ? Handypay_WC_Subscription::for_customer( $user->ID, $user->user_email ) : array();
		}
		return $cache;
	}

	private static function endpoint_url() {
		return wc_get_account_endpoint_url( self::ENDPOINT );
	}

	private static function button( $order_id, $action, $label, $confirm = '' ) {
		$onclick = $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '';
		return '<form method="post" action="' . esc_url( self::endpoint_url() ) . '" class="handypay-wc-sub-action">'
			. '<input type="hidden" name="hp_order_id" value="' . (int) $order_id . '">'
			. '<input type="hidden" name="hp_sub_action" value="' . esc_attr( $action ) . '">'
			. wp_nonce_field( self::NONCE . '_' . $order_id, '_hpnonce', true, false )
			. '<button type="submit" class="button"' . $onclick . '>' . esc_html( $label ) . '</button></form>';
	}

	public static function render() {
		$orders = self::customer_orders();
		if ( ! $orders ) {
			echo '<p>' . esc_html__( 'You have no subscriptions yet.', 'handypay-for-woocommerce' ) . '</p>';
			return;
		}
		echo '<style>.handypay-wc-subs td form{display:inline-block;margin:0 4px 4px 0}.handypay-wc-subs .hp-status{font-weight:600}</style>';
		echo '<table class="woocommerce-orders-table shop_table shop_table_responsive handypay-wc-subs"><thead><tr>';
		foreach ( array( __( 'Subscription', 'handypay-for-woocommerce' ), __( 'Status', 'handypay-for-woocommerce' ), __( 'Next payment', 'handypay-for-woocommerce' ), __( 'Actions', 'handypay-for-woocommerce' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $orders as $order ) {
			$r = Handypay_WC_Subscription::record( $order );
			echo '<tr>';
			echo '<td data-title="' . esc_attr__( 'Subscription', 'handypay-for-woocommerce' ) . '"><strong>' . esc_html( $r['product_name'] ) . '</strong>';
			if ( $r['recurring'] > 0 ) {
				echo '<br><span>' . wp_kses_post( wc_price( $r['recurring'], array( 'currency' => $r['currency'] ) ) ) . ' ' . esc_html( $r['interval_label'] ) . '</span>';
			}
			echo '<br><a href="' . esc_url( $order->get_view_order_url() ) . '">' . esc_html( sprintf( /* translators: %s: order number */ __( 'Order #%s', 'handypay-for-woocommerce' ), $order->get_order_number() ) ) . '</a></td>';
			echo '<td data-title="' . esc_attr__( 'Status', 'handypay-for-woocommerce' ) . '"><span class="hp-status">' . esc_html( Handypay_WC_Subscription::status_label( $r['status'] ) ) . '</span>';
			if ( $r['cancel_at_period_end'] ) {
				echo '<br><small>' . esc_html__( 'Ends at the close of the current period', 'handypay-for-woocommerce' ) . '</small>';
			}
			echo '</td>';
			$open = ! in_array( $r['status'], array( 'canceled', 'incomplete_expired' ), true ) && $r['id'];
			echo '<td data-title="' . esc_attr__( 'Next payment', 'handypay-for-woocommerce' ) . '">' . ( $r['period_end'] && $open && ! $r['cancel_at_period_end'] ? esc_html( wp_date( get_option( 'date_format' ), $r['period_end'] ) ) : '—' ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Actions', 'handypay-for-woocommerce' ) . '">';
			if ( $open && handypay_wc_api_supports_subscriptions() ) {
				echo self::button( $order->get_id(), 'manage', __( 'Update card', 'handypay-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button(); wp_kses_post() would strip the form.
				if ( $r['cancel_at_period_end'] ) {
					echo self::button( $order->get_id(), 'resume', __( 'Keep subscription', 'handypay-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button(); wp_kses_post() would strip the form.
				} else {
					echo self::button( $order->get_id(), 'cancel', __( 'Cancel', 'handypay-for-woocommerce' ), __( 'Cancel this subscription? You keep access until the end of the period you already paid for.', 'handypay-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button().
				}
			} elseif ( ! $open ) {
				echo '<small>' . esc_html__( 'No longer active', 'handypay-for-woocommerce' ) . '</small>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function handle_post() {
		if ( ! is_user_logged_in() || empty( $_POST['hp_sub_action'] ) || ! isset( $_POST['hp_order_id'], $_POST['_hpnonce'] ) ) {
			return;
		}
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		$order_id = (int) $_POST['hp_order_id'];
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_hpnonce'] ) ), self::NONCE . '_' . $order_id ) ) {
			wc_add_notice( __( 'That request has expired. Please try again.', 'handypay-for-woocommerce' ), 'error' );
			wp_safe_redirect( self::endpoint_url() );
			exit;
		}
		$action = sanitize_key( wp_unslash( $_POST['hp_sub_action'] ) );
		$order  = wc_get_order( $order_id );
		$user   = wp_get_current_user();
		$owns   = $order && ( (int) $order->get_customer_id() === (int) $user->ID || ( ! $order->get_customer_id() && strtolower( $order->get_billing_email() ) === strtolower( $user->user_email ) ) );
		$sub_id = $order ? (string) $order->get_meta( Handypay_WC_Subscription::META_ID ) : '';
		if ( ! $owns || ! $sub_id || ! in_array( $action, array( 'manage', 'cancel', 'resume' ), true ) ) {
			wc_add_notice( __( 'That subscription could not be found.', 'handypay-for-woocommerce' ), 'error' );
			wp_safe_redirect( self::endpoint_url() );
			exit;
		}
		$result = Handypay_WC_Admin::run_action( $order, $sub_id, $action, $user->display_name . ' (' . __( 'customer', 'handypay-for-woocommerce' ) . ')' );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			wp_safe_redirect( self::endpoint_url() );
			exit;
		}
		if ( 'manage' === $action ) {
			wp_redirect( $result ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- HandyPay manage page, off-site by design.
			exit;
		}
		wc_add_notice( 'cancel' === $action ? __( 'Your subscription will end at the close of the current period.', 'handypay-for-woocommerce' ) : __( 'Your subscription will continue.', 'handypay-for-woocommerce' ), 'success' );
		wp_safe_redirect( self::endpoint_url() );
		exit;
	}
}
