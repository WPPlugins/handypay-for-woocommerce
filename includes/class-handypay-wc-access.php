<?php
/**
 * What an active subscription unlocks.
 *
 * Keeps a per-user summary of their subscriptions, grants and revokes the
 * role configured on the product, and exposes the gate for themes and content:
 *   - handypay_wc_user_has_active_subscription( $user_id, $product_id )
 *   - [handypay_members product="123" message="..."] ... [/handypay_members]
 *   - the "Members only (HandyPay)" block
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Access {

	const USER_META    = '_handypay_wc_subscriptions';
	const GRANTED_META = '_handypay_wc_granted_roles';

	public static function init() {
		add_action( 'handypay_wc_subscription_status_changed', array( __CLASS__, 'sync_user' ), 10, 3 );
		add_shortcode( 'handypay_members', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
	}

	/** Days a past-due subscriber keeps access while HandyPay retries the card. */
	public static function grace_days() {
		$settings = get_option( 'woocommerce_handypay_settings', array() );
		$days     = isset( $settings['past_due_grace_days'] ) ? (int) $settings['past_due_grace_days'] : 3;
		return max( 0, min( 60, $days ) );
	}

	/** Keep the user's summary and role in step with a subscription's status. */
	public static function sync_user( WC_Order $order, $old_status, $new_status ) {
		$user_id = (int) $order->get_customer_id();
		if ( ! $user_id ) {
			return; // guest checkout: nothing to unlock on this site
		}
		$record = Handypay_WC_Subscription::record( $order );
		$config = $record['product'] ? Handypay_WC_Product::config( $record['product'] ) : null;
		$role   = $config ? $config['role'] : '';

		$subs = get_user_meta( $user_id, self::USER_META, true );
		$subs = is_array( $subs ) ? $subs : array();
		$subs[ $order->get_id() ] = array(
			'product_id' => $record['product'] ? $record['product']->get_id() : 0,
			'status'     => $record['status'],
			'period_end' => $record['period_end'],
			'role'       => $role,
			'updated'    => time(),
		);
		update_user_meta( $user_id, self::USER_META, $subs );

		$active = Handypay_WC_Subscription::is_access_active( $record, self::grace_days() );
		if ( $active && $role ) {
			self::grant_role( $user_id, $role, $order->get_id() );
		} elseif ( ! $active ) {
			// Everything this subscription ever granted, whatever the product
			// says now: its role may have been changed or cleared since.
			$granted = get_user_meta( $user_id, self::GRANTED_META, true );
			foreach ( is_array( $granted ) ? $granted : array() as $given => $orders ) {
				if ( in_array( (int) $order->get_id(), array_map( 'intval', (array) $orders ), true ) ) {
					self::revoke_role( $user_id, $given, $order->get_id() );
				}
			}
		}

		/**
		 * Fires when a customer's access changes because of a subscription.
		 *
		 * @param int      $user_id Customer.
		 * @param WC_Order $order   Signup order.
		 * @param bool     $active  Whether the customer currently has access.
		 */
		do_action( 'handypay_wc_access_changed', $user_id, $order, $active );
	}

	private static function grant_role( $user_id, $role, $order_id ) {
		$user = get_userdata( $user_id );
		// The product's role setting can be written by anyone who may edit
		// products (REST API, imports), so the check that counts is here.
		if ( ! $user || ! Handypay_WC_Product::is_grantable_role( $role ) ) {
			return;
		}
		$granted = get_user_meta( $user_id, self::GRANTED_META, true );
		$granted = is_array( $granted ) ? $granted : array();
		if ( ! in_array( $role, (array) $user->roles, true ) ) {
			$user->add_role( $role );
		} elseif ( ! isset( $granted[ $role ] ) ) {
			return; // the user already had this role for another reason; never take it away later
		}
		$granted[ $role ] = isset( $granted[ $role ] ) ? array_unique( array_merge( (array) $granted[ $role ], array( (int) $order_id ) ) ) : array( (int) $order_id );
		update_user_meta( $user_id, self::GRANTED_META, $granted );
	}

	private static function revoke_role( $user_id, $role, $order_id ) {
		$granted = get_user_meta( $user_id, self::GRANTED_META, true );
		$granted = is_array( $granted ) ? $granted : array();
		if ( ! isset( $granted[ $role ] ) ) {
			return; // not ours to remove
		}
		$granted[ $role ] = array_values( array_diff( (array) $granted[ $role ], array( (int) $order_id ) ) );
		if ( empty( $granted[ $role ] ) ) {
			unset( $granted[ $role ] );
			$user = get_userdata( $user_id );
			if ( $user && count( (array) $user->roles ) > 1 ) {
				$user->remove_role( $role );
			} elseif ( $user ) {
				// Never leave a user with no role at all.
				$user->set_role( get_option( 'default_role', 'subscriber' ) );
			}
		}
		update_user_meta( $user_id, self::GRANTED_META, $granted );
	}

	/**
	 * Does the user currently have an active HandyPay subscription (optionally
	 * to a specific product)? Falls back to the orders when the summary is
	 * missing, and refreshes it.
	 */
	public static function user_has_active_subscription( $user_id = 0, $product_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$product_id = (int) $product_id;
		$grace      = self::grace_days();
		$subs       = get_user_meta( $user_id, self::USER_META, true );

		if ( ! is_array( $subs ) ) {
			$subs = array();
			foreach ( Handypay_WC_Subscription::for_customer( $user_id ) as $order ) {
				$record = Handypay_WC_Subscription::record( $order );
				$subs[ $order->get_id() ] = array(
					'product_id' => $record['product'] ? $record['product']->get_id() : 0,
					'status'     => $record['status'],
					'period_end' => $record['period_end'],
					'role'       => '',
					'updated'    => time(),
				);
			}
			update_user_meta( $user_id, self::USER_META, $subs );
		}

		foreach ( $subs as $sub ) {
			if ( $product_id && (int) ( $sub['product_id'] ?? 0 ) !== $product_id ) {
				continue;
			}
			$record = array( 'status' => (string) ( $sub['status'] ?? '' ), 'period_end' => (int) ( $sub['period_end'] ?? 0 ) );
			if ( Handypay_WC_Subscription::is_access_active( $record, $grace ) ) {
				return true;
			}
		}
		return false;
	}

	/** The locked-content notice shown to non-subscribers. */
	public static function locked_markup( $product_id, $message ) {
		$message = $message ? $message : __( 'This content is for subscribers.', 'handypay-for-woocommerce' );
		$html    = '<div class="handypay-wc-members-locked"><p>' . esc_html( $message ) . '</p>';
		$links   = array();
		if ( $product_id && ( $product = wc_get_product( $product_id ) ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$links[] = '<a class="button" href="' . esc_url( $product->get_permalink() ) . '">' . esc_html__( 'Subscribe', 'handypay-for-woocommerce' ) . '</a>';
		}
		if ( ! is_user_logged_in() ) {
			$links[] = '<a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Already subscribed? Log in', 'handypay-for-woocommerce' ) . '</a>';
		}
		if ( $links ) {
			$html .= '<p class="handypay-wc-members-locked__actions">' . implode( ' ', $links ) . '</p>';
		}
		return $html . '</div>';
	}

	/** [handypay_members product="123" message="..."]content[/handypay_members] */
	public static function shortcode( $atts, $content = '' ) {
		$atts = shortcode_atts( array( 'product' => 0, 'message' => '' ), $atts, 'handypay_members' );
		if ( self::user_has_active_subscription( 0, (int) $atts['product'] ) ) {
			return do_shortcode( $content );
		}
		return self::locked_markup( (int) $atts['product'], (string) $atts['message'] );
	}

	/** Dynamic "Members only" block wrapping any inner blocks. */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'handypay-wc-members-block',
			HANDYPAY_WC_URL . 'assets/js/handypay-wc-members-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			HANDYPAY_WC_VERSION,
			true
		);
		register_block_type(
			'handypay/members-only',
			array(
				'editor_script'   => 'handypay-wc-members-block',
				'attributes'      => array(
					'productId' => array( 'type' => 'number', 'default' => 0 ),
					'message'   => array( 'type' => 'string', 'default' => '' ),
				),
				'render_callback' => array( __CLASS__, 'render_block' ),
			)
		);
	}

	public static function render_block( $attributes, $content ) {
		$product_id = isset( $attributes['productId'] ) ? (int) $attributes['productId'] : 0;
		if ( self::user_has_active_subscription( 0, $product_id ) ) {
			return $content;
		}
		return self::locked_markup( $product_id, isset( $attributes['message'] ) ? (string) $attributes['message'] : '' );
	}
}
