<?php
/**
 * UAPAY payment gateway.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-mrkv-uapay-sidebar.php';

/**
 * Creates an UAPAY invoice for the order and sends the buyer to its payment page,
 * either by redirect or inside a frame on the order-pay page. Status comes from the
 * callback (MRKV_UAPAY_CALLBACK) and is always re-checked through invoices/show.
 */
class MRKV_UAPAY_GATEWAY extends WC_Payment_Gateway {

	/** Order meta: every invoice created for the order (a paid one may not be the latest). */
	const META_INVOICES = '_mrkv_uapay_invoices';

	/** Order meta: payment page of the latest invoice, for the frame. */
	const META_PAGE_URL = '_mrkv_uapay_page_url';

	/** Order meta: invoice that was paid; the payment id is the order transaction id. */
	const META_PAID_INVOICE = '_mrkv_uapay_paid_invoice';

	/**
	 * Order meta with the payment details a fiscal receipt needs (filled when the payment completes).
	 * Checkbox maps them: card_mask, payment_system, auth_code (approval code), rrn,
	 * acquirer_and_seller (merchant id), terminal, commission (kopecks).
	 */
	const META_PAYMENT_ID     = '_mrkv_uapay_payment_id';
	const META_CARD_MASK      = '_mrkv_uapay_card_mask';
	const META_PAYMENT_SYSTEM = '_mrkv_uapay_payment_system';
	const META_APPROVAL_CODE  = '_mrkv_uapay_approval_code';
	const META_RRN            = '_mrkv_uapay_rrn';
	const META_MERCHANT_ID    = '_mrkv_uapay_merchant_id';
	const META_TERMINAL_ID    = '_mrkv_uapay_terminal_id';
	const META_COMMISSION     = '_mrkv_uapay_commission';
	const META_AMOUNT         = '_mrkv_uapay_amount';
	const META_BANK_TRANS_ID  = '_mrkv_uapay_bank_transaction_id';
	const META_RECEIPT_ID     = '_mrkv_uapay_receipt_id';
	const META_RECEIPT_URL    = '_mrkv_uapay_receipt_url';
	const META_PAID_AT        = '_mrkv_uapay_paid_at';
	const META_HOLD_DATE      = '_mrkv_uapay_hold_date';

	const LOG_SOURCE = 'morkva-uapay-gateway';

	/**
	 * Sets up the gateway.
	 */
	public function __construct() {
		$this->id                 = MRKV_UAPAY_GATEWAY_ID;
		$this->has_fields         = false;
		$this->method_title       = __( 'morkva Payment Gateway for UAPAY', 'morkva-payment-gateway-for-uapay' );
		$this->method_description = __( 'Card, Apple Pay and Google Pay payments through UAPAY internet acquiring.', 'morkva-payment-gateway-for-uapay' );
		$this->supports           = array( 'products', 'refunds' );
		// Icon in the WooCommerce payments list (admin); the checkout logo comes from get_icon().
		$this->icon = MRKV_UAPAY_URL . 'assets/images/uapay-light-bg.svg';

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		// woocommerce_receipt_* is hooked once in the main file: a second instance (e.g. Checkout
		// Blocks) would print the payment frame twice.
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'morkva-payment-gateway-for-uapay' ),
				'label'   => __( 'Enable UAPAY payments', 'morkva-payment-gateway-for-uapay' ),
				'type'    => 'checkbox',
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'text',
				'description' => __( 'Payment method name the buyer sees at checkout.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => __( 'Card, Apple Pay, Google Pay', 'morkva-payment-gateway-for-uapay' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the payment method at checkout.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => __( 'Pay securely by card, Apple Pay or Google Pay via UAPAY.', 'morkva-payment-gateway-for-uapay' ),
				'desc_tip'    => true,
			),
			'page_lang'   => array(
				'title'       => __( 'Payment page language', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'select',
				'options'     => array(
					'auto' => __( 'Auto (site language)', 'morkva-payment-gateway-for-uapay' ),
					'uk'   => __( 'Ukrainian', 'morkva-payment-gateway-for-uapay' ),
					'en'   => __( 'English', 'morkva-payment-gateway-for-uapay' ),
				),
				'description' => __( 'Auto: Ukrainian for a Ukrainian site (or the Ukrainian version of a multilingual site), English for any other language.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => 'auto',
				'desc_tip'    => true,
			),
			'logo'        => array(
				'title'       => __( 'Logo at checkout', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'select',
				'options'     => array(
					''      => __( 'No logo', 'morkva-payment-gateway-for-uapay' ),
					'light' => __( 'For a light background (red)', 'morkva-payment-gateway-for-uapay' ),
					'dark'  => __( 'For a dark background (white)', 'morkva-payment-gateway-for-uapay' ),
				),
				'description' => __( 'Shown next to the payment method name.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => 'light',
				'desc_tip'    => true,
			),
			'logo_width'  => array(
				'title'             => __( 'Logo width, px', 'morkva-payment-gateway-for-uapay' ),
				'type'              => 'number',
				'default'           => '40',
				'custom_attributes' => array(
					'min'  => '16',
					'max'  => '200',
					'step' => '1',
				),
			),
			'client_id'   => array(
				'title'       => __( 'Client ID', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'text',
				'description' => __( 'Shop ID from your UAPAY account.', 'morkva-payment-gateway-for-uapay' ),
				'desc_tip'    => true,
			),
			'secret_key'  => array(
				'title'       => __( 'Secret key', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'mrkv_secret',
				'description' => __( 'Shown in your UAPAY account next to the shop. Leave empty to keep the saved key.', 'morkva-payment-gateway-for-uapay' ),
				'desc_tip'    => true,
			),
			'testmode'    => array(
				'title'       => __( 'Test mode', 'morkva-payment-gateway-for-uapay' ),
				'label'       => __( 'Use the UAPAY sandbox (api.demo.uapay.ua)', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'checkbox',
				'description' => __( 'The sandbox needs keys from a test account at account.demo.uapay.ua. No real money is charged.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => 'no',
			),
			'pay_mode'    => array(
				'title'       => __( 'Payment page', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'select',
				'options'     => array(
					'redirect' => __( 'Redirect to the UAPAY payment page', 'morkva-payment-gateway-for-uapay' ),
					'iframe'   => __( 'Payment form on your site (frame)', 'morkva-payment-gateway-for-uapay' ),
				),
				'description' => __( 'With the frame, the buyer stays on your site: the UAPAY form opens on the order payment page. If the form does not load, the buyer gets a link to open it directly.', 'morkva-payment-gateway-for-uapay' ),
				'default'     => 'redirect',
			),
			'redirect_title' => array(
				'title'       => __( 'Auto redirect to Thank you page', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'title',
				'description' => __( 'After payment, UAPAY can send the buyer back to your Thank you page automatically, without the "Go to the website" button. This feature is OFF by default. To enable it, ask UAPAY support. With auto redirect on, UAPAY does not email the receipt to the customer: sending it becomes the responsibility of your store. The receipt link is saved in the UAPAY box on the order screen.', 'morkva-payment-gateway-for-uapay' ),
			),
			'debug'       => array(
				'title'       => __( 'Debug log', 'morkva-payment-gateway-for-uapay' ),
				'label'       => __( 'Log API requests and callbacks', 'morkva-payment-gateway-for-uapay' ),
				'type'        => 'checkbox',
				/* translators: %s: log source name. */
				'description' => sprintf( __( 'WooCommerce → Status → Logs, source "%s". Errors are always logged. Keys are never logged.', 'morkva-payment-gateway-for-uapay' ), self::LOG_SOURCE ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Secret key field: the saved key never goes into the page, only its last 4 characters.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field definition.
	 * @return string
	 */
	public function generate_mrkv_secret_html( $key, $data ) {
		$saved = (string) $this->get_option( $key );
		$data['type']        = 'password';
		$data['placeholder'] = '' !== $saved ? '••••••••' . substr( $saved, -4 ) : '';
		$data['custom_attributes'] = array( 'autocomplete' => 'new-password' );

		// generate_text_html() prints the current value; hide it for the duration of the call.
		$real                   = $this->settings[ $key ] ?? '';
		$this->settings[ $key ] = '';
		$html                   = $this->generate_text_html( $key, $data );
		$this->settings[ $key ] = $real;

		return $html;
	}

	/**
	 * Empty input keeps the saved key.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_mrkv_secret_field( $key, $value ) {
		$value = trim( (string) $value );
		return '' === $value ? (string) $this->get_option( $key ) : $value;
	}

	/**
	 * Payment page language: 'uk' or 'en'.
	 *
	 * @return string
	 */
	public function page_lang() {
		$lang = (string) $this->get_option( 'page_lang', 'auto' );
		if ( 'uk' === $lang || 'en' === $lang ) {
			return $lang;
		}

		return 0 === strpos( determine_locale(), 'uk' ) ? 'uk' : 'en';
	}

	/**
	 * The UAPAY page is Ukrainian at /i/<id> and English at /en/i/<id>; the API has no language field.
	 *
	 * @param string $url paymentPageUrl from invoices/create.
	 * @return string
	 */
	public function localize_page_url( $url ) {
		if ( 'en' !== $this->page_lang() ) {
			return $url;
		}

		return (string) preg_replace( '#^(https://[^/]+)/i/#', '$1/en/i/', $url );
	}

	/**
	 * Checkout logo URL, or '' when switched off.
	 *
	 * @return string
	 */
	public function logo_url() {
		$variant = (string) $this->get_option( 'logo', 'light' );
		return in_array( $variant, array( 'light', 'dark' ), true ) ? MRKV_UAPAY_URL . 'assets/images/uapay-' . $variant . '-bg.svg' : '';
	}

	/**
	 * Checkout logo width in pixels, 16–200.
	 *
	 * @return int
	 */
	public function logo_width() {
		$width = (int) $this->get_option( 'logo_width', 40 );
		return $width ? max( 16, min( 200, $width ) ) : 40;
	}

	/**
	 * Logo next to the method name on the classic checkout.
	 *
	 * @return string
	 */
	public function get_icon() {
		$url  = $this->logo_url();
		$icon = '' === $url ? '' : sprintf(
			'<img class="mrkv-uapay-logo-checkout" src="%1$s" alt="UAPAY" style="width:%2$dpx;max-width:100%%;height:auto;display:inline-block;vertical-align:middle;" />',
			esc_url( $url ),
			$this->logo_width()
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied as in WC_Payment_Gateway::get_icon() so themes and plugins can still change the icon.
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
	}

	/**
	 * API client with the saved credentials.
	 *
	 * @return MRKV_UAPAY_CLIENT
	 */
	public function client() {
		return new MRKV_UAPAY_CLIENT( $this->get_option( 'client_id' ), $this->get_option( 'secret_key' ), 'yes' === $this->get_option( 'testmode' ) );
	}

	/**
	 * UAPAY charges in hryvnias only and needs both keys.
	 *
	 * @return bool
	 */
	public function is_available() {
		return 'UAH' === get_woocommerce_currency() && $this->has_keys() && parent::is_available();
	}

	/**
	 * Both credentials are saved.
	 *
	 * @return bool
	 */
	public function has_keys() {
		return '' !== trim( (string) $this->get_option( 'client_id' ) ) && '' !== trim( (string) $this->get_option( 'secret_key' ) );
	}

	/**
	 * Whether the frame mode is on.
	 *
	 * @return bool
	 */
	public function is_iframe() {
		return 'iframe' === $this->get_option( 'pay_mode' );
	}

	/**
	 * Creates an invoice and sends the buyer to pay it.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order  = wc_get_order( $order_id );
		$amount = self::to_kopecks( $order->get_total() );

		if ( $amount < 100 ) {
			wc_add_notice( __( 'UAPAY accepts payments from 1 UAH.', 'morkva-payment-gateway-for-uapay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$invoices = $this->get_invoices( $order );
		$params   = array( 'systemType' => 'ECOM' );
		$data     = array_filter(
			array(
				// Unique per attempt: an order paid again after a failure gets a new invoice.
				'externalId'  => $order->get_id() . '-' . ( count( $invoices ) + 1 ),
				'reusability' => false,
				'type'        => 'PAY',
				/* translators: %s: order number. */
				'description' => mb_substr( sprintf( __( 'Payment for order #%s', 'morkva-payment-gateway-for-uapay' ), $order->get_order_number() ), 0, 255 ),
				'amount'      => $amount,
				'redirectUrl' => $this->return_url( $order ),
				'callbackUrl' => WC()->api_request_url( MRKV_UAPAY_CALLBACK::CALLBACK_API ),
				'email'       => $order->get_billing_email(),
				// Partner tag for UAPAY: marks payments made through this plugin. The API expects a JSON string.
				'extraInfo'   => wp_json_encode( array( 'partner' => 'morkva' ) ),
			),
			static function ( $value ) {
				return '' !== $value && null !== $value;
			}
		);

		// Debug log only: the request as sent, without sessionId and the signature (keys are never logged).
		$this->log( 'Order ' . $order->get_id() . ': invoicer/invoices/create request: ' . wp_json_encode( array( 'params' => $params, 'data' => $data ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		$invoice = $this->client()->call( 'invoicer/invoices/create', $params, $data );

		if ( is_wp_error( $invoice ) || empty( $invoice['id'] ) || empty( $invoice['paymentPageUrl'] ) ) {
			$message = is_wp_error( $invoice ) ? $invoice->get_error_message() : __( 'UAPAY did not return a payment page.', 'morkva-payment-gateway-for-uapay' );
			$this->log( 'Order ' . $order->get_id() . ': invoice not created: ' . $message, 'error' );
			$order->add_order_note( __( 'UAPAY invoice was not created:', 'morkva-payment-gateway-for-uapay' ) . ' ' . $message );
			wc_add_notice( __( 'The payment could not be started. Please try again or choose another payment method.', 'morkva-payment-gateway-for-uapay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$invoice['paymentPageUrl'] = $this->localize_page_url( (string) $invoice['paymentPageUrl'] );
		$invoices[]                = (string) $invoice['id'];
		$order->update_meta_data( self::META_INVOICES, $invoices );
		$order->update_meta_data( self::META_PAGE_URL, esc_url_raw( $invoice['paymentPageUrl'] ) );
		$order->save();

		$this->log( 'Order ' . $order->get_id() . ': invoice ' . $invoice['id'] . ' created' );

		if ( ! $this->is_iframe() ) {
			$redirect = $invoice['paymentPageUrl'];
		} elseif ( $this->is_order_pay_request() ) {
			// "Pay" from My account posts a plain form: a real page with the frame.
			$redirect = $order->get_checkout_payment_url( true );
		} else {
			// Checkout (classic AJAX or Store API): a hash, so WooCommerce stays on the page and
			// assets/js/checkout-modal.js opens the form in a modal.
			$redirect = '#mrkv-uapay-pay=' . $order->get_id() . ':' . $order->get_order_key();
		}

		return array(
			'result'   => 'success',
			'redirect' => $redirect,
		);
	}

	/**
	 * Order-pay page in frame mode: the UAPAY form in a frame, plus a direct link as a fallback.
	 *
	 * @param int $order_id Order ID.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		$url   = $order ? (string) $order->get_meta( self::META_PAGE_URL ) : '';

		if ( ! $order || '' === $url ) {
			return;
		}

		if ( $order->is_paid() ) {
			echo '<p><a class="button" href="' . esc_url( $this->get_return_url( $order ) ) . '">' . esc_html__( 'The order is paid. View order details', 'morkva-payment-gateway-for-uapay' ) . '</a></p>';
			return;
		}

		wp_enqueue_style( 'mrkv-uapay-front' );
		wp_enqueue_script( 'mrkv-uapay-frame', MRKV_UAPAY_URL . 'assets/js/pay-frame.js', array(), mrkv_uapay_asset_version( 'assets/js/pay-frame.js' ), true );
		wp_localize_script(
			'mrkv-uapay-frame',
			'MrkvUapayFrame',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'orderId' => $order->get_id(),
				'key'     => $order->get_order_key(),
			)
		);
		?>
		<div class="mrkv-uapay-frame">
			<iframe class="mrkv-uapay-frame__iframe" src="<?php echo esc_url( $url ); ?>" allow="payment" title="<?php esc_attr_e( 'UAPAY payment form', 'morkva-payment-gateway-for-uapay' ); ?>"></iframe>
			<p class="mrkv-uapay-frame__fallback">
				<?php esc_html_e( 'Payment form not showing?', 'morkva-payment-gateway-for-uapay' ); ?>
				<a href="<?php echo esc_url( $url ); ?>" target="_top"><?php esc_html_e( 'Open the payment page', 'morkva-payment-gateway-for-uapay' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * The order-pay form (paying an existing order from My account / the payment link).
	 *
	 * @return bool
	 */
	private function is_order_pay_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the pay form nonce before calling process_payment().
		return isset( $_POST['woocommerce_pay'] ) || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) );
	}

	/**
	 * Full or partial refund of the paid UAPAY payment.
	 *
	 * @param int        $order_id Order ID.
	 * @param float|null $amount   Amount to refund.
	 * @param string     $reason   Reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order      = wc_get_order( $order_id );
		$payment_id = $order ? (string) $order->get_transaction_id() : '';
		$invoice_id = $order ? (string) $order->get_meta( self::META_PAID_INVOICE ) : '';

		if ( '' === $payment_id || '' === $invoice_id ) {
			return new WP_Error( 'mrkv_uapay_refund', __( 'This order has no UAPAY payment to refund.', 'morkva-payment-gateway-for-uapay' ) );
		}

		$kopecks = self::to_kopecks( null === $amount ? $order->get_total() : $amount );
		if ( $kopecks <= 0 ) {
			return new WP_Error( 'mrkv_uapay_refund', __( 'Refund amount must be greater than zero.', 'morkva-payment-gateway-for-uapay' ) );
		}

		$result = $this->client()->call(
			'invoicer/payments/reverse',
			array(
				'paymentId' => $payment_id,
				'invoiceId' => $invoice_id,
			),
			array( 'amount' => $kopecks )
		);

		if ( is_wp_error( $result ) ) {
			$this->log( 'Order ' . $order->get_id() . ': refund failed: ' . $result->get_error_message(), 'error' );
			return $result;
		}

		$order->add_order_note(
			/* translators: %s: refunded amount with currency. */
			sprintf( __( 'UAPAY refund of %s accepted.', 'morkva-payment-gateway-for-uapay' ), number_format( $kopecks / 100, 2, '.', '' ) . ' ' . $order->get_currency() )
			. ( '' !== (string) $reason ? ' ' . __( 'Reason:', 'morkva-payment-gateway-for-uapay' ) . ' ' . $reason : '' )
		);

		return true;
	}

	/**
	 * Settings screen: logo header, callback URL, connection check, morkva sidebar.
	 */
	public function admin_options() {
		$back_link = admin_url( 'admin.php?page=wc-settings&tab=checkout' );
		?>
		<div class="mrkv-uapay-header">
			<h2>
				<small class="wc-admin-breadcrumb"><a href="<?php echo esc_url( $back_link ); ?>" aria-label="<?php esc_attr_e( 'Return to payments', 'morkva-payment-gateway-for-uapay' ); ?>">&#x2934;&#xfe0e;</a></small>
				<?php echo esc_html( $this->get_method_title() ); ?>
			</h2>
			<?php MRKV_UAPAY_SIDEBAR::logo(); ?>
		</div>
		<div class="mrkv-uapay-settings">
			<div class="mrkv-uapay-settings__main">
				<?php echo wp_kses_post( wpautop( $this->get_method_description() ) ); ?>
				<?php $this->admin_notices(); ?>
				<table class="form-table"><?php $this->generate_settings_html(); ?></table>
				<?php $this->callback_box(); ?>
			</div>
			<?php MRKV_UAPAY_SIDEBAR::render(); ?>
		</div>
		<?php
	}

	/**
	 * Warnings for setups where buyers would not see the method.
	 */
	private function admin_notices() {
		if ( 'UAH' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'UAPAY accepts payments in UAH only. The method is hidden at checkout while the store currency is different.', 'morkva-payment-gateway-for-uapay' ) . '</p></div>';
		} elseif ( 'yes' === $this->get_option( 'enabled' ) && ! $this->has_keys() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The method is enabled but buyers do not see it yet: enter the client ID and secret key and save.', 'morkva-payment-gateway-for-uapay' ) . '</p></div>';
		}
	}

	/**
	 * Callback URL to hand to UAPAY and the connection check.
	 */
	private function callback_box() {
		$url = WC()->api_request_url( MRKV_UAPAY_CALLBACK::CALLBACK_API );
		?>
		<h3><?php esc_html_e( 'Callback URL', 'morkva-payment-gateway-for-uapay' ); ?></h3>
		<p>
			<code class="mrkv-uapay-callback-url"><?php echo esc_html( $url ); ?></code>
			<button type="button" class="button mrkv-uapay-copy" data-copy="<?php echo esc_attr( $url ); ?>"><?php esc_html_e( 'Copy', 'morkva-payment-gateway-for-uapay' ); ?></button>
		</p>
		<p class="description"><?php esc_html_e( 'The plugin sends this address with every invoice. For live payments, UAPAY delivers callbacks only to approved addresses: send this URL and your server IP to your UAPAY manager, and tell them if the IP changes. Without callbacks, payments are still confirmed when the buyer returns to the site.', 'morkva-payment-gateway-for-uapay' ); ?></p>
		<p>
			<button type="button" class="button mrkv-uapay-test"><?php esc_html_e( 'Check connection', 'morkva-payment-gateway-for-uapay' ); ?></button>
			<span class="mrkv-uapay-test-result" aria-live="polite"></span>
		</p>
		<p class="description"><?php esc_html_e( 'Uses the saved settings: save first if you changed the keys.', 'morkva-payment-gateway-for-uapay' ); ?></p>
		<?php
	}

	/**
	 * Where UAPAY sends the buyer after paying.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public function return_url( $order ) {
		return add_query_arg(
			array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
				'frame'    => $this->is_iframe() ? 1 : 0,
			),
			WC()->api_request_url( MRKV_UAPAY_CALLBACK::RETURN_API )
		);
	}

	/**
	 * Invoice ids created for the order, oldest first.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public function get_invoices( $order ) {
		$invoices = $order->get_meta( self::META_INVOICES );
		return is_array( $invoices ) ? array_values( array_map( 'strval', $invoices ) ) : array();
	}

	/**
	 * Logs to WooCommerce logs. Info only with the debug option, errors always.
	 *
	 * @param string $message Message (never with keys).
	 * @param string $level   Level.
	 */
	public function log( $message, $level = 'info' ) {
		if ( 'error' !== $level && 'yes' !== $this->get_option( 'debug' ) ) {
			return;
		}

		wc_get_logger()->log( $level, $message, array( 'source' => self::LOG_SOURCE ) );
	}

	/**
	 * Amount in kopecks.
	 *
	 * @param float|string $amount Amount in UAH.
	 * @return int
	 */
	public static function to_kopecks( $amount ) {
		return (int) round( (float) $amount * 100 );
	}
}
