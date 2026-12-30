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

	/** Forms to print after WooCommerce's own order form, keyed by form id. */
	private static $detached_forms = array();

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_footer', array( __CLASS__, 'print_detached_forms' ) );
		add_action( 'admin_notices', array( __CLASS__, 'review_notice' ) );
		add_action( 'admin_post_' . self::REVIEW_ACTION, array( __CLASS__, 'handle_reviewed' ) );
		// TEST label in the order list, for both kinds of order storage.
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'order_list_label' ), 20, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'order_list_label' ), 20, 2 );
		Handypay_WC_Order_Check::init();
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'HandyPay Subscriptions', 'handypay-for-woocommerce' ),
			__( 'Subscriptions', 'handypay-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function styles( $hook ) {
		$screen = get_current_screen();
		$is_order = $screen && in_array( $screen->id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
		if ( false === strpos( (string) $hook, self::PAGE ) && ! $is_order ) {
			return;
		}
		wp_register_style( 'handypay-wc-admin', false, array(), HANDYPAY_WC_VERSION );
		wp_enqueue_style( 'handypay-wc-admin' );
		wp_add_inline_style(
			'handypay-wc-admin',
			'.hpwc-pill{display:inline-flex;align-items:center;gap:6px;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:600;line-height:1.6;background:#fff;border:1px solid #e4e7ec;color:#101318;white-space:nowrap}
			.hpwc-pill::before{content:"";width:6px;height:6px;border-radius:50%;background:#9ca3af;flex:0 0 auto}
			.hpwc-pill--active::before,.hpwc-pill--trialing::before{background:#11ac35}.hpwc-pill--past_due::before,.hpwc-pill--unpaid::before,.hpwc-pill--test::before{background:#f59e0b}.hpwc-pill--canceled::before,.hpwc-pill--incomplete_expired::before{background:#dc2626}
			.hpwc-actions form{display:inline-block;margin:0 4px 4px 0}.hpwc-box p{margin:0 0 8px}.hpwc-sub{color:#2f353d}'
		);
	}

	/** Status pill markup. */
	public static function pill( $status ) {
		return '<span class="hpwc-pill hpwc-pill--' . esc_attr( $status ) . '">' . esc_html( Handypay_WC_Subscription::status_label( $status ) ) . '</span>';
	}

	/**
	 * One action button as its own nonce-protected form.
	 *
	 * The order screen is itself one big form, and a form inside a form breaks
	 * saving the order. There ($detached) only the button is printed in place;
	 * its form follows at the end of the page and the button points to it.
	 */
	private static function action_form( $order_id, $action, $label, $confirm = '', $primary = false, $detached = false ) {
		$onclick = $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '';
		$form_id = 'hpwc-' . $action . '-' . (int) $order_id;
		$form    = '<form method="post" id="' . esc_attr( $form_id ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="order_id" value="' . (int) $order_id . '">'
			. '<input type="hidden" name="sub_action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) . '">' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			. wp_nonce_field( self::ACTION . '_' . $order_id, '_wpnonce', false, false );
		$button  = '<button type="submit" form="' . esc_attr( $form_id ) . '" class="button' . ( $primary ? ' button-primary' : '' ) . '"' . $onclick . '>' . esc_html( $label ) . '</button>';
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
			return '<span class="description">' . esc_html__( 'Awaiting signup at HandyPay.', 'handypay-for-woocommerce' ) . '</span>';
		}
		if ( ! handypay_wc_api_supports_subscriptions() ) {
			return '<span class="description">' . esc_html__( 'Update HandyPay Payments to 1.2.0 or newer to manage subscriptions here.', 'handypay-for-woocommerce' ) . '</span>';
		}
		$html = '<div class="hpwc-actions">';
		$open = ! in_array( $record['status'], array( 'canceled', 'incomplete_expired' ), true );
		if ( $open && ! $record['cancel_at_period_end'] ) {
			$html .= self::action_form( $order_id, 'cancel', __( 'Cancel at period end', 'handypay-for-woocommerce' ), __( 'Stop this subscription at the end of the current period?', 'handypay-for-woocommerce' ), false, $detached );
		}
		if ( $open && $record['cancel_at_period_end'] ) {
			$html .= self::action_form( $order_id, 'resume', __( 'Resume', 'handypay-for-woocommerce' ), '', true, $detached );
		}
		if ( $open ) {
			$html .= self::action_form( $order_id, 'cancel_now', __( 'Cancel now', 'handypay-for-woocommerce' ), __( 'End this subscription immediately? The customer loses access right away and nothing further is billed.', 'handypay-for-woocommerce' ), false, $detached );
			$html .= self::action_form( $order_id, 'manage', __( 'Customer manage page', 'handypay-for-woocommerce' ), '', false, $detached );
		}
		$html .= self::action_form( $order_id, 'sync', __( 'Sync', 'handypay-for-woocommerce' ), '', false, $detached );
		return $html . '</div>';
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = Handypay_WC_Subscription::query( array( 'status' => $status, 'page' => $paged, 'limit' => 20 ) );
		$orders = is_object( $result ) && isset( $result->orders ) ? $result->orders : (array) $result;
		$total  = is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $orders );
		$pages  = is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1;
		$filters = array(
			''         => __( 'All', 'handypay-for-woocommerce' ),
			'active'   => __( 'Active', 'handypay-for-woocommerce' ),
			'trialing' => __( 'Trial', 'handypay-for-woocommerce' ),
			'past_due' => __( 'Past due', 'handypay-for-woocommerce' ),
			'canceled' => __( 'Cancelled', 'handypay-for-woocommerce' ),
		);
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'HandyPay Subscriptions', 'handypay-for-woocommerce' ); ?></h1>
			<?php
			// HandyPay Payments frames this screen and takes notices off it, so
			// the result of a button press has to be shown here.
			if ( ! has_action( 'admin_notices', array( __CLASS__, 'notices' ) ) ) {
				self::notices();
				self::review_notice();
				Handypay_WC_Order_Check::notice();
			}
			?>
			<p class="description"><?php esc_html_e( 'Recurring orders billed by HandyPay. Renewals appear as their own orders linked to the signup order; customers manage their card and cancel from My Account.', 'handypay-for-woocommerce' ); ?></p>
			<ul class="subsubsub">
				<?php $i = 0; foreach ( $filters as $key => $label ) : $i++; ?>
					<li><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'status' => $key ?: false ), admin_url( 'admin.php' ) ) ); ?>" class="<?php echo $status === $key ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?></a><?php echo $i < count( $filters ) ? ' | ' : ''; ?></li>
				<?php endforeach; ?>
			</ul>
			<table class="wp-list-table widefat fixed striped">
				<thead><tr>
					<th><?php esc_html_e( 'Subscription', 'handypay-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Customer', 'handypay-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Product', 'handypay-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'handypay-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Renews / ends', 'handypay-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'handypay-for-woocommerce' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $orders ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No subscriptions yet. Mark a product as a HandyPay subscription under Product data to start.', 'handypay-for-woocommerce' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $orders as $order ) : $r = Handypay_WC_Subscription::record( $order ); ?>
					<tr>
						<td>
							<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><strong>#<?php echo esc_html( $order->get_order_number() ); ?></strong></a>
							<?php if ( ! $r['livemode'] ) : ?> <span class="hpwc-pill hpwc-pill--test"><?php esc_html_e( 'TEST', 'handypay-for-woocommerce' ); ?></span><?php endif; ?>
							<br><code><?php echo esc_html( $r['id'] ?: '—' ); ?></code>
						</td>
						<td><?php echo esc_html( $order->get_formatted_billing_full_name() ); ?><br><span class="hpwc-sub"><?php echo esc_html( $order->get_billing_email() ); ?></span></td>
						<td><?php echo esc_html( $r['product_name'] ); ?><?php if ( $r['recurring'] > 0 ) : ?><br><span class="hpwc-sub"><?php echo wp_kses_post( wc_price( $r['recurring'], array( 'currency' => $r['currency'] ) ) . ' ' . esc_html( $r['interval_label'] ) ); ?></span><?php endif; ?></td>
						<td><?php echo wp_kses_post( self::pill( $r['status'] ) ); ?><?php if ( $r['cancel_at_period_end'] ) : ?><br><span class="hpwc-sub"><?php esc_html_e( 'Ends at period end', 'handypay-for-woocommerce' ); ?></span><?php endif; ?></td>
						<td><?php echo $r['period_end'] ? esc_html( wp_date( get_option( 'date_format' ), $r['period_end'] ) ) : '—'; ?></td>
						<td><?php echo self::actions_html( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built; wp_kses_post() would strip the forms. ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => add_query_arg( 'paged', '%#%' ),
								'format'  => '',
								'current' => $paged,
								'total'   => $pages,
							)
						)
					);
					?>
					<span class="displaying-num"><?php echo esc_html( sprintf( /* translators: %d: number of subscriptions */ _n( '%d subscription', '%d subscriptions', $total, 'handypay-for-woocommerce' ), $total ) ); ?></span>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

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
			echo '<p class="description">' . esc_html__( 'Not a subscription order.', 'handypay-for-woocommerce' ) . '</p>';
			return;
		}
		$r = Handypay_WC_Subscription::record( $order );
		echo '<div class="hpwc-box">';
		echo '<p>' . wp_kses_post( self::pill( $r['status'] ) ) . ( $r['cancel_at_period_end'] ? ' <span class="description">' . esc_html__( 'ends at period end', 'handypay-for-woocommerce' ) . '</span>' : '' ) . '</p>';
		echo '<p><code>' . esc_html( $r['id'] ?: '—' ) . '</code></p>';
		if ( $r['recurring'] > 0 ) {
			echo '<p>' . wp_kses_post( wc_price( $r['recurring'], array( 'currency' => $r['currency'] ) ) ) . ' ' . esc_html( $r['interval_label'] ) . '</p>';
		}
		if ( $r['period_end'] ) {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'Current period ends %s', 'handypay-for-woocommerce' ), wp_date( get_option( 'date_format' ), $r['period_end'] ) ) ) . '</p>';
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
		if ( ! $order || ! $sub_id ) {
			wp_safe_redirect( add_query_arg( 'hpwc_err', rawurlencode( __( 'No HandyPay subscription is stored on that order.', 'handypay-for-woocommerce' ) ), $back ) );
			exit;
		}
		$result = self::run_action( $order, $sub_id, $action, wp_get_current_user()->display_name );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'hpwc_err', rawurlencode( $result->get_error_message() ), $back ) );
			exit;
		}
		if ( 'manage' === $action && is_string( $result ) ) {
			wp_redirect( $result ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- HandyPay manage URL, off-site by design.
			exit;
		}
		wp_safe_redirect( add_query_arg( 'hpwc_ok', rawurlencode( (string) $result ), $back ) );
		exit;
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
				$ok   = __( 'The subscription will end at the close of the current period.', 'handypay-for-woocommerce' );
				break;
			case 'cancel_now':
				$resp = $client->cancel_subscription( $sub_id, false );
				$note = /* translators: %s: person who acted */ __( 'Subscription cancelled immediately by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'The subscription was cancelled.', 'handypay-for-woocommerce' );
				break;
			case 'resume':
				$resp = $client->resume_subscription( $sub_id );
				$note = /* translators: %s: person who acted */ __( 'Scheduled cancellation reversed by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'The subscription will continue.', 'handypay-for-woocommerce' );
				break;
			case 'sync':
				$resp = $client->get_subscription( $sub_id );
				$note = /* translators: %s: person who acted */ __( 'Subscription details refreshed from HandyPay by %s.', 'handypay-for-woocommerce' );
				$ok   = __( 'Subscription details refreshed.', 'handypay-for-woocommerce' );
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

	public static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only messages from our own redirect.
		if ( ! empty( $_GET['hpwc_ok'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['hpwc_ok'] ) ) ) . '</p></div>';
		}
		if ( ! empty( $_GET['hpwc_err'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__( 'HandyPay', 'handypay-for-woocommerce' ) . ':</strong> ' . esc_html( sanitize_text_field( wp_unslash( $_GET['hpwc_err'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
	}
}
