<?php
/**
 * Plugin Name:       morkva Payment Gateway for UAPAY
 * Description:       Card, Apple Pay and Google Pay payments through UAPAY internet acquiring: redirect to the UAPAY payment page or pay in a frame on your site, with refunds from the order screen.
 * Version:           0.2.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            morkva
 * Author URI:        https://morkva.co.ua
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       morkva-payment-gateway-for-uapay
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MRKV_UAPAY_VERSION', '0.2.1' );
define( 'MRKV_UAPAY_FILE', __FILE__ );
define( 'MRKV_UAPAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'MRKV_UAPAY_URL', plugin_dir_url( __FILE__ ) );
define( 'MRKV_UAPAY_GATEWAY_ID', 'mrkv_uapay' );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Cache-busting version of a plugin asset: changes whenever the file does.
 *
 * @param string $relative Path inside the plugin folder, e.g. 'assets/js/pay-frame.js'.
 * @return string
 */
function mrkv_uapay_asset_version( $relative ) {
	$mtime = file_exists( MRKV_UAPAY_DIR . $relative ) ? filemtime( MRKV_UAPAY_DIR . $relative ) : false;
	return $mtime ? MRKV_UAPAY_VERSION . '.' . $mtime : MRKV_UAPAY_VERSION;
}

add_action( 'plugins_loaded', 'mrkv_uapay_init' );
add_action( 'woocommerce_blocks_payment_method_type_registration', 'mrkv_uapay_register_blocks' );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'mrkv_uapay_action_links' );

/**
 * Hooks the gateway in once WooCommerce is loaded.
 */
function mrkv_uapay_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-jwt.php';
	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-client.php';
	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-order-lock.php';
	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-callback.php';

	add_filter( 'woocommerce_payment_gateways', 'mrkv_uapay_add_gateway' );
	add_action( 'admin_enqueue_scripts', 'mrkv_uapay_admin_assets' );
	add_action( 'woocommerce_receipt_' . MRKV_UAPAY_GATEWAY_ID, 'mrkv_uapay_receipt_page' );
	add_action( 'wp_enqueue_scripts', 'mrkv_uapay_checkout_assets' );
	add_action( 'add_meta_boxes', 'mrkv_uapay_add_order_box', 10, 2 );
	add_action( 'woocommerce_admin_order_data_header_right', 'mrkv_uapay_order_header_logo' );

	MRKV_UAPAY_CALLBACK::register();
}

/**
 * Adds the gateway class to WooCommerce.
 *
 * @param array $methods Gateway class names.
 * @return array
 */
function mrkv_uapay_add_gateway( $methods ) {
	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-gateway.php';
	$methods[] = 'MRKV_UAPAY_GATEWAY';
	return $methods;
}

/**
 * The gateway instance WooCommerce holds, so settings and hooks are shared.
 *
 * @return MRKV_UAPAY_GATEWAY|null
 */
function mrkv_uapay_gateway() {
	if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
		return null;
	}

	$gateways = WC()->payment_gateways()->payment_gateways();
	return isset( $gateways[ MRKV_UAPAY_GATEWAY_ID ] ) ? $gateways[ MRKV_UAPAY_GATEWAY_ID ] : null;
}

/**
 * Checkout modal script (frame mode). Registered on every page, so the Checkout block can depend on it;
 * enqueued on the classic checkout.
 */
function mrkv_uapay_checkout_assets() {
	wp_register_style( 'mrkv-uapay-front', MRKV_UAPAY_URL . 'assets/css/front.css', array(), mrkv_uapay_asset_version( 'assets/css/front.css' ) );
	wp_register_script( 'mrkv-uapay-modal', MRKV_UAPAY_URL . 'assets/js/checkout-modal.js', array(), mrkv_uapay_asset_version( 'assets/js/checkout-modal.js' ), true );
	wp_localize_script(
		'mrkv-uapay-modal',
		'MrkvUapayModal',
		array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'title'        => __( 'UAPAY payment form', 'morkva-payment-gateway-for-uapay' ),
			'close'        => __( 'Close', 'morkva-payment-gateway-for-uapay' ),
			'fallback'     => __( 'Payment form not showing?', 'morkva-payment-gateway-for-uapay' ),
			'fallbackLink' => __( 'Open the payment page', 'morkva-payment-gateway-for-uapay' ),
		)
	);

	$gateway = mrkv_uapay_gateway();
	if ( $gateway && $gateway->is_iframe() && function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url() ) {
		wp_enqueue_style( 'mrkv-uapay-front' );
		wp_enqueue_script( 'mrkv-uapay-modal' );
	}
}

/**
 * "UAPAY" box on the order screen (classic and HPOS) for orders paid with this gateway.
 *
 * @param string           $screen_id Screen.
 * @param WP_Post|WC_Order $object    Order or its post.
 */
function mrkv_uapay_add_order_box( $screen_id, $object = null ) {
	$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	if ( $screen_id !== $order_screen && 'shop_order' !== $screen_id ) {
		return;
	}

	$order = $object instanceof WC_Order ? $object : ( $object ? wc_get_order( $object->ID ) : null );
	if ( ! $order || MRKV_UAPAY_GATEWAY_ID !== $order->get_payment_method() ) {
		return;
	}

	require_once MRKV_UAPAY_DIR . 'includes/class-mrkv-uapay-order-box.php';
	add_meta_box( 'mrkv-uapay-payment', 'UAPAY', array( 'MRKV_UAPAY_ORDER_BOX', 'render' ), $screen_id, 'side', 'high' );
}

/**
 * UAPAY logo at the right of the order screen header (WooCommerce 9.9+), for orders of this gateway.
 *
 * @param WC_Order $order Order.
 */
function mrkv_uapay_order_header_logo( $order ) {
	if ( ! $order instanceof WC_Order || MRKV_UAPAY_GATEWAY_ID !== $order->get_payment_method() ) {
		return;
	}

	printf(
		'<img class="mrkv-uapay-order-logo" src="%1$s" alt="UAPAY" title="%2$s" style="display:block;height:28px;width:auto;margin-left:auto;" />',
		esc_url( MRKV_UAPAY_URL . 'assets/images/uapay-light-bg.svg' ),
		esc_attr( $order->get_payment_method_title() )
	);
}

/**
 * Order-pay page of the gateway (frame mode).
 *
 * @param int $order_id Order ID.
 */
function mrkv_uapay_receipt_page( $order_id ) {
	$gateway = mrkv_uapay_gateway();
	if ( $gateway ) {
		$gateway->receipt_page( $order_id );
	}
}

/**
 * Registers the Cart/Checkout Blocks integration.
 *
 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
 */
function mrkv_uapay_register_blocks( $registry ) {
	require_once MRKV_UAPAY_DIR . 'includes/blocks/class-mrkv-uapay-blocks.php';
	$registry->register( new MRKV_UAPAY_BLOCKS() );
}

/**
 * Settings page assets, only on this gateway's section.
 */
function mrkv_uapay_admin_assets() {
	$section = filter_input( INPUT_GET, 'section', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

	if ( MRKV_UAPAY_GATEWAY_ID !== $section ) {
		return;
	}

	wp_enqueue_style( 'mrkv-uapay-admin', MRKV_UAPAY_URL . 'assets/css/admin.css', array(), mrkv_uapay_asset_version( 'assets/css/admin.css' ) );
	wp_enqueue_script( 'mrkv-uapay-admin', MRKV_UAPAY_URL . 'assets/js/admin.js', array(), mrkv_uapay_asset_version( 'assets/js/admin.js' ), true );
	wp_localize_script(
		'mrkv-uapay-admin',
		'MrkvUapayAdmin',
		array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'mrkv_uapay_test' ),
			'checking' => __( 'Checking…', 'morkva-payment-gateway-for-uapay' ),
			'copied'   => __( 'Copied', 'morkva-payment-gateway-for-uapay' ),
			'logos'    => array(
				'light' => MRKV_UAPAY_URL . 'assets/images/uapay-light-bg.svg',
				'dark'  => MRKV_UAPAY_URL . 'assets/images/uapay-dark-bg.svg',
			),
		)
	);
}

/**
 * "Settings" link on the Plugins screen.
 *
 * @param array $links Action links.
 * @return array
 */
function mrkv_uapay_action_links( $links ) {
	$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . MRKV_UAPAY_GATEWAY_ID );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'morkva-payment-gateway-for-uapay' ) . '</a>' );
	return $links;
}
