<?php
/**
 * The subscription record.
 *
 * WooCommerce has no subscription object, so the signup order carries it: the
 * HandyPay subscription id, its status, the current period end, and whether a
 * cancellation is scheduled. Renewals become their own orders linked back to
 * the signup order, so reports, stock and customer history stay truthful.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Subscription {

	const META_ID          = '_handypay_subscription_id';
	const META_STATUS      = '_handypay_subscription_status';
	const META_PERIOD_END  = '_handypay_subscription_period_end';
	const META_CANCEL_AT   = '_handypay_subscription_cancel_at_period_end';
	const META_CUSTOMER    = '_handypay_subscription_customer';
	const META_PRODUCT     = '_handypay_subscription_product_id';
	const META_RENEWAL_OF  = '_handypay_renewal_of';
	const META_INVOICE     = '_handypay_invoice_id';
	const META_PI          = '_handypay_payment_intent';

	/** Statuses under which the customer keeps access. */
	const ACTIVE_STATUSES = array( 'active', 'trialing' );

	/** Human labels for HandyPay (Stripe) subscription statuses. */
	public static function status_label( $status ) {
		$labels = array(
			'active'             => __( 'Active', 'handypay-for-woocommerce' ),
			'trialing'           => __( 'Trial', 'handypay-for-woocommerce' ),
			'past_due'           => __( 'Past due', 'handypay-for-woocommerce' ),
			'unpaid'             => __( 'Unpaid', 'handypay-for-woocommerce' ),
			'canceled'           => __( 'Cancelled', 'handypay-for-woocommerce' ),
			'incomplete'         => __( 'Incomplete', 'handypay-for-woocommerce' ),
			'incomplete_expired' => __( 'Expired', 'handypay-for-woocommerce' ),
			'paused'             => __( 'Paused', 'handypay-for-woocommerce' ),
			'pending'            => __( 'Awaiting signup', 'handypay-for-woocommerce' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( str_replace( '_', ' ', (string) $status ) );
	}

	/** Attach (or refresh) the subscription record on a signup order. */
	public static function attach( WC_Order $order, array $fields ) {
		$map = array(
			'id'                   => self::META_ID,
			'status'               => self::META_STATUS,
			'period_end'           => self::META_PERIOD_END,
			'cancel_at_period_end' => self::META_CANCEL_AT,
			'customer'             => self::META_CUSTOMER,
			'product_id'           => self::META_PRODUCT,
			'payment_intent'       => self::META_PI,
		);
		$old_status = (string) $order->get_meta( self::META_STATUS );
		foreach ( $map as $key => $meta ) {
			if ( ! array_key_exists( $key, $fields ) || null === $fields[ $key ] ) {
				continue;
			}
			$value = $fields[ $key ];
			if ( 'cancel_at_period_end' === $key ) {
				$value = $value ? 'yes' : 'no';
			}
			$order->update_meta_data( $meta, is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value );
		}
		$order->save();
		$new_status = (string) $order->get_meta( self::META_STATUS );
		if ( $new_status && $new_status !== $old_status ) {
			/**
			 * Fires when a HandyPay subscription changes status on this site.
			 *
			 * @param WC_Order $order      Signup order carrying the subscription.
			 * @param string   $old_status Previous status ('' when first attached).
			 * @param string   $new_status New status (active, trialing, past_due, canceled, ...).
			 */
			do_action( 'handypay_wc_subscription_status_changed', $order, $old_status, $new_status );
		}
	}

	/** Copy the fields the API returns for a subscription onto the order. */
	public static function attach_from_api( WC_Order $order, array $sub ) {
		self::attach(
			$order,
			array(
				'id'                   => isset( $sub['id'] ) ? (string) $sub['id'] : null,
				'status'               => isset( $sub['status'] ) ? (string) $sub['status'] : null,
				'period_end'           => isset( $sub['current_period_end'] ) ? (int) $sub['current_period_end'] : null,
				'cancel_at_period_end' => isset( $sub['cancel_at_period_end'] ) ? (bool) $sub['cancel_at_period_end'] : null,
				'customer'             => isset( $sub['customer'] ) ? (string) $sub['customer'] : null,
			)
		);
	}

	/** Record shape for templates and the admin list. */
	public static function record( WC_Order $order ) {
		$product_id = (int) $order->get_meta( self::META_PRODUCT );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$config     = $product ? Handypay_WC_Product::config( $product ) : null;
		return array(
			'order'                => $order,
			'id'                   => (string) $order->get_meta( self::META_ID ),
			'status'               => (string) $order->get_meta( self::META_STATUS ) ?: 'pending',
			'period_end'           => (int) $order->get_meta( self::META_PERIOD_END ),
			'cancel_at_period_end' => 'yes' === $order->get_meta( self::META_CANCEL_AT ),
			'customer'             => (string) $order->get_meta( self::META_CUSTOMER ),
			'product'              => $product,
			'product_name'         => $product ? $product->get_name() : self::first_line_name( $order ),
			'interval_label'       => $config ? Handypay_WC_Product::interval_label( $config['interval'], $config['interval_count'] ) : '',
			'recurring'            => (float) $order->get_meta( '_handypay_subscription_recurring' ),
			'currency'             => $order->get_currency(),
			'livemode'             => '0' !== (string) $order->get_meta( '_handypay_livemode' ),
		);
	}

	private static function first_line_name( WC_Order $order ) {
		foreach ( $order->get_items() as $item ) {
			return $item->get_name();
		}
		return '';
	}

	/** True while the customer should keep what the subscription unlocks. */
	public static function is_access_active( array $record, $grace_days = 0 ) {
		if ( in_array( $record['status'], self::ACTIVE_STATUSES, true ) ) {
			return true;
		}
		if ( 'past_due' === $record['status'] && $grace_days > 0 && $record['period_end'] ) {
			return time() < $record['period_end'] + ( $grace_days * DAY_IN_SECONDS );
		}
		return false;
	}

	// ── Finding orders ──────────────────────────────────────────────────────

	/** Private query variable carrying our filter to the older order storage. */
	const QUERY_VAR = 'handypay_meta_query';

	public static function init() {
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( __CLASS__, 'legacy_meta_query' ), 10, 2 );
	}

	/** True when WooCommerce keeps orders in its own tables rather than as posts. */
	private static function uses_order_tables() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/** Does this store keep orders as posts, or did it before it was converted? */
	public static function has_used_post_storage() {
		return ! self::uses_order_tables() || (bool) get_posts( array( 'post_type' => 'shop_order', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) );
	}

	/**
	 * wc_get_orders() with a filter on order meta.
	 *
	 * The older order storage silently IGNORES 'meta_query' and then returns
	 * the newest orders of the store, whatever was asked for. There the filter
	 * has to be added to the underlying query through WooCommerce's own hook.
	 */
	private static function query_orders( array $args, array $meta ) {
		$args['type'] = 'shop_order';
		$args[ self::uses_order_tables() ? 'meta_query' : self::QUERY_VAR ] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return wc_get_orders( $args );
	}

	/** Hooked on the older storage's query: apply the filter query_orders() asked for. */
	public static function legacy_meta_query( $wp_query_args, $query_vars ) {
		if ( ! empty( $query_vars[ self::QUERY_VAR ] ) ) {
			unset( $wp_query_args[ self::QUERY_VAR ] );
			$wp_query_args['meta_query']   = isset( $wp_query_args['meta_query'] ) ? (array) $wp_query_args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$wp_query_args['meta_query'][] = array_merge( array( 'relation' => 'AND' ), $query_vars[ self::QUERY_VAR ] );
		}
		return $wp_query_args;
	}

	/**
	 * The order whose meta $key is exactly $value. The value is read back from
	 * the order before it is returned: acting on the wrong order means giving
	 * away goods, so a lookup that went wrong must find nothing.
	 */
	private static function find_by_meta( $key, $value, array $more = array() ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return null;
		}
		$orders = self::query_orders(
			array( 'limit' => 1 ),
			array_merge( array( array( 'key' => $key, 'value' => $value ) ), $more )
		);
		$order = $orders ? reset( $orders ) : null;
		return $order instanceof WC_Order && $value === (string) $order->get_meta( $key ) ? $order : null;
	}

	/** Find the signup order for a HandyPay subscription id. */
	public static function find_order_by_subscription( $subscription_id ) {
		$order = self::find_by_meta(
			self::META_ID,
			$subscription_id,
			array( array( 'key' => self::META_RENEWAL_OF, 'compare' => 'NOT EXISTS' ) )
		);
		return $order && ! $order->get_meta( self::META_RENEWAL_OF ) ? $order : null;
	}

	/** Find any order (signup or renewal) that recorded this PaymentIntent. */
	public static function find_order_by_payment_intent( $payment_intent ) {
		return self::find_by_meta( self::META_PI, $payment_intent );
	}

	/** The renewal order already created for an invoice, if any. */
	public static function find_renewal_by_invoice( $invoice_id ) {
		return self::find_by_meta( self::META_INVOICE, $invoice_id );
	}

	/**
	 * Orders since a date that 1.2.0 tied to a HandyPay payment or subscription,
	 * oldest first, renewals left out. For the one-time check after 1.2.0.
	 *
	 * @return WC_Order[]
	 */
	public static function orders_with_payment_since( $date, $after_id, $limit ) {
		$found = array();
		$page  = 1;
		do {
			$orders = self::query_orders(
				array( 'limit' => 100, 'page' => $page++, 'orderby' => 'ID', 'order' => 'ASC', 'date_created' => '>=' . $date ),
				array(
					array(
						'relation' => 'OR',
						array( 'key' => self::META_PI, 'compare' => 'EXISTS' ),
						array( 'key' => self::META_ID, 'compare' => 'EXISTS' ),
					),
					array( 'key' => self::META_RENEWAL_OF, 'compare' => 'NOT EXISTS' ),
				)
			);
			foreach ( $orders as $order ) {
				if ( $order->get_id() > $after_id && ( $order->get_meta( self::META_PI ) || $order->get_meta( self::META_ID ) ) ) {
					$found[] = $order;
				}
				if ( count( $found ) >= $limit ) {
					return $found;
				}
			}
		} while ( count( $orders ) === 100 );
		return $found;
	}

	/** Signup orders carrying a subscription, newest first (admin list, My Account). */
	public static function query( array $args = array() ) {
		$defaults = array(
			'limit'    => 20,
			'page'     => 1,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'paginate' => true,
		);
		$meta = array(
			array(
				'key'     => self::META_ID,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => self::META_RENEWAL_OF,
				'compare' => 'NOT EXISTS',
			),
		);
		if ( ! empty( $args['status'] ) ) {
			$meta[] = array(
				'key'   => self::META_STATUS,
				'value' => (string) $args['status'],
			);
		}
		unset( $args['status'] );
		return self::query_orders( array_merge( $defaults, $args ), $meta );
	}

	/** Subscriptions belonging to a customer (by user id, else billing email). */
	public static function for_customer( $user_id, $email = '' ) {
		$args = array( 'limit' => 50, 'paginate' => false );
		if ( $user_id ) {
			$args['customer_id'] = (int) $user_id;
		} elseif ( $email ) {
			$args['billing_email'] = sanitize_email( $email );
		} else {
			return array();
		}
		$orders = self::query( $args );
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Create the WooCommerce order for a paid renewal invoice. Idempotent on
	 * the invoice id. Line items mirror the signup order; if the invoice total
	 * differs (proration, coupon expiry, fees passed to the customer) a single
	 * adjustment line keeps the order total equal to what was actually charged.
	 *
	 * @param WC_Order $parent  Signup order.
	 * @param array    $invoice Invoice payload from the webhook.
	 * @return WC_Order|WP_Error|null Null when already recorded.
	 */
	public static function record_renewal( WC_Order $parent, array $invoice ) {
		$invoice_id = (string) ( $invoice['id'] ?? '' );
		if ( '' === $invoice_id ) {
			return new WP_Error( 'handypay_no_invoice', 'Invoice id missing.' );
		}
		if ( self::find_renewal_by_invoice( $invoice_id ) ) {
			return null;
		}

		$renewal = wc_create_order(
			array(
				'customer_id' => $parent->get_customer_id(),
				'created_via' => 'handypay_renewal',
				'parent'      => $parent->get_id(),
			)
		);
		if ( is_wp_error( $renewal ) ) {
			return $renewal;
		}

		foreach ( $parent->get_items() as $item ) {
			$product = $item->get_product();
			$args    = array(
				'name'     => $item->get_name(),
				'subtotal' => $item->get_subtotal(),
				'total'    => $item->get_total(),
			);
			if ( $product ) {
				$renewal->add_product( $product, $item->get_quantity(), $args );
			}
		}
		if ( 'yes' !== (string) $parent->get_meta( '_handypay_subscription_ship_once' ) ) {
			foreach ( $parent->get_items( 'shipping' ) as $shipping ) {
				$line = new WC_Order_Item_Shipping();
				$line->set_method_title( $shipping->get_method_title() );
				$line->set_method_id( $shipping->get_method_id() );
				$line->set_total( $shipping->get_total() );
				$renewal->add_item( $line );
			}
		}

		$renewal->set_address( $parent->get_address( 'billing' ), 'billing' );
		$renewal->set_address( $parent->get_address( 'shipping' ), 'shipping' );
		$renewal->set_currency( $parent->get_currency() );
		$renewal->set_payment_method( 'handypay' );
		$renewal->set_payment_method_title( $parent->get_payment_method_title() );
		$renewal->calculate_totals();

		// Match what HandyPay actually charged.
		$paid_cents = isset( $invoice['amount_paid'] ) && is_numeric( $invoice['amount_paid'] ) ? (int) $invoice['amount_paid'] : null;
		if ( null !== $paid_cents ) {
			$paid  = round( $paid_cents / 100, wc_get_price_decimals() );
			$delta = round( $paid - (float) $renewal->get_total(), wc_get_price_decimals() );
			if ( abs( $delta ) >= 0.01 ) {
				$fee = new WC_Order_Item_Fee();
				$fee->set_name( $delta > 0 ? __( 'Fees & adjustments', 'handypay-for-woocommerce' ) : __( 'Discount & proration', 'handypay-for-woocommerce' ) );
				$fee->set_amount( $delta );
				$fee->set_total( $delta );
				$fee->set_tax_status( 'none' );
				$renewal->add_item( $fee );
				$renewal->calculate_totals( false );
			}
		}

		$payment_intent = self::invoice_payment_intent( $invoice );
		$renewal->update_meta_data( self::META_RENEWAL_OF, (string) $parent->get_id() );
		$renewal->update_meta_data( self::META_INVOICE, $invoice_id );
		$renewal->update_meta_data( self::META_ID, (string) $parent->get_meta( self::META_ID ) );
		$renewal->update_meta_data( '_handypay_livemode', (string) $parent->get_meta( '_handypay_livemode' ) );
		if ( $payment_intent ) {
			$renewal->update_meta_data( self::META_PI, $payment_intent );
		}
		$renewal->save();

		$renewal->payment_complete( $payment_intent ?: $invoice_id );
		$renewal->add_order_note(
			sprintf(
				/* translators: 1: signup order number, 2: HandyPay invoice id */
				__( 'Subscription renewal for order #%1$s, paid through HandyPay (invoice %2$s).', 'handypay-for-woocommerce' ),
				$parent->get_order_number(),
				$invoice_id
			)
		);
		$parent->add_order_note(
			sprintf(
				/* translators: %s: renewal order number */
				__( 'Renewal paid. Order #%s created for this billing period.', 'handypay-for-woocommerce' ),
				$renewal->get_order_number()
			)
		);

		/**
		 * Fires after a renewal order is created and marked paid.
		 *
		 * @param WC_Order $renewal Renewal order.
		 * @param WC_Order $parent  Signup order.
		 * @param array    $invoice Invoice payload.
		 */
		do_action( 'handypay_wc_subscription_renewed', $renewal, $parent, $invoice );

		return $renewal;
	}

	/** Subscription id referenced by an invoice payload (current and older API shapes). */
	public static function invoice_subscription_id( array $invoice ) {
		$candidates = array(
			$invoice['parent']['subscription_details']['subscription'] ?? null,
			$invoice['subscription'] ?? null,
			$invoice['lines']['data'][0]['parent']['subscription_item_details']['subscription'] ?? null,
			$invoice['lines']['data'][0]['subscription'] ?? null,
		);
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate ) {
				return $candidate;
			}
			if ( is_array( $candidate ) && ! empty( $candidate['id'] ) ) {
				return (string) $candidate['id'];
			}
		}
		return '';
	}

	/** Subscription metadata carried by an invoice payload. */
	public static function invoice_metadata( array $invoice ) {
		$candidates = array(
			$invoice['parent']['subscription_details']['metadata'] ?? null,
			$invoice['subscription_details']['metadata'] ?? null,
			$invoice['lines']['data'][0]['metadata'] ?? null,
			$invoice['metadata'] ?? null,
		);
		foreach ( $candidates as $candidate ) {
			if ( is_array( $candidate ) && ! empty( $candidate ) ) {
				return $candidate;
			}
		}
		return array();
	}

	/** PaymentIntent id that paid an invoice (current and older API shapes). */
	public static function invoice_payment_intent( array $invoice ) {
		$candidates = array(
			$invoice['payment_intent'] ?? null,
			$invoice['payments']['data'][0]['payment']['payment_intent'] ?? null,
		);
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate ) {
				return $candidate;
			}
			if ( is_array( $candidate ) && ! empty( $candidate['id'] ) ) {
				return (string) $candidate['id'];
			}
		}
		return '';
	}

	/** Current period end from an invoice payload (first line's period). */
	public static function invoice_period_end( array $invoice ) {
		$end = $invoice['lines']['data'][0]['period']['end'] ?? null;
		return is_numeric( $end ) ? (int) $end : 0;
	}

	/** Current period end from a subscription payload (subscription-level or first item). */
	public static function subscription_period_end( array $subscription ) {
		$end = $subscription['current_period_end'] ?? ( $subscription['items']['data'][0]['current_period_end'] ?? null );
		return is_numeric( $end ) ? (int) $end : 0;
	}
}
