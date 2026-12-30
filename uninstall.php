<?php
/**
 * Uninstall cleanup for HandyPay for WooCommerce.
 *
 * Removes the gateway's stored settings. Payment and subscription records live
 * on WooCommerce orders and on the HandyPay platform, so nothing customer-facing
 * is deleted here and subscriptions keep billing at HandyPay.
 *
 * @package Handypay_WooCommerce
 */

// Only run from WordPress's uninstall routine.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The WooCommerce payment gateway stores its config under this option.
delete_option( 'woocommerce_handypay_settings' );
delete_option( 'handypay_wc_version' );
delete_option( 'handypay_wc_orders_to_check' );
delete_option( 'handypay_wc_order_check' );

// Multisite: clean each site too.
if ( is_multisite() ) {
	global $wpdb;
	// One-time uninstall cleanup across the network; no caching needed, table name from $wpdb->blogs.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name derived from $wpdb->blogs, not user input.
	$handypay_wc_blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( (array) $handypay_wc_blog_ids as $blog_id ) {
		switch_to_blog( (int) $blog_id );
		delete_option( 'woocommerce_handypay_settings' );
		delete_option( 'handypay_wc_version' );
		delete_option( 'handypay_wc_orders_to_check' );
		delete_option( 'handypay_wc_order_check' );
		restore_current_blog();
	}
}
