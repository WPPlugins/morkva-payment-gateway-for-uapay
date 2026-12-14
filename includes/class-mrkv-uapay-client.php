<?php
/**
 * UAPAY API client.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every call is a POST of {params, data, iat} plus the same body signed as "token" (JWT HS256).
 * Each operation needs a fresh session id from sessions/create.
 *
 * Docs: .claude/vendor-docs/uapay/ (repo root), "Швидкий старт" and "Acquiring".
 */
class MRKV_UAPAY_CLIENT {

	const PROD_URL    = 'https://api.uapay.ua/api/';
	const SANDBOX_URL = 'https://api.demo.uapay.ua/api/';

	/**
	 * Shop id from the UAPAY account.
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * Secret key.
	 *
	 * @var string
	 */
	private $secret;

	/**
	 * Use the sandbox host.
	 *
	 * @var bool
	 */
	private $sandbox;

	/**
	 * Constructor.
	 *
	 * @param string $client_id Shop id.
	 * @param string $secret    Secret key.
	 * @param bool   $sandbox   Sandbox mode.
	 */
	public function __construct( $client_id, $secret, $sandbox ) {
		$this->client_id = trim( (string) $client_id );
		$this->secret    = trim( (string) $secret );
		$this->sandbox   = (bool) $sandbox;
	}

	/**
	 * New session id.
	 *
	 * @return string|WP_Error
	 */
	public function create_session() {
		$result = $this->request( 'sessions/create', array( 'clientId' => $this->client_id ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// The session id comes either at the top level or under data, depending on the doc page.
		$id = $result['id'] ?? ( $result['data']['id'] ?? '' );

		return '' !== (string) $id ? (string) $id : new WP_Error( 'mrkv_uapay_no_session', __( 'UAPAY did not return a session id.', 'morkva-payment-gateway-for-uapay' ) );
	}

	/**
	 * Runs a method that needs a session: creates one and puts it into params.
	 *
	 * @param string $method API method, e.g. 'invoicer/invoices/create'.
	 * @param array  $params Params besides sessionId.
	 * @param array  $data   Data.
	 * @return array|WP_Error The "data" object of the response.
	 */
	public function call( $method, array $params = array(), array $data = array() ) {
		$session = $this->create_session();

		if ( is_wp_error( $session ) ) {
			return $session;
		}

		$result = $this->request( $method, array( 'sessionId' => $session ) + $params, $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
	}

	/**
	 * Signed POST.
	 *
	 * @param string $method API method.
	 * @param array  $params Params.
	 * @param array  $data   Data.
	 * @return array|WP_Error Decoded response with status 1.
	 */
	public function request( $method, array $params = array(), array $data = array() ) {
		if ( '' === $this->client_id || '' === $this->secret ) {
			return new WP_Error( 'mrkv_uapay_no_keys', __( 'Enter the UAPAY client ID and secret key in the payment method settings.', 'morkva-payment-gateway-for-uapay' ) );
		}

		$body = array( 'params' => (object) $params );
		if ( ! empty( $data ) ) {
			$body['data'] = $data;
		}
		$body['iat']   = time();
		$body['token'] = MRKV_UAPAY_JWT::encode( $body, $this->secret );

		$response = wp_remote_post(
			( $this->sandbox ? self::SANDBOX_URL : self::PROD_URL ) . $method,
			array(
				'timeout' => 20,
				'headers' => self::headers(),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'mrkv_uapay_http', $response->get_error_message() );
		}

		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'mrkv_uapay_bad_response',
				/* translators: 1: HTTP status code, 2: start of the response body. */
				sprintf( __( 'Unexpected UAPAY response (HTTP %1$s): %2$s', 'morkva-payment-gateway-for-uapay' ), wp_remote_retrieve_response_code( $response ), substr( $raw, 0, 300 ) )
			);
		}

		if ( 1 !== (int) ( $decoded['status'] ?? 0 ) || isset( $decoded['error'] ) ) {
			return $this->error( $method, $decoded['error'] ?? array() );
		}

		// Live API answers {"status": 1, "data": {"token": "<JWT>"}}: the data is the token payload.
		// Trust it only with a valid signature. Plain "data" (as in the doc examples) is taken as is.
		if ( isset( $decoded['data']['token'] ) && is_string( $decoded['data']['token'] ) ) {
			$payload = MRKV_UAPAY_JWT::decode( $decoded['data']['token'], $this->secret );
			if ( null === $payload ) {
				return new WP_Error( 'mrkv_uapay_bad_signature', $method . ': ' . __( 'UAPAY response signature does not match the secret key.', 'morkva-payment-gateway-for-uapay' ) . ' ' . $this->context() );
			}
			$decoded['data'] = $payload;
		}

		return $decoded;
	}

	/**
	 * Request headers. UAPAY documents no integrator header; X-Client and User-Agent name the plugin
	 * in their logs and are ignored otherwise.
	 *
	 * @return array
	 */
	public static function headers() {
		global $wp_version;

		return array(
			'Content-Type' => 'application/json',
			'X-Client'     => 'morkva',
			'User-Agent'   => sprintf(
				'morkva-payment-gateway-for-uapay/%s (WordPress/%s; WooCommerce/%s)',
				defined( 'MRKV_UAPAY_VERSION' ) ? MRKV_UAPAY_VERSION : '',
				isset( $wp_version ) ? $wp_version : '',
				defined( 'WC_VERSION' ) ? WC_VERSION : ''
			),
		);
	}

	/**
	 * Mode and the last characters of the key, to tell a wrong key or mode apart in logs. Never the key itself.
	 *
	 * @return string
	 */
	public function context() {
		return sprintf( '(%s, key ••••%s)', $this->sandbox ? 'sandbox' : 'live', substr( $this->secret, -4 ) );
	}

	/**
	 * WP_Error from an UAPAY error object, prefixed with the method that failed.
	 *
	 * @param string      $method API method.
	 * @param array|mixed $error  {code, message}.
	 * @return WP_Error
	 */
	private function error( $method, $error ) {
		$code    = is_array( $error ) && ! empty( $error['code'] ) ? (string) $error['code'] : 'UNKNOWN_ERROR';
		$message = is_array( $error ) && ! empty( $error['message'] ) ? (string) $error['message'] : $code;

		if ( 'TIMELIMIT_ERROR' === $code ) {
			$message = __( 'UAPAY rejected the request because the server clock is off by more than 20 seconds. Ask your hosting provider to sync the server time (NTP).', 'morkva-payment-gateway-for-uapay' );
		} elseif ( false !== stripos( $message, 'signature' ) ) {
			$message .= ' — ' . __( 'check that the secret key belongs to this client ID and to the selected mode (test or live).', 'morkva-payment-gateway-for-uapay' );
		}

		return new WP_Error(
			'mrkv_uapay_' . strtolower( $code ),
			$method . ': ' . $message . ' ' . $this->context(),
			array(
				'uapay_code' => $code,
				'method'     => $method,
			)
		);
	}
}
