<?php
/**
 * JSON Web Tokens, HS256 only: UAPAY signs requests, responses and callbacks this way.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal HS256 encoder/decoder, so the plugin ships without a JWT library.
 */
class MRKV_UAPAY_JWT {

	/**
	 * Signs a payload.
	 *
	 * @param array  $payload Claims.
	 * @param string $key     Secret key.
	 * @return string
	 */
	public static function encode( array $payload, $key ) {
		$header = self::b64( (string) wp_json_encode( array( 'alg' => 'HS256', 'typ' => 'JWT' ) ) );
		$body   = self::b64( (string) wp_json_encode( $payload ) );

		return $header . '.' . $body . '.' . self::b64( hash_hmac( 'sha256', $header . '.' . $body, (string) $key, true ) );
	}

	/**
	 * Verifies and decodes a token. Anything but a valid HS256 signature with this key gives null.
	 *
	 * @param string $token Token.
	 * @param string $key   Secret key.
	 * @return array|null Claims.
	 */
	public static function decode( $token, $key ) {
		if ( ! is_string( $token ) || '' === (string) $key ) {
			return null;
		}

		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) ) {
			return null;
		}

		$header = json_decode( self::unb64( $parts[0] ), true );
		if ( ! is_array( $header ) || ! isset( $header['alg'] ) || 'HS256' !== $header['alg'] ) {
			return null;
		}

		$expected = self::b64( hash_hmac( 'sha256', $parts[0] . '.' . $parts[1], (string) $key, true ) );
		if ( ! hash_equals( $expected, $parts[2] ) ) {
			return null;
		}

		$payload = json_decode( self::unb64( $parts[1] ), true );
		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Raw bytes.
	 * @return string
	 */
	private static function b64( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding.
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $data Encoded string.
	 * @return string
	 */
	private static function unb64( $data ) {
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWT decoding.
		return false === $decoded ? '' : $decoded;
	}
}
