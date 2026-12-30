<?php
/**
 * HandyPay WooCommerce payment gateway.
 *
 * Hosted checkout - customers are redirected to HandyPay's secure hosted page
 * to pay (PCI SAQ-A), then returned to the store. Raw card data never touches
 * this server. One-time orders open a payment session; orders containing a
 * HandyPay subscription product open a subscription session instead.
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
		$this->method_title       = __( 'HandyPay', 'handypay-for-woocommerce' );
		$this->method_description = __( 'Accept card payments and subscriptions at checkout and settle to a local bank account - built for the Caribbean: Jamaica, Trinidad &amp; Tobago, St. Lucia, Antigua, Guyana, the Bahamas (plus major markets). Customers pay on HandyPay\'s secure hosted page, so card data never touches your server.', 'handypay-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', __( 'Card / HandyPay', 'handypay-for-woocommerce' ) );
		$this->description = $this->get_option( 'description', __( 'Pay securely with HandyPay.', 'handypay-for-woocommerce' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'maybe_confirm_on_return' ) );
	}

	/** The logo beside the title at checkout. WooCommerce prints it without a size, and many themes then show it at its full 512 pixels. */
	public function get_icon() {
		$icon = '<img src="' . esc_url( $this->icon ) . '" alt="" width="24" height="24" style="width:24px;height:24px;max-width:24px" />';
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'              => array(
				'title'   => __( 'Enable/Disable', 'handypay-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable HandyPay', 'handypay-for-woocommerce' ),
				'default' => 'no',
			),
			'title'                => array(
				'title'       => __( 'Title', 'handypay-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What customers see at checkout.', 'handypay-for-woocommerce' ),
				'default'     => __( 'Card / HandyPay', 'handypay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'          => array(
				'title'   => __( 'Description', 'handypay-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay securely with HandyPay.', 'handypay-for-woocommerce' ),
			),
			'subscriptions'        => array(
				'title'       => __( 'Subscriptions', 'handypay-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: link to the subscriptions list */
					__( 'Mark any simple or variable product as a HandyPay subscription under Product data. Renewals become their own orders, customers manage their card and cancel from My Account, and you can manage every subscription from %s.', 'handypay-for-woocommerce' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=handypay-wc-subscriptions' ) ) . '">' . esc_html__( 'WooCommerce → Subscriptions', 'handypay-for-woocommerce' ) . '</a>'
				),
			),
			'past_due_grace_days'  => array(
				'title'             => __( 'Past-due grace period (days)', 'handypay-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'How long a subscriber keeps unlocked content and their granted role after a renewal payment fails, while HandyPay retries the card. 0 removes access immediately.', 'handypay-for-woocommerce' ),
				'default'           => '3',
				'desc_tip'          => true,
				'custom_attributes' => array( 'min' => '0', 'max' => '60', 'step' => '1' ),
			),
			'more'                 => array(
				'title'       => __( 'More from HandyPay', 'handypay-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: 1: HandyPay Payments link, 2: HandyPay Bookings link */
					__( 'Part of the HandyPay suite - one merchant account, paid to your local Caribbean bank. Also use %1$s for pay buttons &amp; links anywhere, and %2$s to take appointments with deposits. <a href="https://merchant.handypay.me/status" target="_blank" rel="noopener">System status</a> · <a href="https://tryhandypay.com/changelog" target="_blank" rel="noopener">What\'s new</a> · <a href="mailto:support@tryhandypay.com">Support</a>.', 'handypay-for-woocommerce' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=handypay' ) ) . '">' . esc_html__( 'HandyPay Payments', 'handypay-for-woocommerce' ) . '</a>',
					'<a href="' . esc_url( class_exists( 'Hpb_Admin' ) ? admin_url( 'admin.php?page=hpb' ) : 'https://handypay.me' ) . '">' . esc_html__( 'HandyPay Bookings', 'handypay-for-woocommerce' ) . '</a>'
				),
			),
		);
	}

	/** Is there a HandyPay key for the mode the shop is in? */
	public function is_account_connected() {
		return ! method_exists( 'Handypay_Settings', 'active_api_key' ) || '' !== (string) Handypay_Settings::active_api_key();
	}

	/** WooCommerce then opens this page instead of switching on something nobody can use. */
	public function needs_setup() {
		return ! $this->is_account_connected();
	}

	public function admin_options() {
		if ( $this->needs_setup() ) {
			$test_only = handypay_wc_is_test_mode() && '' !== (string) Handypay_Settings::get( 'api_key', '' );
			$text      = $test_only
				? __( 'Test mode is on but there is no test key, so nobody can pay. Add a test key in HandyPay Settings, or go live.', 'handypay-for-woocommerce' )
				: __( 'Connect your HandyPay account first. Until then customers do not see HandyPay at checkout.', 'handypay-for-woocommerce' );
			$button    = current_user_can( 'manage_options' )
				? '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . ( $test_only ? 'handypay-settings' : 'handypay-setup' ) ) ) . '">' . ( $test_only ? esc_html__( 'Open HandyPay settings', 'handypay-for-woocommerce' ) : esc_html__( 'Connect HandyPay', 'handypay-for-woocommerce' ) ) . '</a>'
				: esc_html__( 'Ask an administrator of this website to do it.', 'handypay-for-woocommerce' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . ' ' . $button . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		parent::admin_options();
	}

	/** Only offer the gateway when the HandyPay connection is configured. */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}
		$client = new Handypay_Api_Client();
		return $client->is_configured() && parent::is_available();
	}

	/** Say so wherever customers see the name when no real money will move. */
	public function get_title() {
		$title = parent::get_title();
		return handypay_wc_is_test_mode() ? self::test_title( $title ) : $title;
	}

	public function get_description() {
		$description = parent::get_description();
		return handypay_wc_is_test_mode() ? trim( self::test_description() . ' ' . $description ) : $description;
	}

	public static function test_title( $title ) {
		/* translators: %s: payment method name */
		return sprintf( __( '%s (TEST MODE)', 'handypay-for-woocommerce' ), $title );
	}

	public static function test_description() {
		return __( 'This store is in test mode. No real payment is taken and nothing will be shipped.', 'handypay-for-woocommerce' );
	}

	/**
	 * Every new checkout page uses part of the store's HandyPay allowance, and
	 * one address must not be able to use it all up. Says so and returns true
	 * when this visitor has to wait.
	 */
	private static function is_flooding() {
		// Before 1.2.1 the limiter's timer started again with every attempt.
		if ( ! class_exists( 'Handypay_Rate_Limit' ) || version_compare( HANDYPAY_VERSION, '1.2.1', '<' ) ) {
			return false;
		}
		// Behind a proxy that hides the visitors, all of them share its private
		// address. Counting them as one would close the checkout for everybody.
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated on the next lines.
		$ip     = (string) apply_filters( 'handypay_client_ip', $remote ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- HandyPay Payments' filter.
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || Handypay_Rate_Limit::allow( 'wc_checkout', 30, 200 ) ) {
			return false;
		}
		wc_add_notice( __( 'Too many payment attempts from your connection. Please wait a few minutes and try again.', 'handypay-for-woocommerce' ), 'error' );
		return true;
	}

	/** Metadata every session carries so webhooks can find the order. */
	private function session_metadata( WC_Order $order, $order_type ) {
		return array(
			'wc_order_id'    => (string) $order->get_id(),
			'source'         => 'woocommerce',
			'order_ref'      => (string) $order->get_id(),
			'order_type'     => $order_type,
			'site_url'       => Handypay_WC_Settlement::site_address(),
			'plugin'         => 'handypay-for-woocommerce',
			'plugin_version' => HANDYPAY_WC_VERSION,
			'customer_email' => $order->get_billing_email(),
			'customer_name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
		);
	}

	/** Show the shopper a clean notice for an API failure. What HandyPay said is for the shop, so it goes into the order. */
	private function fail( $resp, $prefix, $order = null ) {
		$data = is_wp_error( $resp ) ? $resp->get_error_data() : null;
		if ( is_wp_error( $resp ) && 'handypay_suspended' === $resp->get_error_code() ) {
			wc_add_notice( __( 'Payments are temporarily unavailable. Please try again later.', 'handypay-for-woocommerce' ), 'error' );
		} elseif ( is_array( $data ) && 429 === (int) ( $data['status'] ?? 0 ) ) {
			wc_add_notice( __( 'Checkout is busy right now. Please wait a minute and try again.', 'handypay-for-woocommerce' ), 'error' );
		} elseif ( is_wp_error( $resp ) && ( 'amount_too_small' === $resp->get_error_code() || current_user_can( 'manage_woocommerce' ) ) ) {
			wc_add_notice( $prefix . ' ' . $resp->get_error_message(), 'error' );
		} elseif ( is_wp_error( $resp ) ) {
			wc_add_notice( __( 'The payment could not be started. Please choose another way to pay, or contact the shop.', 'handypay-for-woocommerce' ), 'error' );
		} else {
			wc_add_notice( $prefix . ' ' . __( 'Please try again.', 'handypay-for-woocommerce' ), 'error' );
		}
		if ( $order && is_wp_error( $resp ) && $resp->get_error_message() !== $order->get_meta( '_handypay_last_refusal' ) ) {
			/* translators: %s: what HandyPay answered */
			$order->add_order_note( sprintf( __( 'HandyPay did not start the payment: %s', 'handypay-for-woocommerce' ), $resp->get_error_message() ) );
			$order->update_meta_data( '_handypay_last_refusal', $resp->get_error_message() );
			$order->save();
		}
		return array( 'result' => 'failure' );
	}

	public function process_payment( $order_id ) {
		$order  = wc_get_order( $order_id );
		$client = new Handypay_Api_Client();

		$line = Handypay_WC_Product::order_subscription_line( $order );
		if ( is_wp_error( $line ) ) {
			wc_add_notice( $line->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( $line ) {
			return $this->process_subscription_payment( $order, $client, $line );
		}

		$amount_cents = (int) round( (float) $order->get_total() * 100 );
		if ( $amount_cents <= 0 ) {
			wc_add_notice( __( 'Invalid order total.', 'handypay-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$return_url = add_query_arg( 'hp_return', '1', $this->get_return_url( $order ) );
		$args       = array(
			'amount_cents'   => $amount_cents,
			'currency'       => $order->get_currency(),
			'name'           => sprintf( /* translators: %s: order number */ __( 'Order %s', 'handypay-for-woocommerce' ), $order->get_order_number() ),
			'quantity'       => 1,
			'customer_email' => $order->get_billing_email(),
			'success_url'    => $return_url,
			'cancel_url'     => $order->get_cancel_order_url(),
			'metadata'       => $this->session_metadata( $order, 'wc_order' ),
		);
		$print      = self::fingerprint( $args );
		$open_url   = Handypay_WC_Settlement::open_session_url( $order, $print );
		if ( '' !== $open_url ) {
			return $this->send_to_checkout( $order, $open_url, __( 'Awaiting HandyPay payment.', 'handypay-for-woocommerce' ) );
		}

		if ( self::is_flooding() ) {
			return array( 'result' => 'failure' );
		}
		$resp = $client->create_payment_session( $args );
		if ( is_wp_error( $resp ) ) {
			return $this->fail( $resp, __( 'Payment could not be started:', 'handypay-for-woocommerce' ), $order );
		}

		$session_id   = (string) ( $resp['session_id'] ?? $resp['id'] ?? '' );
		$checkout_url = (string) ( $resp['url'] ?? $resp['checkout_url'] ?? '' );
		if ( '' === $checkout_url ) {
			return $this->fail( null, __( 'Payment could not be started.', 'handypay-for-woocommerce' ) );
		}

		if ( $session_id ) {
			Handypay_WC_Settlement::remember_session( $order, $session_id, self::session_details( $amount_cents, $checkout_url, $print ) );
			$order->save();
		}
		return $this->send_to_checkout( $order, $checkout_url, __( 'Awaiting HandyPay payment.', 'handypay-for-woocommerce' ) );
	}

	/** What to remember about a checkout page we opened. */
	private static function session_details( $amount_cents, $checkout_url, $print ) {
		return array(
			'amount' => $amount_cents,
			// Which world minted the session; test orders must never read as revenue.
			'live'   => handypay_wc_is_test_mode() ? 0 : 1,
			'url'    => $checkout_url,
			'print'  => $print,
		);
	}

	/**
	 * Identifies what a checkout page charges, to whom, on which account. The
	 * cancel link and metadata change on every try without changing the payment.
	 */
	private static function fingerprint( array $args ) {
		unset( $args['cancel_url'], $args['metadata'] );
		$account = method_exists( 'Handypay_Settings', 'active_api_key' ) ? Handypay_Settings::active_api_key() : '';
		return wp_hash( wp_json_encode( $args ) . '|' . $account );
	}

	private function send_to_checkout( WC_Order $order, $checkout_url, $note ) {
		$order->update_status( 'pending', $note );
		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $checkout_url,
		);
	}

	/** Major-unit float to minor units. */
	private static function cents( $amount ) {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Split what the shopper pays today into the recurring amount HandyPay
	 * bills every period and the one-time items billed on the first invoice
	 * only. The pieces always add up to the WooCommerce order total, so the
	 * order and the charge agree to the cent.
	 *
	 * @return array{recurring_cents:int,setup_items:array,trial_days:int,today_cents:int}
	 */
	public static function subscription_amounts( WC_Order $order, array $line ) {
		$item    = $line['item'];
		$product = $line['product'];
		$config  = $line['config'];
		$qty     = max( 1, (int) $item->get_quantity() );
		$fresh   = wc_get_product( $product->get_id() ) ?: $product;

		$line_total = (float) $item->get_total() + (float) $item->get_total_tax();
		$shipping   = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
		$fees       = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$fees += (float) $fee->get_total() + (float) $fee->get_total_tax();
		}

		$unit_price  = (float) $fresh->get_price( 'edit' );
		$recurring   = $unit_price * $qty;
		$signup_fee  = (float) $config['signup_fee'] * $qty;
		$today_base  = ( $config['trial_days'] > 0 ? 0 : $recurring ) + $signup_fee;
		$setup_items = array();

		if ( $config['trial_days'] > 0 ) {
			// Nothing of the product is due today; the recurring price comes
			// straight from the product, tax included where the store charges it.
			$recurring_amount = wc_tax_enabled() && $fresh->is_taxable()
				? wc_get_price_including_tax( $fresh, array( 'qty' => $qty, 'price' => $unit_price ) )
				: $recurring;
			$recurring_cents  = self::cents( $recurring_amount );
			$signup_cents     = self::cents( $line_total );
		} elseif ( $signup_fee > 0 && $today_base > 0 ) {
			$recurring_cents = (int) round( self::cents( $line_total ) * ( $recurring / $today_base ) );
			$signup_cents    = self::cents( $line_total ) - $recurring_cents;
		} else {
			$recurring_cents = self::cents( $line_total );
			$signup_cents    = 0;
		}

		if ( $signup_cents > 0 ) {
			$setup_items[] = array(
				'name'         => __( 'Sign-up fee', 'handypay-for-woocommerce' ),
				'amount_cents' => $signup_cents,
				'quantity'     => 1,
			);
		}
		if ( $shipping > 0 ) {
			if ( ! $config['ship_once'] ) {
				$recurring_cents += self::cents( $shipping );
			}
			// During a trial the recurring part is not charged today, so today's
			// delivery has to be billed on its own even when shipping recurs.
			if ( $config['ship_once'] || $config['trial_days'] > 0 ) {
				$setup_items[] = array(
					'name'         => __( 'Shipping', 'handypay-for-woocommerce' ),
					'amount_cents' => self::cents( $shipping ),
					'quantity'     => 1,
				);
			}
		}
		if ( $fees > 0 ) {
			$setup_items[] = array(
				'name'         => __( 'Fees', 'handypay-for-woocommerce' ),
				'amount_cents' => self::cents( $fees ),
				'quantity'     => 1,
			);
		}

		return array(
			'recurring_cents' => $recurring_cents,
			'setup_items'     => $setup_items,
			'trial_days'      => (int) $config['trial_days'],
			'today_cents'     => ( $config['trial_days'] > 0 ? 0 : $recurring_cents ) + array_sum( array_column( $setup_items, 'amount_cents' ) ),
		);
	}

	/**
	 * Subscription checkout: hosted Checkout Session in subscription mode.
	 */
	private function process_subscription_payment( WC_Order $order, $client, array $line ) {
		if ( ! method_exists( $client, 'create_subscription_session' ) ) {
			wc_add_notice( __( 'Subscriptions require HandyPay Payments 1.2.0 or newer. Update HandyPay Payments and try again.', 'handypay-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Handypay_WC_Product::coupons_allowed() && $order->get_coupon_codes() ) {
			wc_add_notice( Handypay_WC_Product::coupon_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$amounts = self::subscription_amounts( $order, $line );
		if ( $amounts['recurring_cents'] <= 0 ) {
			wc_add_notice( __( 'This subscription has no recurring price. Please contact the store.', 'handypay-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// The pieces must add up to the order total, give or take rounding.
		// Store credit and other negative fees cannot be passed on, and the
		// customer must not be charged more than the total they agreed to.
		if ( abs( $amounts['today_cents'] - self::cents( $order->get_total() ) ) > 2 * pow( 10, max( 0, 2 - wc_get_price_decimals() ) ) ) {
			wc_add_notice( __( 'This subscription cannot be combined with a discount, credit or extra fee. Please remove it and try again, or contact the store.', 'handypay-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$config     = $line['config'];
		$product    = $line['product'];
		$qty        = max( 1, (int) $line['item']->get_quantity() );
		$name       = $qty > 1 ? sprintf( '%1$s × %2$d', $product->get_name(), $qty ) : $product->get_name();
		$return_url = add_query_arg( 'hp_return', '1', $this->get_return_url( $order ) );
		$metadata   = $this->session_metadata( $order, 'wc_subscription' );
		$metadata['wc_product_id'] = (string) Handypay_WC_Product::parent_id( $product );

		$args = array(
			'amount_cents'   => $amounts['recurring_cents'],
			'currency'       => $order->get_currency(),
			'interval'       => $config['interval'],
			'interval_count' => $config['interval_count'],
			'name'           => $name,
			'quantity'       => 1,
			'customer_email' => $order->get_billing_email(),
			'success_url'    => $return_url,
			'cancel_url'     => $order->get_cancel_order_url(),
			'metadata'       => $metadata,
		);
		if ( $amounts['trial_days'] > 0 ) {
			$args['trial_period_days'] = $amounts['trial_days'];
		}
		if ( $amounts['setup_items'] ) {
			$args['setup_items'] = $amounts['setup_items'];
		}
		// Reuse the HandyPay customer from an earlier subscription so renewals,
		// receipts and the manage page all show one customer.
		if ( $order->get_customer_id() ) {
			$previous = Handypay_WC_Subscription::for_customer( $order->get_customer_id() );
			$want_live = ! handypay_wc_is_test_mode();
			foreach ( $previous as $prev ) {
				$cus       = (string) $prev->get_meta( Handypay_WC_Subscription::META_CUSTOMER );
				$prev_live = '0' !== (string) $prev->get_meta( '_handypay_livemode' );
				if ( $cus && $prev_live === $want_live ) {
					$args['customer_id'] = $cus;
					break;
				}
			}
		}

		$print    = self::fingerprint( $args );
		$open_url = Handypay_WC_Settlement::open_session_url( $order, $print );
		if ( '' !== $open_url ) {
			return $this->send_to_checkout( $order, $open_url, __( 'Awaiting HandyPay subscription signup.', 'handypay-for-woocommerce' ) );
		}

		if ( self::is_flooding() ) {
			return array( 'result' => 'failure' );
		}
		$resp = $client->create_subscription_session( $args );
		if ( is_wp_error( $resp ) ) {
			return $this->fail( $resp, __( 'Subscription could not be started:', 'handypay-for-woocommerce' ), $order );
		}

		$session_id   = (string) ( $resp['session_id'] ?? $resp['id'] ?? '' );
		$checkout_url = (string) ( $resp['url'] ?? $resp['checkout_url'] ?? '' );
		if ( '' === $checkout_url ) {
			return $this->fail( null, __( 'Subscription could not be started.', 'handypay-for-woocommerce' ) );
		}

		$details = self::session_details( $amounts['today_cents'], $checkout_url, $print );
		if ( $session_id ) {
			Handypay_WC_Settlement::remember_session( $order, $session_id, $details );
		}
		$order->update_meta_data( '_handypay_livemode', (string) $details['live'] );
		$order->update_meta_data( '_handypay_subscription', 'yes' );
		$order->update_meta_data( Handypay_WC_Subscription::META_PRODUCT, (string) Handypay_WC_Product::parent_id( $product ) );
		$order->update_meta_data( '_handypay_subscription_recurring', (string) round( $amounts['recurring_cents'] / 100, wc_get_price_decimals() ) );
		$order->update_meta_data( '_handypay_subscription_trial_days', (string) $amounts['trial_days'] );
		$order->update_meta_data( '_handypay_subscription_ship_once', $config['ship_once'] ? 'yes' : 'no' );
		$order->save();
		return $this->send_to_checkout( $order, $checkout_url, __( 'Awaiting HandyPay subscription signup.', 'handypay-for-woocommerce' ) );
	}

	/** On the order-received page, verify the session and complete if paid. */
	public function maybe_confirm_on_return( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$session_id = $order->get_meta( '_handypay_session' );
		if ( ! $session_id ) {
			return;
		}
		// Only an order still waiting for its payment may be completed here. One
		// that was paid before and is now disputed, on hold or cancelled must
		// not go back to Processing because the customer reloads this page. An
		// order cancelled before it was paid (WooCommerce does so after an hour)
		// is still looked at: a late payment puts it on hold for the merchant.
		$late      = $order->has_status( 'cancelled' ) && ! $order->get_date_paid();
		$needs_sub = $order->is_paid() && 'yes' === $order->get_meta( '_handypay_subscription' ) && ! $order->get_meta( Handypay_WC_Subscription::META_ID );
		if ( ! Handypay_WC_Settlement::is_payable( $order ) && ! $needs_sub && ! $late ) {
			return;
		}
		// Reloading the page must not spend the store's API allowance.
		$checked = 'handypay_wc_chk_' . $order->get_id();
		if ( get_transient( $checked ) ) {
			return;
		}
		set_transient( $checked, 1, 15 );

		$client = new Handypay_Api_Client();
		$resp   = $client->get_payment_session( $session_id );
		if ( is_wp_error( $resp ) ) {
			return;
		}
		$status     = (string) ( $resp['status'] ?? $resp['payment_status'] ?? '' );
		$pay_status = (string) ( $resp['payment_status'] ?? '' );
		// Delayed-notification methods return with a complete-but-unpaid
		// session; only the async webhook may settle those.
		if ( 'unpaid' === $pay_status ) {
			return;
		}
		if ( ! in_array( $status, array( 'paid', 'complete', 'completed', 'succeeded' ), true ) ) {
			return;
		}

		$sub_id = (string) ( $resp['subscription'] ?? '' );
		if ( $sub_id ) {
			$trial = (int) $order->get_meta( '_handypay_subscription_trial_days' ) > 0;
			Handypay_WC_Subscription::attach(
				$order,
				array(
					'id'       => $sub_id,
					'status'   => $order->get_meta( Handypay_WC_Subscription::META_STATUS ) ?: ( $trial ? 'trialing' : 'active' ),
					'customer' => ! empty( $resp['customer'] ) ? (string) $resp['customer'] : null,
				)
			);
		}
		$live = '0' !== (string) $order->get_meta( '_handypay_livemode' );
		Handypay_WC_Settlement::settle(
			$order->get_id(),
			array(
				'session'  => (string) $session_id,
				'amount'   => isset( $resp['amount_total'] ) && is_numeric( $resp['amount_total'] ) ? (int) $resp['amount_total'] : null,
				'currency' => (string) ( $resp['currency'] ?? '' ),
				'live'     => $live ? 1 : 0,
				'note'     => $live
					? __( 'Payment confirmed by HandyPay on return.', 'handypay-for-woocommerce' )
					: __( 'TEST payment confirmed by HandyPay on return. No real money moved.', 'handypay-for-woocommerce' ),
			)
		);
	}

	/**
	 * Refund a HandyPay order from the WooCommerce dashboard (full or partial).
	 *
	 * @param int    $order_id Order ID.
	 * @param float  $amount   Amount to refund (null/empty = full refund).
	 * @param string $reason   Optional reason supplied by the admin.
	 * @return bool|WP_Error  true on success, WP_Error on failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			return new WP_Error( 'handypay_refund', __( 'HandyPay Payments plugin is required for refunds.', 'handypay-for-woocommerce' ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'handypay_refund', __( 'Order not found.', 'handypay-for-woocommerce' ) );
		}

		// Renewal orders have no checkout session; refund by PaymentIntent.
		$session_id     = (string) $order->get_meta( '_handypay_session' );
		$payment_intent = (string) $order->get_meta( Handypay_WC_Subscription::META_PI );
		if ( ! $session_id && ! $payment_intent ) {
			return new WP_Error( 'handypay_refund', __( 'No HandyPay payment is stored for this order.', 'handypay-for-woocommerce' ) );
		}

		// WooCommerce lets a merchant refund 0.00 to put stock back. Without
		// an amount HandyPay refunds everything, so nothing may be sent.
		$amount_cents = is_numeric( $amount ) ? self::cents( $amount ) : null;
		if ( 0 === $amount_cents ) {
			return true;
		}
		if ( null !== $amount_cents && $amount_cents < 0 ) {
			return new WP_Error( 'handypay_refund', __( 'Enter a refund amount above zero.', 'handypay-for-woocommerce' ) );
		}

		$client = new Handypay_Api_Client();
		$args   = array(
			'amount_cents'    => (int) $amount_cents,
			'reason'          => $reason,
			// The same for a second click on the same refund, so that HandyPay can
			// tell it from a new one. Its API does not look at this yet.
			'idempotency_key' => 'wc-refund-' . md5( implode( '|', array( Handypay_WC_Settlement::site_address(), $order->get_id(), $session_id, $payment_intent, (int) $amount_cents, count( $order->get_refunds() ) ) ) ),
		);
		if ( $session_id ) {
			$args['session_id'] = $session_id;
		} else {
			$args['payment_intent_id'] = $payment_intent;
		}
		$resp = $client->create_refund( $args );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		// The API's status is the truth: a failed refund must not mark the
		// order refunded (WooCommerce would restock and adjust reports).
		$api_status = isset( $resp['status'] ) ? (string) $resp['status'] : '';
		if ( in_array( $api_status, array( 'failed', 'canceled' ), true ) ) {
			return new WP_Error( 'handypay_refund', __( 'HandyPay could not process this refund. Nothing was recorded; try again or refund from the HandyPay portal.', 'handypay-for-woocommerce' ) );
		}

		// Remember the refund id so the charge.refunded webhook dedupes
		// against this dashboard-initiated refund instead of doubling it.
		$refund_id = isset( $resp['id'] ) ? (string) $resp['id'] : ( isset( $resp['refund_id'] ) ? (string) $resp['refund_id'] : '' );
		if ( '' !== $refund_id ) {
			$order->update_meta_data( '_handypay_refund_id', $refund_id );
			$order->save();
		}

		$pending_note = 'pending' === $api_status
			? ' ' . __( 'The refund is processing and completes shortly.', 'handypay-for-woocommerce' )
			: '';
		$order->add_order_note(
			sprintf(
				/* translators: 1: refund amount, 2: reason */
				__( 'Refunded %1$s via HandyPay.%2$s', 'handypay-for-woocommerce' ),
				$amount ? wc_price( $amount, array( 'currency' => $order->get_currency() ) ) : __( 'full amount', 'handypay-for-woocommerce' ),
				( $reason ? ' ' . sprintf( /* translators: %s: reason */ __( 'Reason: %s', 'handypay-for-woocommerce' ), $reason ) : '' ) . $pending_note
			)
		);
		return true;
	}
}
