<?php
/**
 * Removes the gateway settings. Order meta (invoice and payment ids) stays: it belongs to the orders.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_mrkv_uapay_settings' );
