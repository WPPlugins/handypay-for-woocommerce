<?php
/**
 * WooCommerce Blocks (block-based checkout) integration for the HandyPay
 * gateway. Without this the gateway only shows on the classic shortcode
 * checkout; this registers it for the Cart/Checkout blocks too.
 *
 * @package Handypay_WooCommerce
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Handypay_WC_Blocks extends AbstractPaymentMethodType {

	protected $name = 'handypay';

	public function initialize() {
		$this->settings = get_option( 'woocommerce_handypay_settings', array() );
	}

	public function is_active() {
		if ( empty( $this->settings['enabled'] ) || 'yes' !== $this->settings['enabled'] ) {
			return false;
		}
		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			return false;
		}
		$client = new Handypay_Api_Client();
		return $client->is_configured();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'handypay-wc-blocks',
			HANDYPAY_WC_URL . 'assets/js/handypay-wc-blocks.js',
			array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			HANDYPAY_WC_VERSION,
			true
		);
		return array( 'handypay-wc-blocks' );
	}

	public function get_payment_method_data() {
		$title       = $this->settings['title'] ?? __( 'Card / HandyPay', 'handypay-for-woocommerce');
		$description = $this->settings['description'] ?? '';
		if ( handypay_wc_is_test_mode() ) {
			$title       = Handypay_WC_Gateway::test_title( $title );
			$description = trim( Handypay_WC_Gateway::test_description() . ' ' . $description );
		}
		return array(
			'title'       => $title,
			'description' => $description,
			'supports'    => array( 'products' ),
		);
	}
}
