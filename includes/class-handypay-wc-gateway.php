<?php
/**
 * HandyPay WooCommerce payment gateway.
 *
 * Hosted checkout - customers are redirected to HandyPay's secure hosted page
 * to pay (PCI SAQ-A), then returned to the store. Raw card data never touches
 * this server.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'handypay';
		$this->icon               = HANDYPAY_WC_URL . 'assets/img/logo-mark.svg';
		$this->method_title       = __( 'HandyPay', 'handypay-for-woocommerce');
		$this->method_description = __( 'Accept card payments at checkout and settle to a local bank account - built for the Caribbean: Jamaica, Trinidad &amp; Tobago, St. Lucia, Antigua, Guyana, the Bahamas (plus major markets). Customers pay on HandyPay\'s secure hosted page, so card data never touches your server.', 'handypay-for-woocommerce');
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', __( 'Card / HandyPay', 'handypay-for-woocommerce') );
		$this->description = $this->get_option( 'description', __( 'Pay securely with HandyPay.', 'handypay-for-woocommerce') );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'maybe_confirm_on_return' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'handypay-for-woocommerce'),
				'type'    => 'checkbox',
				'label'   => __( 'Enable HandyPay', 'handypay-for-woocommerce'),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'handypay-for-woocommerce'),
				'type'        => 'text',
				'description' => __( 'What customers see at checkout.', 'handypay-for-woocommerce'),
				'default'     => __( 'Card / HandyPay', 'handypay-for-woocommerce'),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'   => __( 'Description', 'handypay-for-woocommerce'),
				'type'    => 'textarea',
				'default' => __( 'Pay securely with HandyPay.', 'handypay-for-woocommerce'),
			),
			'more'          => array(
				'title'       => __( 'More from HandyPay', 'handypay-for-woocommerce'),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: 1: HandyPay Payments link, 2: HandyPay Bookings link */
					__( 'Part of the HandyPay suite - one merchant account, paid to your local Caribbean bank. Also use %1$s for pay buttons &amp; links anywhere, and %2$s to take appointments with deposits.', 'handypay-for-woocommerce'),
					'<a href="' . esc_url( admin_url( 'admin.php?page=handypay' ) ) . '">' . esc_html__( 'HandyPay Payments', 'handypay-for-woocommerce') . '</a>',
					'<a href="' . esc_url( class_exists( 'Hpb_Admin' ) ? admin_url( 'admin.php?page=hpb' ) : 'https://handypay.me' ) . '">' . esc_html__( 'HandyPay Bookings', 'handypay-for-woocommerce') . '</a>'
				) . ' ' . sprintf(
					/* translators: 1: Pro plan link, 2: feedback link */
					__( 'On HandyPay Pro your per-transaction fee drops — %1$s. Something broken or missing? %2$s.', 'handypay-for-woocommerce'),
					'<a href="' . esc_url( class_exists( 'Handypay_Plan' ) ? admin_url( 'admin.php?page=handypay-plan' ) : 'https://merchant.handypay.me/dashboard/upgrade?source=wp-plugin' ) . '"' . ( class_exists( 'Handypay_Plan' ) ? '' : ' target="_blank" rel="noopener"' ) . '>' . esc_html__( 'see plans &amp; upgrade', 'handypay-for-woocommerce') . '</a>',
					'<a href="' . esc_url( class_exists( 'Handypay_Feedback' ) ? admin_url( 'admin.php?page=handypay&hp_feedback=1' ) : 'mailto:support@tryhandypay.com' ) . '">' . esc_html__( 'Send us feedback', 'handypay-for-woocommerce') . '</a>'
				),
			),
		);
	}

	/** Only offer the gateway when the HandyPay connection is configured. */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}
		$client = new Handypay_Api_Client();
		return $client->is_configured() && parent::is_available();
	}

	public function process_payment( $order_id ) {
		$order  = wc_get_order( $order_id );
		$client = new Handypay_Api_Client();

		$amount_cents = (int) round( (float) $order->get_total() * 100 );
		if ( $amount_cents <= 0 ) {
			wc_add_notice( __( 'Invalid order total.', 'handypay-for-woocommerce'), 'error' );
			return array( 'result' => 'failure' );
		}

		$return_url = add_query_arg( 'hp_return', '1', $this->get_return_url( $order ) );

		$resp = $client->create_payment_session(
			array(
				'amount_cents'   => $amount_cents,
				'currency'       => $order->get_currency(),
				'name'           => sprintf( /* translators: %s: order number */ __( 'Order %s', 'handypay-for-woocommerce'), $order->get_order_number() ),
				'quantity'       => 1,
				'customer_email' => $order->get_billing_email(),
				'success_url'    => $return_url,
				'cancel_url'     => $order->get_cancel_order_url(),
				'metadata'       => array(
					'wc_order_id'    => (string) $order_id,
					'source'         => 'woocommerce',
					'order_ref'      => (string) $order_id,
					'order_type'     => 'wc_order',
					'site_url'       => home_url( '/' ),
					'plugin'         => 'handypay-for-woocommerce',
					'plugin_version' => HANDYPAY_WC_VERSION,
					'customer_email' => $order->get_billing_email(),
					'customer_name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			// Banned merchant (HTTP 403 / "account_suspended"): show the shopper a
			// clean, neutral checkout notice rather than the internal support copy.
			if ( 'handypay_suspended' === $resp->get_error_code() ) {
				wc_add_notice( __( 'Payments are temporarily unavailable. Please try again later.', 'handypay-for-woocommerce'), 'error' );
				return array( 'result' => 'failure' );
			}
			wc_add_notice( __( 'Payment could not be started: ', 'handypay-for-woocommerce') . $resp->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$session_id   = (string) ( $resp['session_id'] ?? $resp['id'] ?? '' );
		$checkout_url = (string) ( $resp['url'] ?? $resp['checkout_url'] ?? '' );
		if ( '' === $checkout_url ) {
			wc_add_notice( __( 'Payment could not be started. Please try again.', 'handypay-for-woocommerce'), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( $session_id ) {
			$order->update_meta_data( '_handypay_session', $session_id );
			$order->save();
		}
		$order->update_status( 'pending', __( 'Awaiting HandyPay payment.', 'handypay-for-woocommerce') );
		WC()->cart->empty_cart();

		// Redirect to HandyPay's hosted checkout.
		return array(
			'result'   => 'success',
			'redirect' => $checkout_url,
		);
	}

	/** On the order-received page, verify the session and complete if paid. */
	public function maybe_confirm_on_return( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		$session_id = $order->get_meta( '_handypay_session' );
		if ( ! $session_id ) {
			return;
		}
		$client = new Handypay_Api_Client();
		$resp   = $client->get_payment_session( $session_id );
		if ( is_wp_error( $resp ) ) {
			return;
		}
		$status = (string) ( $resp['status'] ?? $resp['payment_status'] ?? '' );
		// A completed session can still be unpaid when a delayed-notification
		// method is processing — the webhook settles those; don't pre-complete.
		$pay_status = (string) ( $resp['payment_status'] ?? '' );
		if ( 'unpaid' === $pay_status ) {
			return;
		}
		if ( in_array( $status, array( 'paid', 'complete', 'completed', 'succeeded' ), true ) ) {
			$order->payment_complete( $session_id );
			$order->add_order_note( __( 'Payment confirmed by HandyPay on return.', 'handypay-for-woocommerce') );
		}
	}

	/**
	 * Refund a HandyPay order from the WooCommerce dashboard (full or partial).
	 *
	 * WooCommerce calls this when an admin issues a refund. We resolve the
	 * HandyPay session stored at checkout and ask the API to refund it; the
	 * backend resolves the underlying PaymentIntent / charge.
	 *
	 * @param int    $order_id Order ID.
	 * @param float  $amount   Amount to refund (null/empty = full refund).
	 * @param string $reason   Optional reason supplied by the admin.
	 * @return bool|WP_Error  true on success, WP_Error on failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			return new WP_Error( 'handypay_refund', __( 'HandyPay Payments plugin is required for refunds.', 'handypay-for-woocommerce') );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'handypay_refund', __( 'Order not found.', 'handypay-for-woocommerce') );
		}

		$session_id = $order->get_meta( '_handypay_session' );
		if ( ! $session_id ) {
			return new WP_Error( 'handypay_refund', __( 'No HandyPay payment session is stored for this order.', 'handypay-for-woocommerce') );
		}

		$client = new Handypay_Api_Client();
		$resp   = $client->create_refund(
			array(
				'session_id'   => $session_id,
				'amount_cents' => $amount ? (int) round( (float) $amount * 100 ) : 0,
				'reason'       => $reason,
			)
		);

		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: refund amount, 2: reason */
				__( 'Refunded %1$s via HandyPay.%2$s', 'handypay-for-woocommerce'),
				$amount ? wc_price( $amount, array( 'currency' => $order->get_currency() ) ) : __( 'full amount', 'handypay-for-woocommerce'),
				$reason ? ' ' . sprintf( /* translators: %s: reason */ __( 'Reason: %s', 'handypay-for-woocommerce'), $reason ) : ''
			)
		);

		return true;
	}
}
