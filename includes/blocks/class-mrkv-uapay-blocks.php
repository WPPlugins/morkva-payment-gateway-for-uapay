<?php
/**
 * Cart/Checkout Blocks integration.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-gateway.php';

/**
 * Makes the gateway selectable in the Checkout block. Payment itself goes through
 * process_payment() and its redirect, the same as the classic checkout.
 */
final class MRKV_UAPAY_BLOCKS extends AbstractPaymentMethodType {

	/**
	 * Payment method id.
	 *
	 * @var string
	 */
	protected $name = MRKV_UAPAY_GATEWAY_ID;

	/**
	 * Gateway instance.
	 *
	 * @var MRKV_UAPAY_GATEWAY
	 */
	private $gateway;

	/**
	 * Loads settings and the gateway.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . $this->name . '_settings', array() );
		// WooCommerce's own instance: a second one would register the gateway hooks again.
		$this->gateway  = mrkv_uapay_gateway() ?? new MRKV_UAPAY_GATEWAY();
	}

	/**
	 * Same availability rules as the classic checkout.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->gateway->is_available();
	}

	/**
	 * Front-end script.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'mrkv-uapay-blocks',
			MRKV_UAPAY_URL . 'assets/js/blocks.js',
			// The modal script handles the "#mrkv-uapay-pay=…" redirect of the frame mode.
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'mrkv-uapay-modal' ),
			mrkv_uapay_asset_version( 'assets/js/blocks.js' ),
			true
		);

		wp_enqueue_style( 'mrkv-uapay-front' );

		return array( 'mrkv-uapay-blocks' );
	}

	/**
	 * Data the script reads.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->gateway->title,
			'description' => $this->gateway->description,
			'logo'        => $this->gateway->logo_url(),
			'logoWidth'   => $this->gateway->logo_width(),
			'supports'    => array_values( array_filter( $this->gateway->supports, array( $this->gateway, 'supports' ) ) ),
		);
	}
}
