<?php
/**
 * "UAPAY" box on the order screen: logo and the payment details saved for fiscal receipts.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The details live in hidden meta (_mrkv_uapay_*), which WordPress leaves out of "Custom fields".
 */
class MRKV_UAPAY_ORDER_BOX {

	/**
	 * Rows shown, in order: meta key => label.
	 *
	 * @return array<string,string>
	 */
	public static function rows() {
		return array(
			MRKV_UAPAY_GATEWAY::META_CARD_MASK      => __( 'Card', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_PAYMENT_SYSTEM => __( 'Payment system', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_APPROVAL_CODE  => __( 'Approval code', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_RRN            => 'RRN',
			MRKV_UAPAY_GATEWAY::META_MERCHANT_ID    => __( 'Merchant ID', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_TERMINAL_ID    => __( 'Terminal ID', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_COMMISSION     => __( 'Commission', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_PAYMENT_ID     => __( 'Payment ID', 'morkva-payment-gateway-for-uapay' ),
			MRKV_UAPAY_GATEWAY::META_PAID_INVOICE   => __( 'Invoice ID', 'morkva-payment-gateway-for-uapay' ),
		);
	}

	/**
	 * Prints the box.
	 *
	 * @param WP_Post|WC_Order $object Order or its post.
	 */
	public static function render( $object ) {
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object->ID );
		if ( ! $order ) {
			return;
		}

		echo '<p><img src="' . esc_url( MRKV_UAPAY_URL . 'assets/images/uapay-light-bg.svg' ) . '" alt="UAPAY" width="48" style="height:auto;" /></p>';

		$rows = array();
		foreach ( self::rows() as $key => $label ) {
			$value = (string) $order->get_meta( $key );
			if ( '' === $value ) {
				continue;
			}
			if ( MRKV_UAPAY_GATEWAY::META_COMMISSION === $key ) {
				$value = number_format( (int) $value / 100, 2, '.', '' ) . ' ' . $order->get_currency();
			}
			$rows[ $label ] = $value;
		}

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Payment details appear here once UAPAY confirms the payment.', 'morkva-payment-gateway-for-uapay' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="border:0;"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th style="padding:4px 6px;">' . esc_html( $label ) . '</th><td style="padding:4px 6px;word-break:break-all;">' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$receipt = (string) $order->get_meta( MRKV_UAPAY_GATEWAY::META_RECEIPT_URL );
		if ( '' === $receipt ) {
			return;
		}

		echo '<p><a href="' . esc_url( $receipt ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'UAPAY receipt (PDF)', 'morkva-payment-gateway-for-uapay' ) . '</a></p>';
	}
}
