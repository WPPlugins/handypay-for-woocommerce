<?php
/**
 * Subscription product configuration.
 *
 * A simple or variable product can be marked as a HandyPay subscription. The
 * recurring schedule, optional free trial, optional one-time sign-up fee,
 * whether shipping is charged once or every cycle, and the WordPress role to
 * grant active subscribers all live on the parent product.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Product {

	const INTERVALS = array( 'day', 'week', 'month', 'year' );

	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_fields' ) );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'price_html' ), 20, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add_to_cart' ), 10, 3 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'adjust_cart_prices' ), 20 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'add_line_item_meta' ), 10, 3 );
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab_classes' ) );
	}

	/** Parent product id for variations, the product id otherwise. */
	public static function parent_id( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return 0;
		}
		return $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
	}

	/** True when the product (or its parent) is billed as a HandyPay subscription. */
	public static function is_subscription( $product ) {
		$pid = self::parent_id( $product );
		return $pid && 'yes' === get_post_meta( $pid, '_handypay_subscription', true );
	}

	/**
	 * Subscription configuration for a product.
	 *
	 * @return array{interval:string,interval_count:int,trial_days:int,signup_fee:float,ship_once:bool,role:string}|null
	 */
	public static function config( $product ) {
		if ( ! self::is_subscription( $product ) ) {
			return null;
		}
		$pid      = self::parent_id( $product );
		$interval = (string) get_post_meta( $pid, '_handypay_sub_interval', true );
		if ( ! in_array( $interval, self::INTERVALS, true ) ) {
			$interval = 'month';
		}
		return array(
			'interval'       => $interval,
			'interval_count' => max( 1, min( 52, (int) ( get_post_meta( $pid, '_handypay_sub_interval_count', true ) ?: 1 ) ) ),
			'trial_days'     => max( 0, min( 365, (int) get_post_meta( $pid, '_handypay_sub_trial_days', true ) ) ),
			'signup_fee'     => max( 0, (float) get_post_meta( $pid, '_handypay_sub_signup_fee', true ) ),
			'ship_once'      => 'yes' === get_post_meta( $pid, '_handypay_sub_ship_once', true ),
			'role'           => sanitize_key( (string) get_post_meta( $pid, '_handypay_sub_role', true ) ),
		);
	}

	/** "every month", "every 2 weeks". */
	public static function interval_label( $interval, $count ) {
		$count = max( 1, (int) $count );
		switch ( $interval ) {
			case 'day':
				/* translators: %d: number of days */
				return 1 === $count ? __( 'every day', 'handypay-for-woocommerce' ) : sprintf( _n( 'every %d day', 'every %d days', $count, 'handypay-for-woocommerce' ), $count );
			case 'week':
				/* translators: %d: number of weeks */
				return 1 === $count ? __( 'every week', 'handypay-for-woocommerce' ) : sprintf( _n( 'every %d week', 'every %d weeks', $count, 'handypay-for-woocommerce' ), $count );
			case 'year':
				/* translators: %d: number of years */
				return 1 === $count ? __( 'every year', 'handypay-for-woocommerce' ) : sprintf( _n( 'every %d year', 'every %d years', $count, 'handypay-for-woocommerce' ), $count );
			default:
				/* translators: %d: number of months */
				return 1 === $count ? __( 'every month', 'handypay-for-woocommerce' ) : sprintf( _n( 'every %d month', 'every %d months', $count, 'handypay-for-woocommerce' ), $count );
		}
	}

	/** Roles an admin may grant subscribers: every role except administrator. */
	public static function grantable_roles() {
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( 'administrator' === $slug ) {
				continue;
			}
			$roles[ $slug ] = translate_user_role( $role['name'] );
		}
		return $roles;
	}

	/** Product data tabs: nothing to add, but keep General visible for both types. */
	public static function tab_classes( $tabs ) {
		return $tabs;
	}

	public static function render_fields() {
		global $post;
		$pid = $post ? (int) $post->ID : 0;
		echo '<div class="options_group show_if_simple show_if_variable handypay-wc-subscription-fields">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_handypay_subscription',
				'label'       => __( 'HandyPay subscription', 'handypay-for-woocommerce' ),
				'description' => __( 'Bill this product on a recurring schedule through HandyPay. Subscriptions are purchased on their own (one subscription per order).', 'handypay-for-woocommerce' ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_handypay_sub_interval',
				'label'   => __( 'Billing interval', 'handypay-for-woocommerce' ),
				'options' => array(
					'day'   => __( 'Daily', 'handypay-for-woocommerce' ),
					'week'  => __( 'Weekly', 'handypay-for-woocommerce' ),
					'month' => __( 'Monthly', 'handypay-for-woocommerce' ),
					'year'  => __( 'Yearly', 'handypay-for-woocommerce' ),
				),
				'value'   => get_post_meta( $pid, '_handypay_sub_interval', true ) ?: 'month',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_handypay_sub_interval_count',
				'label'             => __( 'Every N intervals', 'handypay-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array( 'min' => '1', 'max' => '52', 'step' => '1' ),
				'value'             => get_post_meta( $pid, '_handypay_sub_interval_count', true ) ?: '1',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_handypay_sub_trial_days',
				'label'             => __( 'Free trial (days)', 'handypay-for-woocommerce' ),
				'description'       => __( '0 for no trial. During the trial the customer pays only the sign-up fee and shipping, and the first renewal is charged when the trial ends.', 'handypay-for-woocommerce' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array( 'min' => '0', 'max' => '365', 'step' => '1' ),
				'value'             => get_post_meta( $pid, '_handypay_sub_trial_days', true ) ?: '0',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_handypay_sub_signup_fee',
				/* translators: %s: currency symbol */
				'label'       => sprintf( __( 'Sign-up fee (%s)', 'handypay-for-woocommerce' ), get_woocommerce_currency_symbol() ),
				'description' => __( 'Charged once at signup on top of the first payment.', 'handypay-for-woocommerce' ),
				'desc_tip'    => true,
				'data_type'   => 'price',
				'value'       => get_post_meta( $pid, '_handypay_sub_signup_fee', true ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_handypay_sub_ship_once',
				'label'       => __( 'Charge shipping once', 'handypay-for-woocommerce' ),
				'description' => __( 'Shipping is charged at signup only. Leave unticked to include shipping in every renewal (subscription boxes).', 'handypay-for-woocommerce' ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'          => '_handypay_sub_role',
				'label'       => __( 'Grant role while active', 'handypay-for-woocommerce' ),
				'description' => __( 'Logged-in subscribers get this role while the subscription is active and lose it when it ends. Use it with the [handypay_members] shortcode or the Members-only block to unlock content.', 'handypay-for-woocommerce' ),
				'desc_tip'    => true,
				'options'     => array( '' => __( 'None', 'handypay-for-woocommerce' ) ) + self::grantable_roles(),
				'value'       => get_post_meta( $pid, '_handypay_sub_role', true ),
			)
		);
		echo '</div>';
	}

	/** Persist the fields. Woo core has verified the product-save nonce already. */
	public static function save_fields( $post_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before this hook fires.
		update_post_meta( $post_id, '_handypay_subscription', isset( $_POST['_handypay_subscription'] ) ? 'yes' : 'no' );
		$interval = isset( $_POST['_handypay_sub_interval'] ) ? sanitize_text_field( wp_unslash( $_POST['_handypay_sub_interval'] ) ) : 'month';
		update_post_meta( $post_id, '_handypay_sub_interval', in_array( $interval, self::INTERVALS, true ) ? $interval : 'month' );
		$count = isset( $_POST['_handypay_sub_interval_count'] ) ? max( 1, min( 52, (int) $_POST['_handypay_sub_interval_count'] ) ) : 1;
		update_post_meta( $post_id, '_handypay_sub_interval_count', $count );
		$trial = isset( $_POST['_handypay_sub_trial_days'] ) ? max( 0, min( 365, (int) $_POST['_handypay_sub_trial_days'] ) ) : 0;
		update_post_meta( $post_id, '_handypay_sub_trial_days', $trial );
		$fee = isset( $_POST['_handypay_sub_signup_fee'] ) ? wc_format_decimal( wp_unslash( $_POST['_handypay_sub_signup_fee'] ) ) : '';
		update_post_meta( $post_id, '_handypay_sub_signup_fee', '' === $fee ? '' : max( 0, (float) $fee ) );
		update_post_meta( $post_id, '_handypay_sub_ship_once', isset( $_POST['_handypay_sub_ship_once'] ) ? 'yes' : 'no' );
		$role = isset( $_POST['_handypay_sub_role'] ) ? sanitize_key( wp_unslash( $_POST['_handypay_sub_role'] ) ) : '';
		update_post_meta( $post_id, '_handypay_sub_role', array_key_exists( $role, self::grantable_roles() ) ? $role : '' );
		// phpcs:enable
	}

	/** "J$2,500.00 / month", plus trial and sign-up fee notes. */
	public static function price_html( $html, $product ) {
		$config = self::config( $product );
		if ( ! $config || '' === $html ) {
			return $html;
		}
		$suffix = ' <span class="handypay-wc-sub-interval">' . esc_html( self::interval_label( $config['interval'], $config['interval_count'] ) ) . '</span>';
		$notes  = array();
		if ( $config['trial_days'] > 0 ) {
			/* translators: %d: number of trial days */
			$notes[] = sprintf( _n( '%d-day free trial', '%d-day free trial', $config['trial_days'], 'handypay-for-woocommerce' ), $config['trial_days'] );
		}
		if ( $config['signup_fee'] > 0 ) {
			/* translators: %s: formatted sign-up fee */
			$notes[] = sprintf( __( '%s sign-up fee', 'handypay-for-woocommerce' ), wc_price( $config['signup_fee'] ) );
		}
		if ( $notes ) {
			$suffix .= ' <span class="handypay-wc-sub-notes">(' . wp_kses_post( implode( ', ', $notes ) ) . ')</span>';
		}
		return $html . $suffix;
	}

	/** Subscriptions are bought on their own: block mixing with anything else. */
	public static function validate_add_to_cart( $passed, $product_id, $quantity ) {
		if ( ! $passed || ! WC()->cart ) {
			return $passed;
		}
		$adding_sub = self::is_subscription( wc_get_product( $product_id ) );
		$cart_has   = false;
		$cart_sub   = false;
		foreach ( WC()->cart->get_cart() as $item ) {
			$cart_has = true;
			if ( ! empty( $item['data'] ) && self::is_subscription( $item['data'] ) ) {
				$cart_sub = true;
			}
		}
		if ( ( $adding_sub && $cart_has ) || ( ! $adding_sub && $cart_sub ) ) {
			wc_add_notice( __( 'Subscriptions are purchased on their own. Please complete or empty your current cart first.', 'handypay-for-woocommerce' ), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * What the shopper pays today for a subscription line: nothing for the
	 * product during a free trial, plus any sign-up fee. The recurring price
	 * itself is billed by HandyPay from the product's own price.
	 */
	public static function adjust_cart_prices( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) ) {
				continue;
			}
			$config = self::config( $item['data'] );
			if ( ! $config || ( 0 === $config['trial_days'] && 0.0 === (float) $config['signup_fee'] ) ) {
				continue;
			}
			$fresh = wc_get_product( $item['data']->get_id() );
			if ( ! $fresh ) {
				continue;
			}
			$recurring = (float) $fresh->get_price( 'edit' );
			$today     = ( $config['trial_days'] > 0 ? 0 : $recurring ) + (float) $config['signup_fee'];
			$item['data']->set_price( $today );
		}
	}

	/** Show the schedule on order lines, emails, and the admin order screen. */
	public static function add_line_item_meta( $item, $cart_item_key, $values ) {
		$product = isset( $values['data'] ) ? $values['data'] : null;
		$config  = $product ? self::config( $product ) : null;
		if ( ! $config ) {
			return;
		}
		$fresh = wc_get_product( $product->get_id() );
		$item->add_meta_data( __( 'Billing', 'handypay-for-woocommerce' ), self::interval_label( $config['interval'], $config['interval_count'] ), true );
		if ( $fresh ) {
			$item->add_meta_data( __( 'Recurring price', 'handypay-for-woocommerce' ), wp_strip_all_tags( wc_price( (float) $fresh->get_price( 'edit' ) ) ), true );
		}
		if ( $config['trial_days'] > 0 ) {
			/* translators: %d: number of trial days */
			$item->add_meta_data( __( 'Free trial', 'handypay-for-woocommerce' ), sprintf( _n( '%d day', '%d days', $config['trial_days'], 'handypay-for-woocommerce' ), $config['trial_days'] ), true );
		}
	}

	/**
	 * The subscription line of an order (there is at most one), or null.
	 *
	 * @return array{item:WC_Order_Item_Product,product:WC_Product,config:array}|WP_Error|null
	 */
	public static function order_subscription_line( $order ) {
		$found = null;
		$count = 0;
		foreach ( $order->get_items() as $item ) {
			$count++;
			$product = $item->get_product();
			$config  = $product ? self::config( $product ) : null;
			if ( $config ) {
				$found = array( 'item' => $item, 'product' => $product, 'config' => $config );
			}
		}
		if ( ! $found ) {
			return null;
		}
		if ( $count > 1 ) {
			return new WP_Error(
				'handypay_mixed_cart',
				__( 'Subscriptions must be purchased on their own. Please check out the recurring item separately.', 'handypay-for-woocommerce' )
			);
		}
		return $found;
	}
}
