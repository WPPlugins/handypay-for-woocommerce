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
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'styles' ) );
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

	/** Spacing only: colours, type and buttons are the theme's. */
	public static function styles() {
		if ( ! is_wc_endpoint_url( self::ENDPOINT ) ) {
			return;
		}
		wp_register_style( 'handypay-wc-account', false, array(), HANDYPAY_WC_VERSION );
		wp_enqueue_style( 'handypay-wc-account' );
		wp_add_inline_style( 'handypay-wc-account', '.handypay-wc-subs td{vertical-align:top}.handypay-wc-subs small{display:block}.handypay-wc-sub-action{display:inline-block;margin:0 .4em .4em 0}@media (max-width:768px){.handypay-wc-subs td::after{content:"";display:block;clear:both}}' );
	}

	/** @param string $name Which subscription, for screen readers: a list has several "Cancel" buttons. */
	private static function button( $order_id, $action, $label, $name, $confirm = '' ) {
		// The question holds a product name. As an attribute of its own it is never read as code.
		$onclick = $confirm ? ' onclick="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr( $confirm ) . '"' : '';
		$theme   = function_exists( 'wc_wp_theme_get_element_class_name' ) ? wc_wp_theme_get_element_class_name( 'button' ) : '';
		return '<form method="post" action="' . esc_url( self::endpoint_url() ) . '" class="handypay-wc-sub-action">'
			. '<input type="hidden" name="hp_order_id" value="' . (int) $order_id . '">'
			. '<input type="hidden" name="hp_sub_action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="_hpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE . '_' . $order_id ) ) . '">'
			. '<button type="submit" class="' . esc_attr( trim( 'woocommerce-button button ' . $theme ) ) . '" aria-label="' . esc_attr( $label . ': ' . $name ) . '"' . $onclick . '>' . esc_html( $label ) . '</button></form>';
	}

	public static function render() {
		$orders = self::customer_orders();
		if ( ! $orders ) {
			wc_print_notice( esc_html__( 'You have no subscriptions yet.', 'handypay-for-woocommerce' ), 'notice' );
			return;
		}
		$can_manage = handypay_wc_api_supports_subscriptions();
		$heads      = array( __( 'Subscription', 'handypay-for-woocommerce' ), __( 'Status', 'handypay-for-woocommerce' ), __( 'Next payment', 'handypay-for-woocommerce' ), __( 'Actions', 'handypay-for-woocommerce' ) );
		$buttons    = false;
		echo '<table class="woocommerce-orders-table shop_table shop_table_responsive handypay-wc-subs"><thead><tr>';
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $orders as $order ) {
			$r      = Handypay_WC_Subscription::record( $order );
			$open   = $r['id'] && ! in_array( $r['status'], array( 'canceled', 'incomplete_expired' ), true );
			$ending = $open && $r['cancel_at_period_end'];
			$until  = $r['period_end'] ? wp_date( get_option( 'date_format' ), $r['period_end'] ) : '';
			$note   = '';
			if ( $ending ) {
				/* translators: %s: date */
				$note = $until ? sprintf( __( 'Yours until %s, then it ends. You are not charged again.', 'handypay-for-woocommerce' ), $until ) : __( 'Yours until the end of the time you paid for. You are not charged again.', 'handypay-for-woocommerce' );
			} elseif ( $open && in_array( $r['status'], array( 'past_due', 'unpaid' ), true ) ) {
				$note = __( 'Your last payment did not go through. Update your card to keep this subscription.', 'handypay-for-woocommerce' );
			}

			echo '<tr><td data-title="' . esc_attr( $heads[0] ) . '"><strong>' . esc_html( $r['product_name'] ) . '</strong>';
			if ( $r['recurring'] > 0 ) {
				echo '<small>' . wp_kses_post( wc_price( $r['recurring'], array( 'currency' => $r['currency'] ) ) ) . ' ' . esc_html( $r['interval_label'] ) . '</small>';
			}
			echo '<small><a href="' . esc_url( $order->get_view_order_url() ) . '">' . esc_html( sprintf( /* translators: %s: order number */ __( 'Order #%s', 'handypay-for-woocommerce' ), $order->get_order_number() ) ) . '</a></small></td>';
			echo '<td data-title="' . esc_attr( $heads[1] ) . '">' . esc_html( Handypay_WC_Subscription::status_label( $r['status'] ) ) . ( $note ? '<small>' . esc_html( $note ) . '</small>' : '' ) . '</td>';
			echo '<td data-title="' . esc_attr( $heads[2] ) . '">' . esc_html( $until && ! $ending && in_array( $r['status'], Handypay_WC_Subscription::ACTIVE_STATUSES, true ) ? $until : __( 'None', 'handypay-for-woocommerce' ) ) . '</td>';
			echo '<td data-title="' . esc_attr( $heads[3] ) . '">';
			if ( $open && $can_manage ) {
				$buttons = true;
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button(); wp_kses_post() would strip the forms.
				echo self::button( $order->get_id(), 'manage', __( 'Update card', 'handypay-for-woocommerce' ), $r['product_name'] );
				if ( $ending ) {
					echo self::button( $order->get_id(), 'resume', __( 'Keep subscription', 'handypay-for-woocommerce' ), $r['product_name'] );
				} else {
					echo self::button(
						$order->get_id(),
						'cancel',
						__( 'Cancel', 'handypay-for-woocommerce' ),
						$r['product_name'],
						$until
							/* translators: 1: product name, 2: date */
							? sprintf( __( 'Cancel %1$s? You keep it until %2$s and are not charged again.', 'handypay-for-woocommerce' ), $r['product_name'], $until )
							/* translators: %s: product name */
							: sprintf( __( 'Cancel %s? You keep it until the end of the time you paid for and are not charged again.', 'handypay-for-woocommerce' ), $r['product_name'] )
					);
				}
				// phpcs:enable
			} else {
				echo '<small>' . esc_html( $r['id'] ? __( 'Nothing to do', 'handypay-for-woocommerce' ) : __( 'Waiting for your first payment', 'handypay-for-woocommerce' ) ) . '</small>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $buttons ) {
			echo '<p><small>' . esc_html__( 'Update card opens a secure page. We email you a link there, so only you can change the card.', 'handypay-for-woocommerce' ) . '</small><br>'
				. '<small>' . esc_html__( 'If you cancel, you keep the subscription until the end of the time you paid for. Until then you can change your mind with Keep subscription.', 'handypay-for-woocommerce' ) . '</small></p>';
		}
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
			wc_add_notice( __( 'We could not do that right now. Please wait a minute and try again, or contact us and we will do it for you.', 'handypay-for-woocommerce' ), 'error' );
			wp_safe_redirect( self::endpoint_url() );
			exit;
		}
		if ( 'manage' === $action ) {
			wp_redirect( $result ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- HandyPay manage page, off-site by design.
			exit;
		}
		$until = (int) $order->get_meta( Handypay_WC_Subscription::META_PERIOD_END );
		if ( 'resume' === $action ) {
			$said = __( 'Your subscription goes on as before.', 'handypay-for-woocommerce' );
		} elseif ( $until ) {
			/* translators: %s: date */
			$said = sprintf( __( 'Your subscription is cancelled. You keep it until %s and are not charged again.', 'handypay-for-woocommerce' ), wp_date( get_option( 'date_format' ), $until ) );
		} else {
			$said = __( 'Your subscription is cancelled. You keep it until the end of the time you paid for and are not charged again.', 'handypay-for-woocommerce' );
		}
		wc_add_notice( $said, 'success' );
		wp_safe_redirect( self::endpoint_url() );
		exit;
	}
}
