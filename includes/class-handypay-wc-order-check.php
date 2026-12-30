<?php
/**
 * One-time check for orders that version 1.2.0 may have marked paid by mistake.
 *
 * On stores using WooCommerce's older order storage, 1.2.0 could attach a
 * HandyPay payment made somewhere else (a pay button, a booking) to the
 * store's newest order. This asks HandyPay about each order paid since that
 * release and lists the ones it has no payment for. It only reads; what to do
 * about an order is up to the merchant.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Order_Check {

	/** array{after:int,checked:int,unsure:int,done:bool} or absent when no check is needed. */
	const OPTION = 'handypay_wc_order_check';
	const ACTION = 'handypay_wc_order_check';
	const BATCH  = 25;
	/** The day 1.2.0 was released. */
	const SINCE  = '2026-09-01';

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Called once when a store moves from an older version to this one. No
	 * version means a new store or one that deleted 1.2.0 first; a new store has
	 * no orders to check.
	 */
	public static function offer_after_upgrade( $from_version ) {
		if ( in_array( (string) $from_version, array( '', '1.2.0' ), true ) && false === get_option( self::OPTION ) && Handypay_WC_Subscription::has_used_post_storage() && self::candidates( 0, 1 ) ) {
			update_option( self::OPTION, array( 'after' => 0, 'checked' => 0, 'unsure' => 0, 'done' => false ), false );
		}
	}

	/** Orders that carry a HandyPay payment id and were not created by us as renewals. */
	private static function candidates( $after_id, $limit ) {
		return Handypay_WC_Subscription::orders_with_payment_since( self::SINCE, $after_id, $limit );
	}

	public static function handle() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'handypay-for-woocommerce' ) );
		}
		$state = get_option( self::OPTION );
		if ( is_array( $state ) ) {
			if ( isset( $_POST['dismiss'] ) ) {
				$state['done'] = true;
			} elseif ( empty( $state['done'] ) ) {
				$state = self::run_batch( $state );
			}
			update_option( self::OPTION, $state, false );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	private static function run_batch( array $state ) {
		$orders = self::candidates( $state['after'], self::BATCH );
		$client = new Handypay_Api_Client();
		foreach ( $orders as $order ) {
			$paid = self::is_really_paid( $order, $client );
			if ( is_wp_error( $paid ) ) {
				break; // HandyPay is busy or unreachable: carry on from here next time
			}
			$state['after'] = $order->get_id();
			$state['checked']++;
			if ( null === $paid ) {
				$state['unsure']++;
			} elseif ( ! $paid ) {
				Handypay_WC_Settlement::flag_for_review(
					$order->get_id(),
					__( 'This order was marked as paid, but HandyPay has no payment for it. Check it before you send anything, or contact the customer if you already did.', 'handypay-for-woocommerce' )
				);
			}
		}
		$state['done'] = count( $orders ) < self::BATCH && ( ! $orders || end( $orders )->get_id() === $state['after'] );
		return $state;
	}

	/** @return bool|null|WP_Error Null when HandyPay cannot say, for example after connecting another account. */
	private static function is_really_paid( WC_Order $order, $client ) {
		if ( ! $order->is_paid() && ! $order->get_date_paid() ) {
			return true; // never released, so nothing to undo
		}
		$session = (string) $order->get_meta( '_handypay_session' );
		if ( '' === $session ) {
			return false; // never opened a HandyPay checkout, yet carries a HandyPay payment
		}
		if ( ( '0' === (string) $order->get_meta( '_handypay_livemode' ) ) !== handypay_wc_is_test_mode() ) {
			return null; // made in the other mode; this key cannot see it
		}
		$resp = $client->get_payment_session( $session );
		if ( is_wp_error( $resp ) ) {
			$data   = $resp->get_error_data();
			$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
			return 404 === $status ? null : $resp;
		}
		return in_array( (string) ( $resp['payment_status'] ?? '' ), array( 'paid', 'no_payment_required' ), true );
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HandyPay: please check your recent orders', 'handypay-for-woocommerce' ) . '</strong><br>'
			. esc_html__( 'Version 1.2.0 had a fault that could mark an unpaid order as paid on some stores. It is fixed, but it may have happened before you updated. This compares your orders since September with HandyPay and changes nothing.', 'handypay-for-woocommerce' );
		if ( $state['checked'] > 0 ) {
			echo '<br>' . esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order checked so far.', '%d orders checked so far.', $state['checked'], 'handypay-for-woocommerce' ),
					$state['checked']
				)
			);
		}
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		$look = doing_action( 'handypay_app_notices' ) ? array( 'hpu-btn hpu-btn--sm hpu-btn--primary', 'hpu-btn hpu-btn--sm' ) : array( 'button button-primary', 'button' );
		echo '<button type="submit" class="' . esc_attr( $look[0] ) . '">' . esc_html( $state['checked'] > 0 ? __( 'Check more orders', 'handypay-for-woocommerce' ) : __( 'Check my orders', 'handypay-for-woocommerce' ) ) . '</button> '
			. '<button type="submit" name="dismiss" value="1" class="' . esc_attr( $look[1] ) . '">' . esc_html__( 'Skip', 'handypay-for-woocommerce' ) . '</button></p></form></div>';
	}
}
