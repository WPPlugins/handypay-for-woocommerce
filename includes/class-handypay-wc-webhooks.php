<?php
/**
 * Signed HandyPay webhooks -> WooCommerce order and subscription state.
 *
 * The HandyPay Payments plugin verifies the signature, dedupes by event id and
 * tells us which world (live or test) sent the event. Everything here is
 * idempotent: redeliveries never double-record a payment, refund or renewal.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Webhooks {

	public static function init() {
		add_action( 'handypay_webhook_event', array( __CLASS__, 'on_event' ), 10, 4 );
	}

	/**
	 * @param string $type     Event type.
	 * @param array  $data     Event payload (the Stripe object).
	 * @param array  $event    Full envelope.
	 * @param int    $livemode 1 = live, 0 = test (derived from the verifying secret).
	 */
	public static function on_event( $type, $data, $event = array(), $livemode = 1 ) {
		$type = (string) $type;
		$data = is_array( $data ) ? $data : array();

		switch ( $type ) {
			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
			case 'payment_intent.succeeded':
				self::on_paid( $type, $data, (int) $livemode );
				break;
			case 'checkout.session.expired':
				self::on_expired( $data, (int) $livemode );
				break;
			case 'checkout.session.async_payment_failed':
			case 'payment_intent.payment_failed':
				self::on_failed( $type, $data, (int) $livemode );
				break;
			case 'charge.refunded':
				$order = self::resolve_order( $data, (int) $livemode );
				if ( $order && Handypay_WC_Settlement::is_other_payment( $order, self::id_of( $data['payment_intent'] ?? null ) ) ) {
					$order->add_order_note( __( 'HandyPay refunded an extra payment made for this order. The order itself is still paid.', 'handypay-for-woocommerce' ) );
				} elseif ( $order ) {
					self::sync_refund( $order, $data );
				}
				break;
			case 'charge.dispute.created':
			case 'charge.dispute.closed':
				self::on_dispute( $type, $data, (int) $livemode );
				break;
			case 'customer.subscription.created':
			case 'customer.subscription.updated':
			case 'customer.subscription.deleted':
				self::on_subscription( $type, $data, (int) $livemode );
				break;
			case 'invoice.paid':
				self::on_invoice_paid( $data, (int) $livemode );
				break;
			case 'invoice.payment_failed':
				self::on_invoice_failed( $data, (int) $livemode );
				break;
		}
	}

	// ── Resolution ──────────────────────────────────────────────────────────

	/** Metadata carried by the payload, wherever the backend put it. */
	public static function payload_metadata( array $data ) {
		foreach ( array( $data, $data['session'] ?? array(), $data['object'] ?? array() ) as $node ) {
			if ( is_array( $node ) && ! empty( $node['metadata'] ) && is_array( $node['metadata'] ) ) {
				return $node['metadata'];
			}
		}
		return array();
	}

	/** Order id named by metadata, or 0. */
	public static function order_id_from_metadata( array $meta ) {
		if ( isset( $meta['wc_order_id'] ) ) {
			return (int) $meta['wc_order_id'];
		}
		$wc_types = array( 'woocommerce', 'wc_order', 'wc_subscription' );
		if ( isset( $meta['order_ref'] ) && ( ! isset( $meta['order_type'] ) || in_array( (string) $meta['order_type'], $wc_types, true ) ) ) {
			return (int) $meta['order_ref'];
		}
		return 0;
	}

	/** A string id or an expanded object's id. */
	public static function id_of( $value ) {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) && ! empty( $value['id'] ) ) {
			return (string) $value['id'];
		}
		return '';
	}

	/**
	 * Does the event's world match the order's? Orders minted before test
	 * mode existed carry no flag and are live. A checkout page we opened for
	 * the order keeps the mode it was opened in, even if the store has been
	 * switched since.
	 */
	public static function livemode_matches( WC_Order $order, $livemode, $session_id = '' ) {
		$session    = Handypay_WC_Settlement::sessions( $order )[ $session_id ] ?? null;
		$order_live = $session ? (int) $session['live'] : ( '0' === (string) $order->get_meta( '_handypay_livemode' ) ? 0 : 1 );
		return $order_live === (int) $livemode;
	}

	/**
	 * The WooCommerce order an event is about: by metadata first, then by the
	 * PaymentIntent we stored (renewal orders, refunds of renewals). Returns
	 * null for events that are not ours, belong to another site on the same
	 * HandyPay account, or belong to the other mode.
	 *
	 * @param array  $data       Event payload.
	 * @param int    $livemode   1 = live, 0 = test.
	 * @param string $session_id Checkout session the event names, if any.
	 */
	public static function resolve_order( array $data, $livemode, $session_id = '' ) {
		$meta     = self::payload_metadata( $data );
		$order_id = self::order_id_from_metadata( $meta );
		$pi       = self::id_of( $data['payment_intent'] ?? ( $data['object']['payment_intent'] ?? null ) );
		if ( $order_id ) {
			$order  = wc_get_order( $order_id );
			$own_pi = $order instanceof WC_Order ? (string) $order->get_meta( Handypay_WC_Subscription::META_PI ) : '';
			$ours   = $order instanceof WC_Order && (
				Handypay_WC_Settlement::knows_session( $order, $session_id )
				|| ( '' !== $pi && $pi === $own_pi )
				// An order paid by another payment needs a site that matches exactly.
				|| Handypay_WC_Settlement::is_from_this_store( $order, $meta, '' !== $pi && '' !== $own_pi )
			);
			if ( ! $ours ) {
				return null;
			}
		} else {
			$order = Handypay_WC_Subscription::find_order_by_payment_intent( $pi );
		}
		if ( ! $order || ! self::livemode_matches( $order, $livemode, $session_id ) ) {
			return null;
		}
		return $order;
	}

	// ── Payments ────────────────────────────────────────────────────────────

	private static function on_paid( $type, array $data, $livemode ) {
		$is_session = 0 === strpos( $type, 'checkout.session.' );
		$session_id = $is_session ? (string) ( $data['id'] ?? '' ) : '';
		$order      = self::resolve_order( $data, $livemode, $session_id );
		if ( ! $order ) {
			return;
		}

		// Subscription signup: remember the subscription as soon as we see it.
		$sub_id = $is_session ? self::id_of( $data['subscription'] ?? null ) : '';
		if ( $sub_id && 'yes' === $order->get_meta( '_handypay_subscription' ) ) {
			$trial = (int) $order->get_meta( '_handypay_subscription_trial_days' ) > 0;
			Handypay_WC_Subscription::attach(
				$order,
				array(
					'id'       => $sub_id,
					'status'   => $order->get_meta( Handypay_WC_Subscription::META_STATUS ) ?: ( $trial ? 'trialing' : 'active' ),
					'customer' => self::id_of( $data['customer'] ?? null ) ?: null,
				)
			);
		}

		// Delayed-notification methods complete the session before money
		// moves; only async_payment_succeeded may settle those.
		if ( 'checkout.session.completed' === $type && 'unpaid' === (string) ( $data['payment_status'] ?? '' ) ) {
			return;
		}

		$amount = $is_session ? ( $data['amount_total'] ?? null ) : ( $data['amount_received'] ?? ( $data['amount'] ?? null ) );
		Handypay_WC_Settlement::settle(
			$order->get_id(),
			array(
				'session'        => $session_id,
				'payment_intent' => $is_session ? self::id_of( $data['payment_intent'] ?? null ) : (string) ( $data['id'] ?? '' ),
				'amount'         => is_numeric( $amount ) ? (int) $amount : null,
				'currency'       => (string) ( $data['currency'] ?? '' ),
				'live'           => $livemode,
				'note'           => 0 === $livemode
					? __( 'TEST payment confirmed by HandyPay webhook. No real money moved.', 'handypay-for-woocommerce' )
					: __( 'Payment confirmed by HandyPay webhook.', 'handypay-for-woocommerce' ),
			)
		);
	}

	/** Is the order still waiting for HandyPay, rather than for another payment method? */
	private static function awaits_handypay( WC_Order $order ) {
		return in_array( $order->get_payment_method(), array( 'handypay', '' ), true )
			&& ! $order->get_date_paid()
			&& $order->has_status( array( 'pending', 'failed' ) );
	}

	private static function on_expired( array $data, $livemode ) {
		$session_id = (string) ( $data['id'] ?? '' );
		$order      = self::resolve_order( $data, $livemode, $session_id );
		if ( ! $order ) {
			return;
		}
		Handypay_WC_Settlement::close_session( $order, $session_id );
		// Only the page the customer was last sent to decides; an older one
		// running out says nothing about the order.
		if ( ! self::awaits_handypay( $order ) || ! $order->has_status( 'pending' ) || $session_id !== (string) $order->get_meta( '_handypay_session' ) ) {
			return;
		}
		$order->update_status( 'cancelled', __( 'HandyPay checkout expired before payment.', 'handypay-for-woocommerce' ) );
	}

	private static function on_failed( $type, array $data, $livemode ) {
		$session_id = 0 === strpos( $type, 'checkout.session.' ) ? (string) ( $data['id'] ?? '' ) : '';
		$order      = self::resolve_order( $data, $livemode, $session_id );
		if ( ! $order ) {
			return;
		}
		if ( '' !== $session_id ) {
			Handypay_WC_Settlement::close_session( $order, $session_id ); // that page is finished; a retry needs a new one
		}
		if ( ! self::awaits_handypay( $order ) ) {
			return;
		}
		if ( '' !== $session_id && $session_id !== (string) $order->get_meta( '_handypay_session' ) ) {
			return; // an earlier checkout page of the same order
		}
		$reason = '';
		if ( 'payment_intent.payment_failed' === $type ) {
			$reason = (string) ( $data['last_payment_error']['message'] ?? '' );
		}
		$note = $reason
			/* translators: %s: reason from the payment processor */
			? sprintf( __( 'HandyPay payment failed: %s', 'handypay-for-woocommerce' ), $reason )
			: __( 'HandyPay payment failed.', 'handypay-for-woocommerce' );
		if ( $order->has_status( 'failed' ) ) {
			$order->add_order_note( $note );
			return;
		}
		$order->update_status( 'failed', $note );
	}

	private static function on_dispute( $type, array $data, $livemode ) {
		$order = self::resolve_order( $data, $livemode );
		if ( ! $order ) {
			return;
		}
		if ( 'charge.dispute.created' === $type ) {
			$note = __( 'Payment disputed (chargeback opened) at HandyPay. Review in your HandyPay dashboard.', 'handypay-for-woocommerce' );
			if ( $order->has_status( 'on-hold' ) ) {
				$order->add_order_note( $note );
			} else {
				$order->update_status( 'on-hold', $note );
			}
			return;
		}
		$outcome = (string) ( $data['status'] ?? $data['object']['status'] ?? '' );
		$order->add_order_note(
			$outcome
				/* translators: %s: dispute outcome, e.g. "won" or "lost". */
				? sprintf( __( 'HandyPay dispute closed: %s.', 'handypay-for-woocommerce' ), $outcome )
				: __( 'HandyPay dispute closed.', 'handypay-for-woocommerce' )
		);
	}

	// ── Subscriptions ───────────────────────────────────────────────────────

	/**
	 * Signup order for a subscription payload. The metadata names the order
	 * the subscription was bought with, so it goes first; the stored id is the
	 * fallback. Either way it must be a subscription order of this store:
	 * another store on the same account has the same order numbers.
	 */
	private static function subscription_order( $subscription_id, array $meta, $livemode ) {
		$order_id = self::order_id_from_metadata( $meta );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || ! self::is_signup_order( $order )
			|| ( $subscription_id !== (string) $order->get_meta( Handypay_WC_Subscription::META_ID ) && ! Handypay_WC_Settlement::is_from_this_store( $order, $meta ) ) ) {
			$order = Handypay_WC_Subscription::find_order_by_subscription( $subscription_id );
		}
		if ( ! $order || ! self::is_signup_order( $order ) || ! self::livemode_matches( $order, $livemode ) ) {
			return null;
		}
		return $order;
	}

	private static function is_signup_order( WC_Order $order ) {
		return 'yes' === $order->get_meta( '_handypay_subscription' ) && ! $order->get_meta( Handypay_WC_Subscription::META_RENEWAL_OF );
	}

	private static function on_subscription( $type, array $data, $livemode ) {
		$sub_id = (string) ( $data['id'] ?? '' );
		$meta   = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : array();
		$order  = self::subscription_order( $sub_id, $meta, $livemode );
		if ( ! $order || ! $sub_id ) {
			return;
		}

		$before = Handypay_WC_Subscription::record( $order );
		$status = (string) ( $data['status'] ?? '' );
		if ( 'customer.subscription.deleted' === $type ) {
			$status = 'canceled';
		}
		Handypay_WC_Subscription::attach(
			$order,
			array(
				'id'                   => $sub_id,
				'status'               => $status ?: null,
				'period_end'           => Handypay_WC_Subscription::subscription_period_end( $data ) ?: null,
				'cancel_at_period_end' => isset( $data['cancel_at_period_end'] ) ? (bool) $data['cancel_at_period_end'] : null,
				'customer'             => self::id_of( $data['customer'] ?? null ) ?: null,
			)
		);
		$after = Handypay_WC_Subscription::record( $order );

		if ( 'customer.subscription.created' === $type ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: subscription id, 2: status label */
					__( 'HandyPay subscription %1$s started (%2$s).', 'handypay-for-woocommerce' ),
					$sub_id,
					Handypay_WC_Subscription::status_label( $after['status'] )
				)
			);
			return;
		}
		if ( 'customer.subscription.deleted' === $type ) {
			$reason = (string) ( $data['cancellation_details']['reason'] ?? '' );
			$order->add_order_note(
				$reason
					/* translators: %s: cancellation reason from HandyPay */
					? sprintf( __( 'Subscription cancelled at HandyPay (%s). Access ends now.', 'handypay-for-woocommerce' ), $reason )
					: __( 'Subscription cancelled at HandyPay. Access ends now.', 'handypay-for-woocommerce' )
			);
			return;
		}
		// customer.subscription.updated: only note what actually changed.
		if ( $after['cancel_at_period_end'] && ! $before['cancel_at_period_end'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: date the subscription ends */
					__( 'Cancellation scheduled. The subscription ends on %s.', 'handypay-for-woocommerce' ),
					$after['period_end'] ? wp_date( get_option( 'date_format' ), $after['period_end'] ) : __( 'the end of the current period', 'handypay-for-woocommerce' )
				)
			);
		} elseif ( ! $after['cancel_at_period_end'] && $before['cancel_at_period_end'] ) {
			$order->add_order_note( __( 'Scheduled cancellation reversed. The subscription continues.', 'handypay-for-woocommerce' ) );
		}
		if ( $after['status'] !== $before['status'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: status label */
					__( 'Subscription status is now %s.', 'handypay-for-woocommerce' ),
					Handypay_WC_Subscription::status_label( $after['status'] )
				)
			);
		}
	}

	private static function on_invoice_paid( array $data, $livemode ) {
		$sub_id = Handypay_WC_Subscription::invoice_subscription_id( $data );
		if ( '' === $sub_id ) {
			return; // one-off invoice, not a subscription of ours
		}
		$order = self::subscription_order( $sub_id, Handypay_WC_Subscription::invoice_metadata( $data ), $livemode );
		if ( ! $order ) {
			return;
		}
		$period_end = Handypay_WC_Subscription::invoice_period_end( $data );
		$pi         = Handypay_WC_Subscription::invoice_payment_intent( $data );
		$reason     = (string) ( $data['billing_reason'] ?? '' );

		if ( 'subscription_create' === $reason ) {
			// The first invoice belongs to the signup order itself.
			$current = (string) $order->get_meta( Handypay_WC_Subscription::META_STATUS );
			Handypay_WC_Subscription::attach(
				$order,
				array(
					'id'             => $sub_id,
					'status'         => 'trialing' === $current ? null : 'active',
					'period_end'     => $period_end ?: null,
					'payment_intent' => $pi ?: null,
				)
			);
			Handypay_WC_Settlement::settle(
				$order->get_id(),
				array(
					'payment_intent' => $pi,
					'reference'      => (string) ( $data['id'] ?? '' ),
					'live'           => $livemode,
					'note'           => __( 'First subscription payment confirmed by HandyPay.', 'handypay-for-woocommerce' ),
				)
			);
			return;
		}

		$renewal = Handypay_WC_Subscription::record_renewal( $order, $data );
		if ( is_wp_error( $renewal ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'Renewal was paid at HandyPay but the renewal order could not be created: %s', 'handypay-for-woocommerce' ),
					$renewal->get_error_message()
				)
			);
		}
		Handypay_WC_Subscription::attach(
			$order,
			array(
				'id'         => $sub_id,
				'status'     => 'active',
				'period_end' => $period_end ?: null,
			)
		);
	}

	private static function on_invoice_failed( array $data, $livemode ) {
		$sub_id = Handypay_WC_Subscription::invoice_subscription_id( $data );
		if ( '' === $sub_id ) {
			return;
		}
		$order = self::subscription_order( $sub_id, Handypay_WC_Subscription::invoice_metadata( $data ), $livemode );
		if ( ! $order ) {
			return;
		}
		$attempt = (int) ( $data['attempt_count'] ?? 0 );
		$next    = isset( $data['next_payment_attempt'] ) && is_numeric( $data['next_payment_attempt'] ) ? (int) $data['next_payment_attempt'] : 0;

		Handypay_WC_Subscription::attach( $order, array( 'id' => $sub_id, 'status' => 'past_due' ) );
		$order->add_order_note(
			$next
				? sprintf(
					/* translators: 1: attempt number, 2: date of next retry */
					__( 'Renewal payment failed (attempt %1$d). HandyPay retries on %2$s.', 'handypay-for-woocommerce' ),
					max( 1, $attempt ),
					wp_date( get_option( 'date_format' ), $next )
				)
				: sprintf(
					/* translators: %d: attempt number */
					__( 'Renewal payment failed (attempt %d). No further retries are scheduled; HandyPay will cancel the subscription unless the customer updates their card.', 'handypay-for-woocommerce' ),
					max( 1, $attempt )
				)
		);

		/**
		 * Fires when a renewal payment fails. Hook customer or admin alerts here.
		 *
		 * @param WC_Order $order   Signup order.
		 * @param array    $invoice Invoice payload.
		 */
		do_action( 'handypay_wc_subscription_payment_failed', $order, $data );
	}

	// ── Refunds ─────────────────────────────────────────────────────────────

	/**
	 * Sync a refund issued from the HandyPay dashboard into WooCommerce as a
	 * native refund. Idempotent on the HandyPay refund id; amounts arrive in
	 * the smallest currency unit.
	 */
	public static function sync_refund( WC_Order $order, array $data ) {
		if ( ! function_exists( 'wc_create_refund' ) ) {
			return;
		}
		// A charge.refunded event names the CHARGE; the newest refund on it is
		// what we must not record twice. Fall back to charge + cumulative amount
		// so a second partial refund of the same charge is still recorded.
		$refund_id = (string) ( $data['refund_id'] ?? ( $data['refunds']['data'][0]['id'] ?? '' ) );
		if ( '' === $refund_id ) {
			$charge_id = (string) ( $data['id'] ?? $data['object']['id'] ?? '' );
			$refund_id = $charge_id ? $charge_id . ':' . (string) ( $data['amount_refunded'] ?? '' ) : '';
		}
		if ( $refund_id ) {
			if ( $refund_id === (string) $order->get_meta( '_handypay_refund_id' ) ) {
				return; // dashboard-initiated refund already recorded by process_refund()
			}
			foreach ( $order->get_refunds() as $existing ) {
				if ( $refund_id === $existing->get_meta( '_handypay_refund_id' ) ) {
					return;
				}
			}
		}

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
		$remaining        = $order_total - $already_refunded;
		// amount_refunded on a charge is cumulative: only the new part is owed.
		$amount = $amount_cents > 0 ? round( $amount_cents / 100, wc_get_price_decimals() ) - $already_refunded : $remaining;
		if ( $amount <= 0 || $remaining <= 0 ) {
			$order->add_order_note( __( 'HandyPay reported a refund that WooCommerce had already recorded.', 'handypay-for-woocommerce' ) );
			return;
		}
		if ( $amount > $remaining ) {
			$amount = $remaining;
		}

		$refund = wc_create_refund(
			array(
				'amount'         => $amount,
				'order_id'       => $order->get_id(),
				'reason'         => __( 'Refunded from HandyPay dashboard.', 'handypay-for-woocommerce' ),
				'refund_payment' => false,
			)
		);
		if ( is_wp_error( $refund ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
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
				/* translators: %s: formatted refund amount */
				__( 'Refund of %s synced from HandyPay.', 'handypay-for-woocommerce' ),
				wc_price( $amount, array( 'currency' => $order->get_currency() ) )
			)
		);
	}
}
