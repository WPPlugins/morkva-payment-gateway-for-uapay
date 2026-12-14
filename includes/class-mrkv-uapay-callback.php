<?php
/**
 * UAPAY callback, return from the payment page, frame status polling and the connection check.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order status is changed only from invoices/show: the callback body only says which invoice to look at.
 */
class MRKV_UAPAY_CALLBACK {

	/** WC API endpoint for callbacks: ?wc-api=mrkv_uapay. */
	const CALLBACK_API = 'mrkv_uapay';

	/** WC API endpoint UAPAY sends the buyer back to: ?wc-api=mrkv_uapay_return. */
	const RETURN_API = 'mrkv_uapay_return';

	/** AJAX action the frame page polls. */
	const STATUS_ACTION = 'mrkv_uapay_status';

	/** AJAX action of the "Check connection" button. */
	const TEST_ACTION = 'mrkv_uapay_test';

	/** Payment statuses (invoices/show → payments[].status). */
	const PAID   = 'FINISHED';
	const FAILED = array( 'CANCELED', 'REJECTED' );

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_api_' . self::CALLBACK_API, array( __CLASS__, 'callback' ) );
		add_action( 'woocommerce_api_' . self::RETURN_API, array( __CLASS__, 'buyer_return' ) );
		// The frame page is shown to guests too; the order key is checked inside.
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'status' ) );
		add_action( 'wp_ajax_nopriv_' . self::STATUS_ACTION, array( __CLASS__, 'status' ) );
		add_action( 'wp_ajax_' . self::TEST_ACTION, array( __CLASS__, 'test_connection' ) );
	}

	/**
	 * Callback endpoint. UAPAY retries until it gets 200 and holds later callbacks of the
	 * payment until then, so anything we cannot act on still gets 200.
	 */
	public static function callback() {
		$gateway = mrkv_uapay_gateway();
		// The raw body is a JSON {"token": "<JWT>"}: process() checks the signature and sanitizes every claim before use.
		$code    = $gateway ? self::process( (string) file_get_contents( 'php://input' ), $gateway ) : 503;

		status_header( $code );
		exit;
	}

	/**
	 * Handles one callback body.
	 *
	 * @param string             $raw     Request body: {"token": "<JWT>"}.
	 * @param MRKV_UAPAY_GATEWAY $gateway Gateway.
	 * @return int HTTP status for UAPAY.
	 */
	public static function process( $raw, $gateway ) {
		$body  = json_decode( $raw, true );
		$token = is_array( $body ) && isset( $body['token'] ) && is_string( $body['token'] ) ? sanitize_text_field( $body['token'] ) : '';
		$data  = MRKV_UAPAY_JWT::decode( $token, (string) $gateway->get_option( 'secret_key' ) );

		if ( null === $data ) {
			$gateway->log( 'Callback rejected: missing or invalid signature', 'error' );
			return 400;
		}

		// The signature proves the sender, not that the values are safe to store.
		$data = self::clean( $data );

		$invoice_id = (string) ( $data['invoiceId'] ?? '' );
		$order_id   = (int) strtok( (string) ( $data['externalId'] ?? '' ), '-' );
		$order      = $order_id ? wc_get_order( $order_id ) : false;

		$gateway->log( 'Callback ' . ( $data['callbackType'] ?? '' ) . ': invoice ' . $invoice_id . ', status ' . ( $data['status'] ?? '' ) );

		if ( ! $order || $order->get_payment_method() !== $gateway->id || ! in_array( $invoice_id, $gateway->get_invoices( $order ), true ) ) {
			$gateway->log( 'Callback for invoice ' . $invoice_id . ' does not match any UAPAY order, ignored' );
			return 200;
		}

		$result = self::sync( $order, $invoice_id, $gateway, $data );

		// API unreachable: let UAPAY retry later.
		return is_wp_error( $result ) ? 500 : 200;
	}

	/**
	 * Reads the invoice from UAPAY and applies its payment status to the order.
	 *
	 * @param WC_Order           $order      Order.
	 * @param string             $invoice_id Invoice of this order.
	 * @param MRKV_UAPAY_GATEWAY $gateway    Gateway.
	 * @param array              $callback   Verified callback claims, only to fill fields invoices/show lacks.
	 * @return array|WP_Error Payments of the invoice (empty: the buyer has not tried to pay).
	 */
	public static function sync( $order, $invoice_id, $gateway, array $callback = array() ) {
		$invoice = $gateway->client()->call( 'invoicer/invoices/show', array( 'id' => $invoice_id ) );

		if ( is_wp_error( $invoice ) ) {
			$gateway->log( 'Order ' . $order->get_id() . ': invoices/show failed: ' . $invoice->get_error_message(), 'error' );
			return $invoice;
		}

		$payments = isset( $invoice['payments'] ) && is_array( $invoice['payments'] ) ? self::clean( $invoice['payments'] ) : array();
		$paid     = null;
		$failed   = null;

		foreach ( $payments as $payment ) {
			$status = (string) ( $payment['status'] ?? '' );
			if ( self::PAID === $status ) {
				$paid = $payment;
			} elseif ( in_array( $status, self::FAILED, true ) ) {
				$failed = $payment;
			}
		}

		if ( ! $paid && ! $failed ) {
			return $payments;
		}

		// The callback and the buyer's return arrive together: one at a time per order, and the one
		// that waited sees what the other applied (fresh order), so nothing is applied twice.
		$locked = MRKV_UAPAY_ORDER_LOCK::acquire( $order->get_id() );

		if ( false === $locked ) {
			$gateway->log( 'Order ' . $order->get_id() . ': invoice ' . $invoice_id . ' not applied, the order is busy in another request for ' . MRKV_UAPAY_ORDER_LOCK::TIMEOUT . ' s', 'warning' );
			// UAPAY repeats a callback until it gets 200; the buyer's return just goes on.
			return new WP_Error( 'mrkv_uapay_order_busy', 'Order is busy' );
		}

		if ( null === $locked ) {
			$gateway->log( 'Order ' . $order->get_id() . ': database has no named locks (GET_LOCK), applying without a lock', 'warning' );
		}

		try {
			$fresh = MRKV_UAPAY_ORDER_LOCK::fresh_order( $order->get_id() );
			$fresh = $fresh ? $fresh : $order;

			if ( $paid ) {
				// Callback fields of the same payment fill the gaps (e.g. terminalId, holdDate); never override.
				if ( ( $callback['paymentId'] ?? '' ) === ( $paid['paymentId'] ?? null ) ) {
					$paid += $callback;
				}
				self::mark_paid( $fresh, $invoice_id, $paid, $gateway );
			} else {
				self::mark_failed( $fresh, $invoice_id, $failed, $gateway );
			}
		} finally {
			MRKV_UAPAY_ORDER_LOCK::release( $order->get_id() );
		}

		return $payments;
	}

	/**
	 * Data from UAPAY (callback claims, invoices/show payments), sanitized before anything reads it:
	 * text through sanitize_text_field(), receipt links through esc_url_raw(), numbers and booleans
	 * kept as they are, nested arrays the same way.
	 *
	 * @param array $data Decoded UAPAY data.
	 * @return array
	 */
	public static function clean( array $data ) {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::clean( $value );
			} elseif ( is_string( $value ) ) {
				$data[ $key ] = in_array( $key, array( 'chequeLink', 'receiptPath' ), true ) ? esc_url_raw( $value ) : sanitize_text_field( $value );
			}
		}

		return $data;
	}

	/**
	 * Completes the order once, after checking the amount.
	 *
	 * @param WC_Order           $order      Order.
	 * @param string             $invoice_id Invoice.
	 * @param array              $payment    Payment from invoices/show.
	 * @param MRKV_UAPAY_GATEWAY $gateway    Gateway.
	 */
	private static function mark_paid( $order, $invoice_id, $payment, $gateway ) {
		$payment_id = (string) ( $payment['paymentId'] ?? ( $payment['id'] ?? '' ) );

		if ( $order->is_paid() ) {
			if ( '' !== $payment_id && $payment_id !== (string) $order->get_transaction_id() && $invoice_id !== (string) $order->get_meta( MRKV_UAPAY_GATEWAY::META_PAID_INVOICE ) ) {
				/* translators: 1: invoice id, 2: payment id. */
				$order->add_order_note( sprintf( __( 'Another UAPAY payment was received for this already paid order (invoice %1$s, payment %2$s). Refund it in the UAPAY account if it is a duplicate.', 'morkva-payment-gateway-for-uapay' ), $invoice_id, $payment_id ) );
				$gateway->log( 'Order ' . $order->get_id() . ': another payment ' . $payment_id . ' (invoice ' . $invoice_id . ') for an already paid order, possible duplicate', 'warning' );
			}
			return;
		}

		$expected = MRKV_UAPAY_GATEWAY::to_kopecks( $order->get_total() );
		$received = (int) ( $payment['amount'] ?? 0 );

		if ( $received !== $expected ) {
			if ( $order->has_status( 'on-hold' ) ) {
				// Already held for review (this mismatch seen by the other request, or by hand).
				$gateway->log( 'Order ' . $order->get_id() . ': amount mismatch ' . $received . ' vs ' . $expected . ', order already on hold' );
				return;
			}
			$order->update_status(
				'on-hold',
				/* translators: 1: amount received in kopecks, 2: order total in kopecks. */
				sprintf( __( 'UAPAY payment amount (%1$d kop.) does not match the order total (%2$d kop.). Check the payment before shipping.', 'morkva-payment-gateway-for-uapay' ), $received, $expected )
			);
			$gateway->log( 'Order ' . $order->get_id() . ': amount mismatch ' . $received . ' vs ' . $expected, 'error' );
			return;
		}

		// The paid invoice is saved before payment_complete(), as the fleet rule asks.
		$order->update_meta_data( MRKV_UAPAY_GATEWAY::META_PAID_INVOICE, $invoice_id );
		self::save_receipt_data( $order, $payment );
		$order->save();
		$order->payment_complete( $payment_id );

		/* translators: %s: payment id. */
		$order->add_order_note( sprintf( __( 'UAPAY payment completed. Payment ID: %s', 'morkva-payment-gateway-for-uapay' ), $payment_id ) );
		$gateway->log( 'Order ' . $order->get_id() . ': paid, invoice ' . $invoice_id . ', payment ' . $payment_id . ', amount ' . $received . ' kop.' );
	}

	/**
	 * Payment details a fiscal receipt needs (Checkbox and other PRRO plugins read them from order meta,
	 * the same way as for morkva LiqPay and Plata by Mono). Empty values are not written.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment from invoices/show (+ callback fields).
	 */
	private static function save_receipt_data( $order, $payment ) {
		$meta = array(
			MRKV_UAPAY_GATEWAY::META_PAYMENT_ID     => $payment['paymentId'] ?? '',
			MRKV_UAPAY_GATEWAY::META_CARD_MASK      => self::card_mask( (string) ( $payment['cardFromMasked'] ?? '' ) ),
			MRKV_UAPAY_GATEWAY::META_PAYMENT_SYSTEM => $payment['cardSchema'] ?? '',
			MRKV_UAPAY_GATEWAY::META_APPROVAL_CODE  => $payment['approvalCode'] ?? '',
			MRKV_UAPAY_GATEWAY::META_RRN            => $payment['rrn'] ?? '',
			MRKV_UAPAY_GATEWAY::META_MERCHANT_ID    => $payment['merchantId'] ?? '',
			MRKV_UAPAY_GATEWAY::META_TERMINAL_ID    => $payment['terminalId'] ?? '',
			MRKV_UAPAY_GATEWAY::META_COMMISSION     => isset( $payment['commission'] ) ? (int) $payment['commission'] : '',
			MRKV_UAPAY_GATEWAY::META_AMOUNT         => isset( $payment['amount'] ) ? (int) $payment['amount'] : '',
			MRKV_UAPAY_GATEWAY::META_BANK_TRANS_ID  => $payment['transactionId'] ?? '',
			MRKV_UAPAY_GATEWAY::META_RECEIPT_ID     => $payment['receiptId'] ?? '',
			MRKV_UAPAY_GATEWAY::META_RECEIPT_URL    => esc_url_raw( (string) ( $payment['chequeLink'] ?? ( $payment['receiptPath'] ?? '' ) ) ),
			MRKV_UAPAY_GATEWAY::META_PAID_AT        => $payment['finishedAt'] ?? ( $payment['paidAt'] ?? ( $payment['payDate'] ?? '' ) ),
			MRKV_UAPAY_GATEWAY::META_HOLD_DATE      => $payment['holdDate'] ?? '',
		);

		foreach ( $meta as $key => $value ) {
			if ( '' !== $value && null !== $value && is_scalar( $value ) ) {
				$order->update_meta_data( $key, $value );
			}
		}

		/**
		 * After the payment details are saved to the order (before payment_complete()).
		 *
		 * @param WC_Order $order   Order.
		 * @param array    $payment Payment data from UAPAY.
		 */
		do_action( 'mrkv_uapay_payment_data_saved', $order, $payment );
	}

	/**
	 * UAPAY masks a card as first 6 + last 4 digits ("5269615505"); receipts expect "526961******5505".
	 * Anything else is kept as is.
	 *
	 * @param string $mask Mask from UAPAY.
	 * @return string
	 */
	public static function card_mask( $mask ) {
		return preg_match( '/^(\d{6})(\d{4})$/', $mask, $m ) ? $m[1] . '******' . $m[2] : $mask;
	}

	/**
	 * Marks a pending order failed, only for its latest invoice: an older failed attempt
	 * says nothing about the one the buyer is paying now.
	 *
	 * @param WC_Order           $order      Order.
	 * @param string             $invoice_id Invoice.
	 * @param array              $payment    Payment from invoices/show.
	 * @param MRKV_UAPAY_GATEWAY $gateway    Gateway.
	 */
	private static function mark_failed( $order, $invoice_id, $payment, $gateway ) {
		$invoices = $gateway->get_invoices( $order );
		$details  = self::failure_details( $payment );

		if ( $order->is_paid() || ! $order->has_status( 'pending' ) || end( $invoices ) !== $invoice_id ) {
			$gateway->log( 'Order ' . $order->get_id() . ': payment of invoice ' . $invoice_id . ' not completed (' . $details . '), order left as ' . $order->get_status() . ( end( $invoices ) !== $invoice_id ? ', not the latest invoice' : '' ) );
			return;
		}

		/* translators: %s: UAPAY payment status. */
		$order->update_status( 'failed', sprintf( __( 'UAPAY payment was not completed (status %s).', 'morkva-payment-gateway-for-uapay' ), (string) ( $payment['status'] ?? '' ) ) );
		$gateway->log( 'Order ' . $order->get_id() . ': payment not completed, invoice ' . $invoice_id . ' (' . $details . '), order failed', 'warning' );
	}

	/**
	 * Why a payment failed, as far as UAPAY says: statuses and, when present, its reason / message.
	 *
	 * @param array $payment Payment from invoices/show (+ callback fields).
	 * @return string
	 */
	private static function failure_details( $payment ) {
		$parts = array( 'status ' . ( $payment['status'] ?? '' ) );

		if ( ! empty( $payment['paymentStatus'] ) ) {
			$parts[] = 'paymentStatus ' . $payment['paymentStatus'];
		}

		foreach ( array( 'reason', 'message', 'errorCode', 'errorMessage' ) as $key ) {
			if ( isset( $payment[ $key ] ) && '' !== $payment[ $key ] ) {
				$value   = is_scalar( $payment[ $key ] ) ? (string) $payment[ $key ] : wp_json_encode( $payment[ $key ] );
				$parts[] = $key . ' ' . mb_substr( $value, 0, 300 );
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Buyer comes back from the payment page (redirectUrl). Leaves the frame if needed.
	 */
	public static function buyer_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key authorizes this redirect, as on WooCommerce's own order-received page.
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$frame    = ! empty( $_GET['frame'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$gateway = mrkv_uapay_gateway();
		$order   = self::authorized_order( $order_id, $key, $gateway );

		if ( ! $order ) {
			self::leave( home_url( '/' ), $frame );
		}

		$payments = self::sync_latest( $order, $gateway );

		// Back without even trying to pay (closed the form, pressed "back to the site"): the order
		// is still unpaid, so take the buyer to the payment page instead of a thank-you page.
		if ( array() === $payments && ! $order->is_paid() && $order->has_status( 'pending' ) ) {
			wc_add_notice( __( 'The order is not paid yet. You can pay it now.', 'morkva-payment-gateway-for-uapay' ), 'notice' );
			self::leave( $order->get_checkout_payment_url(), $frame );
		}

		self::leave( self::destination( $order, $gateway, true ), $frame );
	}

	/**
	 * Frame page polling: is the order settled yet?
	 */
	public static function status() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- authorized by the order key, as
		// WooCommerce's own order-received page. A nonce would break here: the checkout may log a guest
		// in (account creation) between rendering the page and this call, which invalidates it.
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key      = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$gateway  = mrkv_uapay_gateway();
		$order    = self::authorized_order( $order_id, $key, $gateway );

		if ( ! $order ) {
			wp_send_json_error( null, 403 );
		}

		// Callbacks may not reach the site (e.g. sandbox, or the URL is not approved yet):
		// ask UAPAY ourselves, at most every 15 seconds per order.
		if ( ! $order->is_paid() && false === get_transient( 'mrkv_uapay_sync_' . $order->get_id() ) ) {
			set_transient( 'mrkv_uapay_sync_' . $order->get_id(), 1, 15 );
			self::sync_latest( $order, $gateway );
		}

		$done = $order->is_paid() || $order->has_status( 'failed' );

		wp_send_json_success(
			array(
				'done'     => $done,
				'redirect' => $done ? self::destination( $order, $gateway, false ) : '',
				// For the checkout modal: the form to show, and where closing it leads.
				'url'      => $done ? '' : (string) $order->get_meta( MRKV_UAPAY_GATEWAY::META_PAGE_URL ),
				'cancel'   => $order->get_checkout_payment_url(),
			)
		);
	}

	/**
	 * "Check connection" on the settings screen: creates a session with the saved keys.
	 */
	public static function test_connection() {
		check_ajax_referer( self::TEST_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'morkva-payment-gateway-for-uapay' ) ), 403 );
		}

		$gateway = mrkv_uapay_gateway();
		$session = $gateway ? $gateway->client()->create_session() : new WP_Error( 'mrkv_uapay', __( 'The gateway is not loaded.', 'morkva-payment-gateway-for-uapay' ) );

		if ( is_wp_error( $session ) ) {
			wp_send_json_error( array( 'message' => $session->get_error_message() ) );
		}

		$mode = 'yes' === $gateway->get_option( 'testmode' ) ? __( 'sandbox', 'morkva-payment-gateway-for-uapay' ) : __( 'live', 'morkva-payment-gateway-for-uapay' );
		/* translators: %s: sandbox or live. */
		wp_send_json_success( array( 'message' => sprintf( __( 'Connected to UAPAY (%s).', 'morkva-payment-gateway-for-uapay' ), $mode ) ) );
	}

	/**
	 * Order of this gateway whose key matches.
	 *
	 * @param int                     $order_id Order ID.
	 * @param string                  $key      Order key.
	 * @param MRKV_UAPAY_GATEWAY|null $gateway  Gateway.
	 * @return WC_Order|false
	 */
	private static function authorized_order( $order_id, $key, $gateway ) {
		$order = $order_id && $gateway ? wc_get_order( $order_id ) : false;

		if ( ! $order || $order->get_payment_method() !== $gateway->id || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return false;
		}

		return $order;
	}

	/**
	 * Re-checks the latest invoice of an unpaid order.
	 *
	 * @param WC_Order           $order   Order.
	 * @param MRKV_UAPAY_GATEWAY $gateway Gateway.
	 * @return array|WP_Error|null Payments, an API error, or null when there was nothing to check.
	 */
	private static function sync_latest( &$order, $gateway ) {
		$invoices = $gateway->get_invoices( $order );

		if ( $order->is_paid() || ! $invoices ) {
			return null;
		}

		$payments = self::sync( $order, end( $invoices ), $gateway );

		// sync() applies the result to a copy read under the lock; the caller decides where the
		// buyer goes, so it needs that state, also when the other request applied it.
		$fresh = MRKV_UAPAY_ORDER_LOCK::fresh_order( $order->get_id() );
		$order = $fresh ? $fresh : $order;

		return $payments;
	}

	/**
	 * Thank-you page, or back to payment if it failed.
	 *
	 * @param WC_Order           $order   Order.
	 * @param MRKV_UAPAY_GATEWAY $gateway Gateway.
	 * @param bool               $notice  Add a "payment failed" notice.
	 * @return string
	 */
	private static function destination( $order, $gateway, $notice ) {
		if ( $order->has_status( 'failed' ) ) {
			if ( $notice && function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( __( 'The payment was not completed. You can try again.', 'morkva-payment-gateway-for-uapay' ), 'error' );
			}
			return $order->get_checkout_payment_url();
		}

		return $gateway->get_return_url( $order );
	}

	/**
	 * Redirects; from inside the frame, navigates the whole window instead.
	 *
	 * @param string $url   Destination.
	 * @param bool   $frame Called inside the payment frame.
	 */
	private static function leave( $url, $frame ) {
		if ( ! $frame ) {
			wp_safe_redirect( $url );
			exit;
		}

		wp_register_script( 'mrkv-uapay-frame-exit', MRKV_UAPAY_URL . 'assets/js/frame-exit.js', array(), MRKV_UAPAY_VERSION, true );

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title><?php esc_html_e( 'Redirecting…', 'morkva-payment-gateway-for-uapay' ); ?></title></head>
<body>
<p><a id="mrkv-uapay-continue" href="<?php echo esc_url( $url ); ?>" target="_top"><?php esc_html_e( 'Continue', 'morkva-payment-gateway-for-uapay' ); ?></a></p>
		<?php wp_print_scripts( array( 'mrkv-uapay-frame-exit' ) ); ?>
</body></html>
		<?php
		exit;
	}
}
