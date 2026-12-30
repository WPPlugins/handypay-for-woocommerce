<?php
/**
 * The one place an order is marked as paid by HandyPay.
 *
 * The webhook, the first subscription invoice and the thank-you page can all
 * report the same payment, sometimes at the same moment. Each hands what it
 * knows to settle(), which works on a fresh copy of the order under a short
 * lock and only completes it when the payment really belongs to the order:
 * right site, right amount, right currency. Anything else is recorded and put
 * on hold for a person to look at, never shipped automatically.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Settlement {

	/** Every checkout page opened for the order, keyed by session id. */
	const META_SESSIONS = '_handypay_sessions';
	/** Address of the site that opened the checkout. */
	const META_SITE = '_handypay_site';
	/** The payment that settled the order. */
	const META_SETTLED = '_handypay_settled';
	/** Orders the merchant should look at: order id => reason. */
	const REVIEW_OPTION = 'handypay_wc_orders_to_check';

	/** HandyPay checkout pages stay open for 24 hours; stop reusing one before that. */
	const REUSE_SECONDS = 79200;
	const LOCK_SECONDS  = 60;

	// ── Which site ──────────────────────────────────────────────────────────

	/** This site's own address, before translation plugins change it per language. */
	public static function site_address() {
		return trailingslashit( (string) get_option( 'home' ) );
	}

	/** Address reduced to what identifies a store: no scheme, no www, no trailing slash. */
	private static function site_key( $url ) {
		$parts = wp_parse_url( strtolower( trim( (string) $url ) ) );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		$host = preg_replace( '/^www\./', '', $parts['host'] );
		return $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . rtrim( $parts['path'] ?? '', '/' );
	}

	/**
	 * One HandyPay account can serve several sites, and every site receives
	 * every event. Two stores (or a store and its staging copy) can both have
	 * an order 1207, so the order number alone proves nothing.
	 *
	 * @param bool $exact Do not accept an address in a folder below this one.
	 */
	public static function is_from_this_store( WC_Order $order, array $meta, $exact = false ) {
		$from = self::site_key( $meta['site_url'] ?? '' );
		if ( '' === $from ) {
			return true; // sent by an old version that did not name the site
		}
		$own = self::site_key( $order->get_meta( self::META_SITE ) );
		if ( '' !== $own ) {
			return $from === $own;
		}
		// Orders from before 1.2.1 did not save the address. It may have been
		// sent with a language folder added by a translation plugin.
		$here = self::site_key( self::site_address() );
		return $from === $here || ( ! $exact && 0 === strpos( $from, $here . '/' ) ) || self::site_key( home_url( '/' ) ) === $from;
	}

	// ── Checkout sessions ───────────────────────────────────────────────────

	/** @return array<string,array> Session id => what was asked for. */
	public static function sessions( WC_Order $order ) {
		$sessions = $order->get_meta( self::META_SESSIONS );
		return is_array( $sessions ) ? $sessions : array();
	}

	public static function knows_session( WC_Order $order, $session_id ) {
		$session_id = (string) $session_id;
		if ( '' === $session_id ) {
			return false;
		}
		return isset( self::sessions( $order )[ $session_id ] ) || $session_id === (string) $order->get_meta( '_handypay_session' );
	}

	/** Remember a checkout page that was just opened. The caller saves the order. */
	public static function remember_session( WC_Order $order, $session_id, array $details ) {
		$sessions = self::sessions( $order );
		$sessions[ (string) $session_id ] = array(
			'amount'   => (int) $details['amount'],
			'currency' => strtoupper( (string) $order->get_currency() ),
			'live'     => empty( $details['live'] ) ? 0 : 1,
			'url'      => (string) $details['url'],
			'print'    => (string) $details['print'],
			'created'  => time(),
		);
		$order->update_meta_data( self::META_SESSIONS, array_slice( $sessions, -20, null, true ) );
		$order->update_meta_data( self::META_SITE, self::site_address() );
		$order->update_meta_data( '_handypay_session', (string) $session_id );
		$order->update_meta_data( '_handypay_livemode', empty( $details['live'] ) ? '0' : '1' );
	}

	/**
	 * The checkout page already open for exactly this payment, or ''. Pressing
	 * "Place order" twice must not open two pages that can both be paid, and
	 * must not spend the store's API allowance.
	 */
	public static function open_session_url( WC_Order $order, $print ) {
		$current = (string) $order->get_meta( '_handypay_session' );
		$session = self::sessions( $order )[ $current ] ?? null;
		if ( ! $session || $print !== $session['print'] || '' === $session['url'] || time() - $session['created'] > self::REUSE_SECONDS ) {
			return '';
		}
		return $session['url'];
	}

	/** Forget the page address of a session that expired, so it is not reused. */
	public static function close_session( WC_Order $order, $session_id ) {
		$sessions = self::sessions( $order );
		if ( isset( $sessions[ $session_id ] ) ) {
			$sessions[ $session_id ]['url'] = '';
			$order->update_meta_data( self::META_SESSIONS, $sessions );
			$order->save();
		}
	}

	// ── Settling ────────────────────────────────────────────────────────────

	/** Statuses in which an order is waiting to be paid. */
	public static function is_payable( WC_Order $order ) {
		$statuses = (array) apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		return $order->has_status( array_merge( $statuses, array( 'checkout-draft' ) ) );
	}

	/**
	 * Record a payment HandyPay reports for an order.
	 *
	 * @param int   $order_id Order id.
	 * @param array $payment  session, payment_intent, reference (used when there
	 *                        is neither), amount (minor units, null when the
	 *                        report does not say), currency, live (1 or 0), note.
	 * @return string settled | already | review | missing
	 */
	public static function settle( $order_id, array $payment ) {
		$payment = array_merge(
			array( 'session' => '', 'payment_intent' => '', 'reference' => '', 'amount' => null, 'currency' => '', 'live' => 1, 'note' => '' ),
			$payment
		);
		$lock = self::lock( $order_id );
		try {
			$order = self::fresh_order( $order_id );
			return $order ? self::settle_locked( $order, $payment ) : 'missing';
		} finally {
			self::unlock( $order_id, $lock );
		}
	}

	private static function settle_locked( WC_Order $order, array $payment ) {
		$settled = $order->get_meta( self::META_SETTLED );
		$settled = is_array( $settled ) ? $settled : array();

		// Written down before but still waiting to be paid: an earlier request
		// died in between, so finish its work.
		$interrupted = self::is_payable( $order ) && ! $order->get_date_paid();
		if ( ! $interrupted && self::is_same_payment( $order, $settled, $payment ) ) {
			self::complete_record( $order, $settled, $payment );
			return 'already';
		}

		if ( ! self::is_payable( $order ) ) {
			if ( $order->is_paid() || $order->get_date_paid() ) {
				self::note_second_payment( $order, $settled, $payment );
				return 'already';
			}
			return self::hold(
				$order,
				$payment,
				sprintf(
					/* translators: %s: order status, for example "Cancelled" */
					__( 'HandyPay took a payment for this order, but the order was already "%s". Check it, then send the goods or refund the customer.', 'handypay-for-woocommerce' ),
					wc_get_order_status_name( $order->get_status() )
				)
			);
		}

		$problem = self::amount_problem( $order, $payment );
		if ( $problem ) {
			return self::hold( $order, $payment, $problem );
		}

		self::record( $order, $payment );
		$order->save();
		$order->payment_complete( self::reference( $payment ) );
		if ( $payment['note'] ) {
			$order->add_order_note( $payment['note'] );
		}
		self::clear_review( $order->get_id() );
		return 'settled';
	}

	/** Has this very payment already been recorded on the order? */
	private static function is_same_payment( WC_Order $order, array $settled, array $payment ) {
		// Each checkout page is one payment, so two known pages settle the question.
		if ( '' !== $payment['session'] && '' !== ( $settled['session'] ?? '' ) ) {
			return $payment['session'] === $settled['session'];
		}
		foreach ( array( 'session', 'payment_intent' ) as $key ) {
			if ( '' !== $payment[ $key ] && ( $settled[ $key ] ?? '' ) === $payment[ $key ] ) {
				return true;
			}
		}
		if ( $settled ) {
			// A report that names only the payment, after one that named only the
			// checkout page. They belong together: a real second payment also
			// comes with a page of its own.
			return '' === $payment['session'] && '' === $settled['payment_intent'];
		}
		if ( ! $order->get_date_paid() ) {
			return false;
		}
		// Paid before 1.2.1: all we have is the transaction id.
		return in_array( (string) $order->get_transaction_id(), array_filter( array( $payment['session'], $payment['payment_intent'] ) ), true );
	}

	/** Fill in an id that a second report of the same payment brought along. */
	private static function complete_record( WC_Order $order, array $settled, array $payment ) {
		$changed = false;
		foreach ( array( 'session', 'payment_intent' ) as $key ) {
			if ( $settled && '' === ( $settled[ $key ] ?? '' ) && '' !== $payment[ $key ] ) {
				$settled[ $key ] = $payment[ $key ];
				$changed         = true;
			}
		}
		if ( ! $changed ) {
			return;
		}
		$order->update_meta_data( self::META_SETTLED, $settled );
		if ( '' !== $settled['payment_intent'] ) {
			$order->update_meta_data( Handypay_WC_Subscription::META_PI, $settled['payment_intent'] );
		}
		if ( '' !== $settled['session'] ) {
			$order->update_meta_data( '_handypay_session', $settled['session'] ); // where refunds go
		}
		$order->save();
	}

	/** Why the amount paid does not fit the order, or ''. */
	private static function amount_problem( WC_Order $order, array $payment ) {
		if ( null === $payment['amount'] ) {
			return '';
		}
		$session  = self::sessions( $order )[ $payment['session'] ] ?? null;
		$currency = strtoupper( (string) $order->get_currency() );
		if ( 'yes' === $order->get_meta( '_handypay_subscription' ) ) {
			// What a subscription costs today is worked out at checkout. Orders
			// opened before 1.2.1 did not save it, so there is nothing to compare.
			if ( ! $session ) {
				return '';
			}
			$due = (int) $session['amount'];
		} else {
			$due = (int) round( (float) $order->get_total() * 100 );
		}
		$paid_in = strtoupper( (string) $payment['currency'] );
		if ( (int) $payment['amount'] === $due && ( '' === $paid_in || $paid_in === $currency ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: amount paid with currency, 2: amount due with currency */
			__( 'HandyPay took %1$s, but this order comes to %2$s. The order was not released. Check it, then send the goods or refund the customer.', 'handypay-for-woocommerce' ),
			self::format_amount( (int) $payment['amount'], $paid_in ? $paid_in : $currency ),
			self::format_amount( $due, $currency )
		);
	}

	private static function format_amount( $cents, $currency ) {
		return number_format( $cents / 100, 2 ) . ' ' . $currency;
	}

	private static function reference( array $payment ) {
		return (string) ( $payment['session'] ?: ( $payment['payment_intent'] ?: $payment['reference'] ) );
	}

	/** Write down which payment belongs to the order. The caller saves. */
	private static function record( WC_Order $order, array $payment ) {
		$order->update_meta_data(
			self::META_SETTLED,
			array(
				'session'        => $payment['session'],
				'payment_intent' => $payment['payment_intent'],
				'time'           => time(),
			)
		);
		if ( '' !== $payment['payment_intent'] ) {
			$order->update_meta_data( Handypay_WC_Subscription::META_PI, $payment['payment_intent'] );
		}
		if ( '' !== $payment['session'] ) {
			// Refunds go to the session that was paid, not the last one opened.
			$order->update_meta_data( '_handypay_session', $payment['session'] );
		}
		$order->update_meta_data( '_handypay_livemode', empty( $payment['live'] ) ? '0' : '1' );
		if ( 'handypay' !== $order->get_payment_method() ) {
			$order->set_payment_method( 'handypay' );
			$order->set_payment_method_title( 'HandyPay' );
		}
	}

	/** Money arrived but the order must not go out by itself. */
	private static function hold( WC_Order $order, array $payment, $reason ) {
		// The notice first: if this request dies, someone still gets to know.
		self::flag_for_review( $order->get_id(), $reason );
		self::record( $order, $payment );
		if ( ! $order->get_transaction_id() ) {
			$order->set_transaction_id( self::reference( $payment ) );
		}
		$order->save();
		if ( $order->has_status( array( 'on-hold', 'refunded', 'trash' ) ) ) {
			$order->add_order_note( $reason );
		} else {
			$order->update_status( 'on-hold', $reason );
		}
		return 'review';
	}

	/**
	 * Is this payment another one than the payment that settled the order? False
	 * when we cannot tell. Refunding an accidental second payment must not mark
	 * the paid order as refunded.
	 */
	public static function is_other_payment( WC_Order $order, $payment_intent ) {
		$settled = $order->get_meta( self::META_SETTLED );
		$own     = is_array( $settled ) ? (string) ( $settled['payment_intent'] ?? '' ) : '';
		return '' !== $own && '' !== (string) $payment_intent && $own !== (string) $payment_intent;
	}

	/** The customer paid twice, for example from two open checkout pages. */
	private static function note_second_payment( WC_Order $order, array $settled, array $payment ) {
		if ( '' === $payment['session'] ) {
			return; // only a checkout session names a payment well enough to be sure
		}
		if ( $settled && '' === $settled['session'] && ( '' === $settled['payment_intent'] || '' === $payment['payment_intent'] ) ) {
			self::complete_record( $order, $settled, $payment );
			return; // settled by its first invoice; this is the session it came from
		}
		if ( ! $settled && ! self::sessions( $order ) ) {
			return; // paid before 1.2.1, which did not record what settled the order
		}
		if ( ! $settled && 'handypay' === $order->get_payment_method() ) {
			// Most likely someone saw the payment at HandyPay and set the order to
			// paid by hand before this report arrived. No alarm, but a note, in
			// case the customer had really paid in another way.
			$problem = self::amount_problem( $order, $payment );
			self::record( $order, $payment );
			$order->save();
			$order->add_order_note( __( 'HandyPay payment received. This order had already been marked as paid. If the customer also paid you another way, refund one of the two.', 'handypay-for-woocommerce' ) );
			if ( $problem ) {
				$order->add_order_note( $problem );
				self::flag_for_review( $order->get_id(), $problem );
			}
			return;
		}
		$extra = $order->get_meta( '_handypay_extra_payments' );
		$extra = is_array( $extra ) ? $extra : array();
		if ( in_array( $payment['session'], $extra, true ) ) {
			return;
		}
		$extra[] = $payment['session'];
		$order->update_meta_data( '_handypay_extra_payments', $extra );
		$order->save();
		$reason = sprintf(
			/* translators: %s: HandyPay session id */
			__( 'This order was already paid, and HandyPay has now taken a second payment for it (%s). Refund the extra payment from your HandyPay dashboard.', 'handypay-for-woocommerce' ),
			$payment['session']
		);
		$order->add_order_note( $reason );
		self::flag_for_review( $order->get_id(), $reason );
	}

	// ── Orders a person should look at ──────────────────────────────────────

	/** @return array<int,string> */
	public static function orders_to_review() {
		$orders = get_option( self::REVIEW_OPTION, array() );
		return is_array( $orders ) ? $orders : array();
	}

	public static function flag_for_review( $order_id, $reason ) {
		$orders = self::orders_to_review();
		$orders[ (int) $order_id ] = (string) $reason;
		update_option( self::REVIEW_OPTION, array_slice( $orders, -100, null, true ), false );
	}

	public static function clear_review( $order_id ) {
		$orders = self::orders_to_review();
		if ( isset( $orders[ (int) $order_id ] ) ) {
			unset( $orders[ (int) $order_id ] );
			update_option( self::REVIEW_OPTION, $orders, false );
		}
	}

	// ── Fresh copy and lock ─────────────────────────────────────────────────

	/** The order as it is in the database now, not as this request first saw it. */
	private static function fresh_order( $order_id ) {
		$order_id = (int) $order_id;
		clean_post_cache( $order_id );
		if ( method_exists( 'WC_Order', 'generate_meta_cache_key' ) ) {
			wp_cache_delete( WC_Order::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
		}
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
		WC_Data_Store::load( 'order' )->clear_cached_data( array( $order_id ) ); // only the newer order storage has this; ignored by the older one
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * One row in the options table per order being settled. INSERT IGNORE is a
	 * single atomic step, so two requests can never both get it.
	 *
	 * @return string Lock value, or '' when it could not be had in time.
	 */
	private static function lock( $order_id ) {
		global $wpdb;
		$name = 'handypay_wc_lock_' . (int) $order_id;
		for ( $try = 0; $try < 40; $try++ ) {
			$value = time() . '.' . wp_rand( 1000, 9999 );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must bypass the cache.
			$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( $got ) {
				return $value;
			}
			if ( false === $got ) {
				return ''; // the database refused; carry on without the lock
			}
			// A request that died while holding the lock must not block the order.
			$freed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", $name, time() - self::LOCK_SECONDS ) );
			// phpcs:enable
			if ( ! $freed ) {
				usleep( 200000 );
			}
		}
		return '';
	}

	private static function unlock( $order_id, $value ) {
		global $wpdb;
		if ( '' !== $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see lock().
			$wpdb->delete( $wpdb->options, array( 'option_name' => 'handypay_wc_lock_' . (int) $order_id, 'option_value' => $value ) );
		}
	}
}
