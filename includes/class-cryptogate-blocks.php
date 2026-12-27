<?php
/**
 * Cart & Checkout blocks integration.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Makes the gateway selectable in the block-based checkout (default since WooCommerce 8.3).
 */
final class CryptoGate_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method id (same as the gateway id).
	 *
	 * @var string
	 */
	protected $name = 'cryptogate';

	/**
	 * Loads the gateway settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_cryptogate_settings', array() );
	}

	/**
	 * Whether the method can be shown.
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateway = CryptoGate_WC_Gateway::instance();

		return $gateway ? $gateway->is_available() : false;
	}

	/**
	 * Front-end script.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'cryptogate-blocks',
			CRYPTOGATE_WC_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CRYPTOGATE_WC_VERSION,
			true
		);

		return array( 'cryptogate-blocks' );
	}

	/**
	 * Data passed to the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateway = CryptoGate_WC_Gateway::instance();

		return array(
			'title'       => $gateway ? $gateway->get_title() : $this->get_setting( 'title' ),
			'description' => $gateway ? $gateway->get_description() : $this->get_setting( 'description' ),
			'icon'        => $gateway && $gateway->icon ? $gateway->icon : '',
			'supports'    => $gateway ? array_values( array_filter( $gateway->supports, array( $gateway, 'supports' ) ) ) : array( 'products' ),
		);
	}
}
