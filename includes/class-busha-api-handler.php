<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends API requests to Busha.
 */
class Busha_API_Handler {

	/** @var callable|null */
	public static $log;

	/** @var string */
	public static $api_url = '';

	/** @var string */
	public static $public_key = '';

	/**
	 * Log a message through the gateway logger when available.
	 *
	 * @param string $message Log message.
	 * @param string $level   Optional log level.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( is_callable( self::$log ) ) {
			call_user_func( self::$log, $message, $level );
		}
	}

	/**
	 * Set the current Busha API credentials.
	 *
	 * @param string $api_url    Base API URL.
	 * @param string $public_key Busha public key.
	 */
	public static function set_credentials( $api_url, $public_key ) {
		self::$api_url    = untrailingslashit( trim( (string) $api_url ) );
		self::$public_key = trim( (string) $public_key );
	}

	/**
	 * Send a request to Busha.
	 *
	 * @param string $endpoint API endpoint without the base URL.
	 * @param array  $params   Request parameters.
	 * @param string $method   HTTP method.
	 * @return array
	 */
	public static function send_request( $endpoint, $params = array(), $method = 'GET' ) {
		$method   = strtoupper( $method );
		$endpoint = ltrim( (string) $endpoint, '/' );
		$url      = trailingslashit( self::$api_url ) . $endpoint;

		$args = array(
			'method'  => $method,
			'timeout' => 45,
			'headers' => array(
				'X-BU-PUBLIC-KEY' => self::$public_key,
				'Accept'          => 'application/json',
				'Content-Type'    => 'application/json',
			),
		);

		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$args['body'] = wp_json_encode( $params );
		} elseif ( ! empty( $params ) ) {
			$url = add_query_arg( $params, $url );
		}

		self::log(
			sprintf(
				'Busha request: %1$s %2$s | payload: %3$s',
				$method,
				$url,
				wp_json_encode( $params )
			)
		);

		$response = wp_remote_request( esc_url_raw( $url ), $args );

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			self::log( 'Busha request failed: ' . $message, 'error' );

			return array(
				false,
				array(
					'code'    => 'wp_error',
					'message' => $message,
				),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		self::log(
			sprintf(
				'Busha response: %1$s | body: %2$s',
				$code,
				$body
			)
		);

		if ( in_array( $code, array( 200, 201 ), true ) ) {
			return array( true, is_array( $data ) ? $data : array() );
		}

		return array(
			false,
			array(
				'code'    => $code,
				'message' => self::extract_error_message( $data, $code ),
				'body'    => is_array( $data ) ? $data : array(),
			),
		);
	}

	/**
	 * Create a payment request.
	 *
	 * @param array $payload Payment request payload.
	 * @return array
	 */
	public static function create_payment_request( $payload ) {
		return self::send_request( 'v1/payments/requests', $payload, 'POST' );
	}

	/**
	 * Retrieve a payment request by ID.
	 *
	 * @param string $payment_request_id Busha payment request ID.
	 * @return array
	 */
	public static function retrieve_payment_request( $payment_request_id ) {
		return self::send_request( 'v1/payments/requests/' . rawurlencode( $payment_request_id ) );
	}

	/**
	 * Extract a usable error message from the API response.
	 *
	 * @param mixed $data Response body.
	 * @param int   $code HTTP status code.
	 * @return string
	 */
	protected static function extract_error_message( $data, $code ) {
		if ( is_array( $data ) ) {
			if ( ! empty( $data['error']['message'] ) ) {
				return (string) $data['error']['message'];
			}

			if ( ! empty( $data['message'] ) ) {
				return (string) $data['message'];
			}
		}

		switch ( (int) $code ) {
			case 400:
				return __( 'Busha rejected the request. Please review the payment configuration and try again.', 'busha-pay-woocommerce' );
			case 401:
				return __( 'Busha authentication failed. Check your public API key.', 'busha-pay-woocommerce' );
			case 404:
				return __( 'The requested Busha payment could not be found.', 'busha-pay-woocommerce' );
			case 429:
				return __( 'Busha rate limits were exceeded. Please retry shortly.', 'busha-pay-woocommerce' );
			default:
				return sprintf(
					/* translators: %d HTTP status code returned by Busha. */
					__( 'Busha returned an unexpected response (%d).', 'busha-pay-woocommerce' ),
					(int) $code
				);
		}
	}
}
