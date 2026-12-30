<?php
/**
 * Merchant-side subscription management: a WooCommerce > Subscriptions list,
 * a box on the order screen, and cancel / resume / sync / manage actions that
 * run through the HandyPay API and write the result back onto the order.
 *
 * @package Handypay_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_WC_Admin {

	const PAGE   = 'handypay-wc-subscriptions';
	const ACTION = 'handypay_wc_sub_action';
	const REVIEW_ACTION = 'handypay_wc_order_reviewed';
	const PER_PAGE = 20;
	const RESULT   = 'handypay_wc_result_';

	/** Forms to print after WooCommerce's own order form, keyed by form id. */
	private static $detached_forms = array();

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_footer', array( __CLASS__, 'print_detached_forms' ) );
		add_action( 'admin_post_' . self::REVIEW_ACTION, array( __CLASS__, 'handle_reviewed' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_notices', array( __CLASS__, 'review_notice' ) );
		add_action( 'handypay_app_notices', array( __CLASS__, 'app_notices' ) );
		// TEST label in the order list, for both kinds of order storage.
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'order_list_label' ), 20, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'order_list_label' ), 20, 2 );
		Handypay_WC_Order_Check::init();
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'HandyPay subscriptions', 'handypay-for-woocommerce' ),
			__( 'Subscriptions', 'handypay-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	// ── Look ────────────────────────────────────────────────────────────────

	/** The HandyPay look came with HandyPay Payments 1.3.0. With an older one this screen uses WordPress's own. */
	private static function has_look() {
		return class_exists( 'Handypay_UI' );
	}

	/** Inside HandyPay's frame, where its script asks before something is cancelled. */
	private static function is_framed() {
		return self::has_look() && Handypay_App_Shell::is_app_screen();
	}

	public static function styles( $hook ) {
		$screen   = get_current_screen();
		$is_order = $screen && in_array( $screen->id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
		$is_page  = false !== strpos( (string) $hook, self::PAGE );
		if ( ! $is_page && ! $is_order ) {
			return;
		}
		if ( $is_page && self::has_look() ) {
			wp_enqueue_style( 'handypay-ui', HANDYPAY_PLUGIN_URL . 'assets/css/handypay-ui.css', array(), HANDYPAY_VERSION );
			wp_enqueue_script( 'handypay-ui', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-ui.js', array(), HANDYPAY_VERSION, true );
		}
		wp_register_style( 'handypay-wc-admin', false, array(), HANDYPAY_WC_VERSION );
		wp_enqueue_style( 'handypay-wc-admin' );
		wp_add_inline_style(
			'handypay-wc-admin',
			'.hpwc-pill{display:inline-flex;align-items:center;gap:6px;padding:2px 8px;border-radius:8px;font-size:12px;font-weight:500;line-height:18px;background:#fff;border:1px solid #e5e7eb;color:#101318;white-space:nowrap}
			.hpwc-pill::before{content:"";width:6px;height:6px;border-radius:50%;background:#9ca3af;flex:0 0 auto}
			.hpwc-pill--active::before{background:#21c45d}.hpwc-pill--trialing::before{background:#3c83f6}.hpwc-pill--past_due::before,.hpwc-pill--incomplete::before,.hpwc-pill--pending::before,.hpwc-pill--test::before{background:#f59f0a}.hpwc-pill--unpaid::before{background:#ef4343}
			.hpwc-actions{display:flex;flex-wrap:wrap;gap:8px}.hpu-drawer__foot .hpwc-actions{justify-content:flex-end}.hpwc-actions form{margin:0}.hpwc-box p,.hpwc-box .hpwc-actions{margin:0 0 10px}.hpwc-sub{display:block;color:#4b515c}'
		);
	}

	/** Status pill markup. $own draws it without HandyPay's stylesheet, for WooCommerce's order screen. */
	public static function pill( $status, $own = false ) {
		$label = Handypay_WC_Subscription::status_label( $status );
		return self::has_look() && ! $own ? Handypay_UI::badge( $status, $label ) : '<span class="hpwc-pill hpwc-pill--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}

	private static function test_label() {
		return self::has_look() ? Handypay_UI::badge( 'test' ) : '<span class="hpwc-pill hpwc-pill--test">' . esc_html__( 'Test', 'handypay-for-woocommerce' ) . '</span>';
	}

	private static function money( $amount, $currency ) {
		return self::has_look() ? Handypay_UI::money_html( (int) round( (float) $amount * 100 ), $currency ) : wp_kses_post( wc_price( $amount, array( 'currency' => $currency ) ) );
	}

	private static function day( $time ) {
		return $time ? wp_date( get_option( 'date_format' ), $time ) : '';
	}

	// ── Buttons ─────────────────────────────────────────────────────────────

	/**
	 * One action button as its own nonce-protected form.
	 *
	 * The order screen is itself one big form, and a form inside a form breaks
	 * saving the order. There ($detached) only the button is printed in place;
	 * its form follows at the end of the page and the button points to it.
	 */
	private static function action_form( $order_id, $action, $label, $confirm = '', $primary = false, $detached = false ) {
		$ask     = $confirm && self::is_framed() ? ' data-hpu-confirm="' . esc_attr( $confirm ) . '" data-hpu-confirm-ok="' . esc_attr( $label ) . '" data-hpu-confirm-no="' . esc_attr__( 'Go back', 'handypay-for-woocommerce' ) . '"' : '';
		$onclick = $confirm && ! $ask ? ' onclick="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr( $confirm ) . '"' : '';
		$class   = self::has_look() && ! $detached ? 'hpu-btn' . ( $primary ? ' hpu-btn--primary' : '' ) : 'button' . ( $primary ? ' button-primary' : '' );
		$form_id = 'hpwc-' . $action . '-' . (int) $order_id;
		$form    = '<form method="post" id="' . esc_attr( $form_id ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $ask . '>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="order_id" value="' . (int) $order_id . '">'
			. '<input type="hidden" name="sub_action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( remove_query_arg( 'hpwc_done', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ) . '">' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $order_id ) ) . '">';
		$button  = '<button type="submit" form="' . esc_attr( $form_id ) . '" class="' . $class . '"' . $onclick . '>' . esc_html( $label ) . '</button>';
		if ( $detached ) {
			self::$detached_forms[ $form_id ] = $form . '</form>';
			return $button . ' ';
		}
		return $form . $button . '</form>';
	}

	public static function print_detached_forms() {
		echo implode( '', self::$detached_forms ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in action_form().
	}

	/** The action buttons that make sense for a record. */
	public static function actions_html( array $record, $detached = false ) {
		$order_id = $record['order']->get_id();
		if ( ! $record['id'] ) {
			return '<span class="description">' . esc_html__( 'The customer has not finished signing up yet.', 'handypay-for-woocommerce' ) . '</span>';
		}
		if ( ! handypay_wc_api_supports_subscriptions() ) {
			return '<span class="description">' . esc_html__( 'Update HandyPay Payments to 1.2.0 or newer to manage subscriptions here.', 'handypay-for-woocommerce' ) . '</span>';
		}
		$html  = '<div class="hpwc-actions">';
		$open  = ! in_array( $record['status'], array( 'canceled', 'incomplete_expired' ), true );
		$until = self::day( $record['period_end'] );
		if ( $open && ! $record['cancel_at_period_end'] ) {
			$html .= self::action_form(
				$order_id,
				'cancel',
				__( 'Cancel at period end', 'handypay-for-woocommerce' ),
				/* translators: %s: date */
				$until ? sprintf( __( 'Stop this subscription on %s? The customer keeps it until then and is not charged again.', 'handypay-for-woocommerce' ), $until ) : __( 'Stop this subscription at the end of the current period? The customer is not charged again.', 'handypay-for-woocommerce' ),
				false,
				$detached
			);
		}
		if ( $open && $record['cancel_at_period_end'] ) {
			$html .= self::action_form( $order_id, 'resume', __( 'Resume', 'handypay-for-woocommerce' ), '', true, $detached );
		}
		if ( $open ) {
			$html .= self::action_form( $order_id, 'cancel_now', __( 'Cancel now', 'handypay-for-woocommerce' ), __( 'End this subscription now? The customer loses it right away and is not charged again. Money already paid is not given back. This cannot be undone.', 'handypay-for-woocommerce' ), false, $detached );
			$html .= self::action_form( $order_id, 'manage', __( 'Customer\'s manage page', 'handypay-for-woocommerce' ), '', false, $detached );
		}
		$html .= self::action_form( $order_id, 'sync', __( 'Update from HandyPay', 'handypay-for-woocommerce' ), '', false, $detached );
		return $html . '</div>';
	}

	// ── Figures ─────────────────────────────────────────────────────────────

	/** Does WooCommerce keep orders in its own tables here? */
	private static function has_order_tables() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/** Order number, name or email, as part of an order query. */
	private static function search_args( $term ) {
		$term = ltrim( $term, '# ' );
		if ( '' === $term ) {
			return array();
		}
		// A number is an order first: as text it would also be found in phone numbers and postcodes.
		$order = ctype_digit( $term ) ? wc_get_order( (int) $term ) : null;
		if ( $order instanceof WC_Order ) {
			$signup = (int) $order->get_meta( Handypay_WC_Subscription::META_RENEWAL_OF );
			return array( 'post__in' => array( $signup ? $signup : $order->get_id() ) );
		}
		if ( self::has_order_tables() ) {
			return array( 's' => $term );
		}
		$found = wc_order_search( $term );
		return array( 'post__in' => $found ? $found : array( 0 ) );
	}

	/**
	 * How often these signup orders were renewed and what that brought in.
	 *
	 * @param int[] $order_ids
	 * @return array<int,array{0:int,1:float}> Signup order id => paid renewals and their total.
	 */
	private static function renewals( array $order_ids ) {
		global $wpdb;
		if ( ! $order_ids ) {
			return array();
		}
		$paid = array_map( function ( $status ) { return 'wc-' . $status; }, wc_get_is_paid_statuses() );
		$in   = function ( array $values ) { return implode( ',', array_fill( 0, count( $values ), '%s' ) ); };
		$from = self::has_order_tables()
			? "SUM(o.total_amount) AS total FROM {$wpdb->prefix}wc_orders_meta m JOIN {$wpdb->prefix}wc_orders o ON o.id = m.order_id WHERE o.status"
			: "SUM(t.meta_value) AS total FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} o ON o.ID = m.post_id JOIN {$wpdb->postmeta} t ON t.post_id = o.ID AND t.meta_key = '_order_total' WHERE o.post_status";
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from $wpdb, values are prepared, and figures must be current.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS signup, COUNT(*) AS n, $from IN ({$in( $paid )}) AND m.meta_key = %s AND m.meta_value IN ({$in( $order_ids )}) GROUP BY m.meta_value",
				array_merge( $paid, array( Handypay_WC_Subscription::META_RENEWAL_OF ), array_map( 'strval', $order_ids ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['signup'] ] = array( (int) $row['n'], (float) $row['total'] );
		}
		return $out;
	}

	/** "3 paid", or "None yet". */
	private static function renewals_text( $renewals ) {
		/* translators: %s: number of renewals */
		return $renewals ? sprintf( _n( '%s paid', '%s paid', $renewals[0], 'handypay-for-woocommerce' ), number_format_i18n( $renewals[0] ) ) : __( 'None yet', 'handypay-for-woocommerce' );
	}

	/** Date of the next payment, or why there is none. */
	private static function next_payment( array $record ) {
		if ( ! $record['cancel_at_period_end'] && in_array( $record['status'], Handypay_WC_Subscription::ACTIVE_STATUSES, true ) && $record['period_end'] ) {
			return self::day( $record['period_end'] );
		}
		return 'past_due' === $record['status'] ? __( 'Trying again', 'handypay-for-woocommerce' ) : __( 'None', 'handypay-for-woocommerce' );
	}

	private static function status_note( array $record ) {
		$open = ! in_array( $record['status'], array( 'canceled', 'incomplete_expired' ), true );
		if ( $open && $record['cancel_at_period_end'] ) {
			/* translators: %s: date */
			return $record['period_end'] ? sprintf( __( 'Ends %s', 'handypay-for-woocommerce' ), self::day( $record['period_end'] ) ) : __( 'Ends at period end', 'handypay-for-woocommerce' );
		}
		return 'past_due' === $record['status'] ? __( 'Card refused', 'handypay-for-woocommerce' ) : '';
	}

	// ── Screen ──────────────────────────────────────────────────────────────

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI, pill(), money() and actions_html() return escaped markup; everything else is escaped where it is printed.

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which part of the list to show.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$find   = self::search_args( $search );
		$labels = array(
			''         => __( 'All', 'handypay-for-woocommerce' ),
			'active'   => __( 'Active', 'handypay-for-woocommerce' ),
			'trialing' => __( 'Trial', 'handypay-for-woocommerce' ),
			'past_due' => __( 'Past due', 'handypay-for-woocommerce' ),
			'canceled' => __( 'Cancelled', 'handypay-for-woocommerce' ),
		);
		$status = isset( $labels[ $status ] ) ? $status : '';
		$url    = function ( $tab ) use ( $search ) {
			return add_query_arg( array_filter( array( 'page' => self::PAGE, 'status' => $tab, 's' => rawurlencode( $search ) ) ), admin_url( 'admin.php' ) );
		};
		$tabs   = array();
		foreach ( $labels as $key => $label ) {
			$tabs[ $key ] = array( $label, $url( $key ), (int) Handypay_WC_Subscription::query( array( 'status' => $key, 'limit' => 1, 'return' => 'ids' ) + $find )->total );
		}
		$total  = $tabs[ $status ][2];
		$paged  = min( $paged, max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$orders = $total ? Handypay_WC_Subscription::query( array( 'status' => $status, 'page' => $paged, 'limit' => self::PER_PAGE ) + $find )->orders : array();

		$title = __( 'Store subscriptions', 'handypay-for-woocommerce' );
		$about = __( 'Subscriptions sold in this store. Every renewal becomes its own order. Customers change their card or cancel under My account.', 'handypay-for-woocommerce' );
		if ( self::has_look() ) {
			// WordPress moves notices to after this marker; without it they land inside the title.
			echo self::is_framed() ? '' : '<hr class="wp-header-end">';
			Handypay_UI::page_start( $title, $about );
		} else {
			echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1><p class="description">' . esc_html( $about ) . '</p>';
		}
		// HandyPay Payments before 1.3.0 takes every notice off this screen.
		if ( ! did_action( 'handypay_app_notices' ) && ! has_action( 'admin_notices', array( __CLASS__, 'notices' ) ) ) {
			self::notices();
			self::review_notice();
			Handypay_WC_Order_Check::notice();
		}

		if ( ! $tabs[''][2] && '' === $search ) {
			self::nothing( __( 'No subscriptions yet', 'handypay-for-woocommerce' ), __( 'Edit a product, tick HandyPay subscription under Product data and choose how often it renews. Every sign-up then shows here.', 'handypay-for-woocommerce' ), __( 'Go to products', 'handypay-for-woocommerce' ), admin_url( 'edit.php?post_type=product' ) );
		} else {
			self::toolbar( $tabs, $status, $search );
			if ( $orders ) {
				self::table( $orders );
				self::pager( $paged, $total, $url( $status ) );
			} elseif ( '' !== $search ) {
				/* translators: %s: what was searched for */
				self::nothing( sprintf( __( 'Nothing found for "%s"', 'handypay-for-woocommerce' ), $search ), __( 'Search by order number, name or email address.', 'handypay-for-woocommerce' ), __( 'Show all subscriptions', 'handypay-for-woocommerce' ), admin_url( 'admin.php?page=' . self::PAGE ) );
			} else {
				self::nothing( __( 'Nothing here', 'handypay-for-woocommerce' ), __( 'No subscription is in this state right now.', 'handypay-for-woocommerce' ), __( 'Show all subscriptions', 'handypay-for-woocommerce' ), admin_url( 'admin.php?page=' . self::PAGE ) );
			}
		}
		echo '</div>';
	}

	private static function nothing( $title, $text, $button, $url ) {
		if ( self::has_look() ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'repeat', $title, $text, Handypay_UI::button( $button, array( 'href' => $url ) ) ) . '</section>';
			return;
		}
		echo '<h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p><p><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $button ) . '</a></p>';
	}

	private static function toolbar( array $tabs, $status, $search ) {
		$label = __( 'Search subscriptions', 'handypay-for-woocommerce' );
		$form  = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" role="search"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		$input = '<input type="search" id="hpwc-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Order, name or email', 'handypay-for-woocommerce' ) . '"';
		if ( self::has_look() ) {
			echo '<div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $status, __( 'State', 'handypay-for-woocommerce' ) ) . $form
				. '<div class="hpu-search"><label class="hpu-sr" for="hpwc-search">' . esc_html( $label ) . '</label>' . Handypay_UI::icon( 'search' ) . $input . ' class="hpu-input"></div>' . Handypay_UI::button( __( 'Search', 'handypay-for-woocommerce' ), array( 'type' => 'submit' ) ) . '</form></div>';
			return;
		}
		$links = array();
		foreach ( $tabs as $key => $tab ) {
			$links[] = '<li><a href="' . esc_url( $tab[1] ) . '"' . ( (string) $key === $status ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $tab[0] ) . ' <span class="count">(' . esc_html( number_format_i18n( $tab[2] ) ) . ')</span></a></li>';
		}
		echo '<ul class="subsubsub">' . implode( ' | ', $links ) . '</ul>' . $form . '<p class="search-box"><label class="screen-reader-text" for="hpwc-search">' . esc_html( $label ) . '</label>' . $input . '> <button type="submit" class="button">' . esc_html__( 'Search', 'handypay-for-woocommerce' ) . '</button></p></form>';
	}

	private static function pager( $paged, $total, $url ) {
		if ( self::has_look() ) {
			echo $total > self::PER_PAGE ? Handypay_UI::pager( $paged, self::PER_PAGE, $total, $url ) : '';
			return;
		}
		$links = paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', $url ), 'format' => '', 'current' => $paged, 'total' => (int) ceil( $total / self::PER_PAGE ) ) );
		echo $links ? '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>' : '';
	}

	/** With the HandyPay look a row opens a panel with the buttons; without it they are in the row. */
	private static function table( array $orders ) {
		$look     = self::has_look();
		$renewals = self::renewals( array_map( function ( $order ) { return $order->get_id(); }, $orders ) );
		$heads    = array( __( 'Customer', 'handypay-for-woocommerce' ), __( 'Product', 'handypay-for-woocommerce' ), __( 'Status', 'handypay-for-woocommerce' ), __( 'Next payment', 'handypay-for-woocommerce' ), __( 'Renewals', 'handypay-for-woocommerce' ), __( 'Signup order', 'handypay-for-woocommerce' ) );
		if ( ! $look ) {
			$heads[] = __( 'Actions', 'handypay-for-woocommerce' );
		}
		echo $look ? '<div class="hpu-tablewrap"><table class="hpu-table">' : '<table class="wp-list-table widefat striped">';
		echo '<thead><tr><th scope="col">' . implode( '</th><th scope="col">', array_map( 'esc_html', $heads ) ) . '</th></tr></thead><tbody>';
		$sub     = function ( $html ) use ( $look ) { return '' !== $html ? '<span class="' . ( $look ? 'hpu-table__sub' : 'hpwc-sub' ) . '">' . $html . '</span>' : ''; };
		$drawers = '';
		foreach ( $orders as $order ) {
			$r     = Handypay_WC_Subscription::record( $order );
			$won   = $renewals[ $order->get_id() ] ?? null;
			$email = $order->get_billing_email();
			$who   = trim( $order->get_formatted_billing_full_name() );
			$who   = '' !== $who ? $who : ( $email ? $email : __( 'Guest', 'handypay-for-woocommerce' ) );
			$cells = array(
				( $look ? '<button type="button" class="hpu-rowlink" aria-haspopup="dialog" data-hpu-open="hpwc-' . (int) $order->get_id() . '">' . esc_html( $who ) . '</button>' : '<strong>' . esc_html( $who ) . '</strong>' ) . $sub( $who !== $email ? esc_html( $email ) : '' ),
				esc_html( $r['product_name'] ) . $sub( $r['recurring'] > 0 ? self::money( $r['recurring'], $r['currency'] ) . ' ' . esc_html( $r['interval_label'] ) : '' ),
				self::pill( $r['status'] ) . ( $r['livemode'] ? '' : ' ' . self::test_label() ) . $sub( esc_html( self::status_note( $r ) ) ),
				esc_html( self::next_payment( $r ) ),
				esc_html( self::renewals_text( $won ) ) . $sub( $won ? self::money( $won[1], $r['currency'] ) : '' ),
				'<a' . ( $look ? ' class="hpu-link"' : '' ) . ' href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>',
			);
			if ( $look ) {
				$drawers .= self::drawer( $r, $who, $won );
			} else {
				$cells[] = self::actions_html( $r );
			}
			echo '<tr>';
			foreach ( $cells as $i => $html ) {
				echo '<td' . ( $i ? ' data-label="' . esc_attr( $heads[ $i ] ) . '"' : '' ) . '><span>' . $html . '</span></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>' . ( $look ? '</div>' : '' ) . $drawers;
	}

	/** Everything about one subscription, and what can be done with it. */
	private static function drawer( array $r, $who, $renewals ) {
		$order = $r['order'];
		$id    = 'hpwc-' . (int) $order->get_id();
		$email = $order->get_billing_email();
		$facts = array(
			__( 'Email', 'handypay-for-woocommerce' )           => $email ? '<a class="hpu-link" href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>' : '',
			__( 'Product', 'handypay-for-woocommerce' )         => esc_html( $r['product_name'] ),
			__( 'Amount', 'handypay-for-woocommerce' )          => $r['recurring'] > 0 ? self::money( $r['recurring'], $r['currency'] ) . ' ' . esc_html( $r['interval_label'] ) : '',
			__( 'Next payment', 'handypay-for-woocommerce' )    => esc_html( self::next_payment( $r ) ),
			__( 'Renewals', 'handypay-for-woocommerce' )        => esc_html( self::renewals_text( $renewals ) ) . ( $renewals ? ', ' . self::money( $renewals[1], $r['currency'] ) : '' ),
			__( 'Signup order', 'handypay-for-woocommerce' )    => '<a class="hpu-link" href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>',
			__( 'Started', 'handypay-for-woocommerce' )         => $order->get_date_created() ? esc_html( self::day( $order->get_date_created()->getTimestamp() ) ) : '',
			__( 'Subscription ID', 'handypay-for-woocommerce' ) => $r['id'] ? '<code class="hpu-mono">' . esc_html( $r['id'] ) . '</code>' : '',
		);
		$list = '';
		foreach ( array_filter( $facts ) as $label => $value ) {
			$list .= '<dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd>';
		}
		return '<dialog class="hpu-drawer" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"><div class="hpu-drawer__head"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html( $who ) . '</h2>'
			. Handypay_UI::button( __( 'Close', 'handypay-for-woocommerce' ), array( 'size' => 'icon', 'icon' => 'x', 'variant' => 'ghost', 'data-hpu-close' => true ) ) . '</div><div class="hpu-drawer__body">'
			. '<div class="hpu-actions">' . self::pill( $r['status'] ) . ( $r['livemode'] ? '' : self::test_label() ) . '<span class="hpu-muted">' . esc_html( self::status_note( $r ) ) . '</span></div><dl class="hpu-facts">' . $list . '</dl></div><div class="hpu-drawer__foot">' . self::actions_html( $r ) . '</div></dialog>';
	}

	// phpcs:enable

	// ── Order screen ────────────────────────────────────────────────────────

	public static function meta_boxes() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'handypay-wc-subscription', __( 'HandyPay subscription', 'handypay-for-woocommerce' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'default' );
		}
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$renewal_of = (int) $order->get_meta( Handypay_WC_Subscription::META_RENEWAL_OF );
		if ( $renewal_of ) {
			$parent = wc_get_order( $renewal_of );
			echo '<div class="hpwc-box"><p>' . sprintf(
				/* translators: %s: link to the signup order */
				esc_html__( 'Renewal of %s.', 'handypay-for-woocommerce' ),
				$parent ? '<a href="' . esc_url( $parent->get_edit_order_url() ) . '">#' . esc_html( $parent->get_order_number() ) . '</a>' : '#' . (int) $renewal_of
			) . '</p><p><code>' . esc_html( (string) $order->get_meta( Handypay_WC_Subscription::META_INVOICE ) ) . '</code></p></div>';
			return;
		}
		if ( ! $order->get_meta( Handypay_WC_Subscription::META_ID ) && 'yes' !== $order->get_meta( '_handypay_subscription' ) ) {
			echo '<p class="description">' . esc_html__( 'This order has no subscription.', 'handypay-for-woocommerce' ) . '</p>';
			return;
		}
		$r        = Handypay_WC_Subscription::record( $order );
		$renewals = self::renewals( array( $order->get_id() ) );
		$renewals = $renewals ? reset( $renewals ) : null;
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() and money() return escaped markup.
		echo '<div class="hpwc-box"><p>' . self::pill( $r['status'], true ) . ' <span class="description">' . esc_html( self::status_note( $r ) ) . '</span></p>';
		if ( $r['recurring'] > 0 ) {
			echo '<p>' . self::money( $r['recurring'], $r['currency'] ) . ' ' . esc_html( $r['interval_label'] ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Next payment:', 'handypay-for-woocommerce' ) . ' ' . esc_html( self::next_payment( $r ) ) . '<br>'
			. esc_html__( 'Renewals:', 'handypay-for-woocommerce' ) . ' ' . esc_html( self::renewals_text( $renewals ) ) . ( $renewals ? ', ' . self::money( $renewals[1], $r['currency'] ) : '' ) . '</p>';
		// phpcs:enable
		if ( $r['id'] ) {
			echo '<p><code>' . esc_html( $r['id'] ) . '</code></p>';
		}
		echo self::actions_html( $r, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built; wp_kses_post() would strip the buttons.
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'All subscriptions', 'handypay-for-woocommerce' ) . '</a></p></div>';
	}

	public static function handle_action() {
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		check_admin_referer( self::ACTION . '_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage subscriptions.', 'handypay-for-woocommerce' ) );
		}
		$action = isset( $_POST['sub_action'] ) ? sanitize_key( wp_unslash( $_POST['sub_action'] ) ) : '';
		$back   = wp_get_referer() ?: admin_url( 'admin.php?page=' . self::PAGE );
		$order  = wc_get_order( $order_id );
		$sub_id = $order ? (string) $order->get_meta( Handypay_WC_Subscription::META_ID ) : '';
		$result = $order && $sub_id
			? self::run_action( $order, $sub_id, $action, wp_get_current_user()->display_name )
			: new WP_Error( 'handypay_wc_none', __( 'No HandyPay subscription is stored on that order.', 'handypay-for-woocommerce' ) );
		if ( 'manage' === $action && is_string( $result ) ) {
			wp_redirect( $result ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- HandyPay manage URL, off-site by design.
			exit;
		}
		// Kept for this person only. In the address bar anyone could write a message.
		set_transient( self::RESULT . get_current_user_id(), is_wp_error( $result ) ? array( 'error', self::explain( $result ) ) : array( 'success', (string) $result ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'hpwc_done', 1, $back ) );
		exit;
	}

	/** What a failed action means for the merchant. */
	private static function explain( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( 429 === $status ) {
			return __( 'HandyPay is busy. Wait a minute, then try again.', 'handypay-for-woocommerce' );
		}
		if ( 401 === $status ) {
			return __( 'HandyPay did not accept this website\'s key. Connect HandyPay again under HandyPay > Settings.', 'handypay-for-woocommerce' );
		}
		if ( $status >= 500 || 'http_request_failed' === $error->get_error_code() ) {
			return __( 'HandyPay did not answer, so it is not certain that this went through. Press "Update from HandyPay" to see where the subscription stands.', 'handypay-for-woocommerce' );
		}
		return $error->get_error_message();
	}

	/**
	 * Run a subscription action through the API and record the outcome.
	 *
	 * @return string|WP_Error Success message, the manage URL for 'manage', or an error.
	 */
	public static function run_action( WC_Order $order, $sub_id, $action, $actor ) {
		if ( ! handypay_wc_api_supports_subscriptions() ) {
			return new WP_Error( 'handypay_wc_outdated', __( 'Update HandyPay Payments to 1.2.0 or newer to manage subscriptions.', 'handypay-for-woocommerce' ) );
		}
		$client = new Handypay_Api_Client();
		switch ( $action ) {
			case 'cancel':
				$resp = $client->cancel_subscription( $sub_id, true );
				$note = /* translators: %s: person who acted */ __( 'Cancellation at period end requested by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'Done. The subscription ends at the end of the current period and the customer is not charged again.', 'handypay-for-woocommerce' );
				break;
			case 'cancel_now':
				$resp = $client->cancel_subscription( $sub_id, false );
				$note = /* translators: %s: person who acted */ __( 'Subscription cancelled immediately by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'Done. The subscription has ended and the customer is not charged again.', 'handypay-for-woocommerce' );
				break;
			case 'resume':
				$resp = $client->resume_subscription( $sub_id );
				$note = /* translators: %s: person who acted */ __( 'Scheduled cancellation reversed by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'Done. The subscription goes on as before.', 'handypay-for-woocommerce' );
				break;
			case 'sync':
				$resp = $client->get_subscription( $sub_id );
				$note = /* translators: %s: person who acted */ __( 'Subscription details refreshed from HandyPay by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'Done. The subscription now shows what HandyPay has on record.', 'handypay-for-woocommerce' );
				break;
			case 'manage':
				$resp = $client->create_subscription_portal_session( $sub_id, $order->get_view_order_url() );
				if ( is_wp_error( $resp ) ) {
					return $resp;
				}
				$url = isset( $resp['url'] ) ? (string) $resp['url'] : '';
				return $url ? $url : new WP_Error( 'handypay_wc_no_url', __( 'HandyPay did not return a manage page URL.', 'handypay-for-woocommerce' ) );
			default:
				return new WP_Error( 'handypay_wc_bad_action', __( 'Unknown action.', 'handypay-for-woocommerce' ) );
		}
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( is_array( $resp ) && ! empty( $resp['id'] ) ) {
			Handypay_WC_Subscription::attach_from_api( $order, $resp );
		}
		$order->add_order_note( sprintf( $note, $actor ) );
		return $ok;
	}

	/** Mark orders paid in test mode, so nobody ships them. */
	public static function order_list_label( $column, $order_or_id ) {
		if ( 'order_number' !== $column ) {
			return;
		}
		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		if ( $order instanceof WC_Order && '0' === (string) $order->get_meta( '_handypay_livemode' ) ) {
			echo ' <span class="hpwc-pill hpwc-pill--test">' . esc_html__( 'TEST', 'handypay-for-woocommerce' ) . '</span>';
		}
	}

	/** Orders where money and order do not agree, until someone has looked. */
	public static function review_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$orders = Handypay_WC_Settlement::orders_to_review();
		if ( ! $orders ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'HandyPay: these orders need your attention', 'handypay-for-woocommerce' ) . '</strong></p>';
		foreach ( array_slice( $orders, 0, 5, true ) as $order_id => $reason ) {
			$order = wc_get_order( $order_id );
			$name  = $order ? '#' . $order->get_order_number() : '#' . (int) $order_id;
			$url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::REVIEW_ACTION . '&order_id=' . (int) $order_id ), self::REVIEW_ACTION . '_' . (int) $order_id );
			echo '<p>' . ( $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '"><strong>' . esc_html( $name ) . '</strong></a>' : '<strong>' . esc_html( $name ) . '</strong>' )
				. ' ' . esc_html( $reason ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Done, hide this', 'handypay-for-woocommerce' ) . '</a></p>';
		}
		if ( count( $orders ) > 5 ) {
			/* translators: %d: number of further orders */
			echo '<p>' . esc_html( sprintf( _n( 'And %d more order.', 'And %d more orders.', count( $orders ) - 5, 'handypay-for-woocommerce' ), count( $orders ) - 5 ) ) . '</p>';
		}
		echo '</div>';
	}

	public static function handle_reviewed() {
		$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
		check_admin_referer( self::REVIEW_ACTION . '_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'handypay-for-woocommerce' ) );
		}
		Handypay_WC_Settlement::clear_review( $order_id );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** HandyPay's own screens take WordPress notices off. What concerns orders comes back on the first of them and on this one. */
	public static function app_notices() {
		if ( in_array( Handypay_App_Shell::current_page(), array( 'handypay', self::PAGE ), true ) ) {
			self::notices();
			self::review_notice();
			Handypay_WC_Order_Check::notice();
		}
	}

	/** What came of the button this person just pressed. Shown once. */
	public static function notices() {
		if ( empty( $_GET['hpwc_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says that there may be a message.
			return;
		}
		$result = get_transient( self::RESULT . get_current_user_id() );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( self::RESULT . get_current_user_id() );
		list( $type, $message ) = $result;
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . ( 'error' === $type ? '<strong>' . esc_html__( 'That did not work.', 'handypay-for-woocommerce' ) . '</strong> ' : '' ) . esc_html( $message ) . '</p></div>';
	}
}
