<?php
/**
 * Paymenting gateway API client.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calls the gateway's v1 endpoints.
 */
class CryptoGate_API {

	/**
	 * Gateway base URL, without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Site API key (pk_...).
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Constructor.
	 *
	 * @param string $base_url Gateway URL.
	 * @param string $api_key  API key.
	 */
	public function __construct( $base_url, $api_key ) {
		$this->base_url = untrailingslashit( trim( (string) $base_url ) );
		$this->api_key  = trim( (string) $api_key );
	}

	/**
	 * Creates a payment. The gateway returns the existing open payment instead
	 * of a new one when the same order_id, amount and currency are sent again.
	 *
	 * @param array $payload Request body.
	 * @return array|WP_Error
	 */
	public function create_payment( array $payload ) {
		$result = $this->request( 'POST', '/api/v1/payments', $payload );

		// The payment page language may be switched off on the gateway: try again without it.
		if ( is_wp_error( $result ) && isset( $payload['lang'] ) && 'VALIDATION_ERROR' === $result->get_error_code() ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['validation']['lang'] ) ) {
				unset( $payload['lang'] );
				$result = $this->request( 'POST', '/api/v1/payments', $payload );
			}
		}

		return $result;
	}

	/**
	 * Full details of a payment.
	 *
	 * @param string $uuid Payment id.
	 * @return array|WP_Error
	 */
	public function get_payment( $uuid ) {
		return $this->request( 'GET', '/api/v1/payments/' . rawurlencode( $uuid ) );
	}

	/**
	 * Active currencies (public endpoint).
	 *
	 * @return array|WP_Error
	 */
	public function get_currencies() {
		return $this->request( 'GET', '/api/v1/currencies', null, false );
	}

	/**
	 * Fiat currencies the gateway accepts (public endpoint).
	 *
	 * @return array|WP_Error
	 */
	public function get_fiat_currencies() {
		return $this->request( 'GET', '/api/v1/fiat-currencies', null, false );
	}

	/**
	 * Checks the connection and the key.
	 *
	 * @return array|WP_Error
	 */
	public function ping() {
		return $this->request( 'GET', '/api/v1/ping' );
	}

	/**
	 * Sends a request and unwraps the gateway's standard response.
	 *
	 * @param string     $method    HTTP method.
	 * @param string     $path      Path.
	 * @param array|null $body      Body for write requests.
	 * @param bool       $with_auth Whether to send the key header.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null, $with_auth = true ) {
		if ( '' === $this->base_url ) {
			return new WP_Error( 'cryptogate_no_url', __( 'The gateway URL is not set.', 'paymenting-crypto-payments' ) );
		}

		if ( $with_auth && '' === $this->api_key ) {
			return new WP_Error( 'cryptogate_no_key', __( 'The API key is not set.', 'paymenting-crypto-payments' ) );
		}

		$headers = array(
			'Accept'       => 'application/json',
			'Content-Type' => 'application/json',
		);

		if ( $with_auth ) {
			$headers['X-API-Key'] = $this->api_key;
		}

		$args = array(
			'method'     => $method,
			'timeout'    => 30,
			'headers'    => $headers,
			'user-agent' => 'Paymenting-WooCommerce/' . CRYPTOGATE_WC_VERSION,
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$url = $this->base_url . $path;

		CryptoGate_Logger::log( "{$method} {$url}" );

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			CryptoGate_Logger::log( 'Network error: ' . $response->get_error_message(), 'error' );
			return new WP_Error( 'cryptogate_network', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$parsed = json_decode( $raw, true );

		if ( ! is_array( $parsed ) ) {
			CryptoGate_Logger::log( "Unreadable response ({$status}): " . substr( (string) $raw, 0, 500 ), 'error' );

			return new WP_Error(
				'cryptogate_bad_response',
				/* translators: %d: HTTP status code */
				sprintf( __( 'The gateway response could not be read (HTTP %d).', 'paymenting-crypto-payments' ), $status )
			);
		}

		// Maintenance mode — show the gateway's own message.
		if ( 503 === $status || ( isset( $parsed['error']['code'] ) && 'MAINTENANCE' === $parsed['error']['code'] ) ) {
			$notice = isset( $parsed['error']['message'] )
				? $parsed['error']['message']
				: __( 'The payment gateway is temporarily unavailable.', 'paymenting-crypto-payments' );

			if ( ! empty( $parsed['maintenance']['until'] ) ) {
				$notice .= ' ' . sprintf(
					/* translators: %s: estimated return time */
					__( '(expected back: %s)', 'paymenting-crypto-payments' ),
					$parsed['maintenance']['until']
				);
			}

			CryptoGate_Logger::log( 'Gateway is in maintenance: ' . $notice, 'warning' );

			return new WP_Error( 'cryptogate_maintenance', $notice );
		}

		if ( $status >= 400 || empty( $parsed['success'] ) ) {
			$message = isset( $parsed['error']['message'] )
				? $parsed['error']['message']
				: __( 'Unknown error from the gateway.', 'paymenting-crypto-payments' );

			// Validation errors carry per-field details that help debugging.
			if ( ! empty( $parsed['validation'] ) && is_array( $parsed['validation'] ) ) {
				$details = array();
				foreach ( $parsed['validation'] as $field => $errors ) {
					$details[] = $field . ': ' . implode( ' ', (array) $errors );
				}
				$message .= ' (' . implode( ' | ', $details ) . ')';
			}

			CryptoGate_Logger::log( "Gateway error ({$status}): {$message}", 'error' );

			$code = isset( $parsed['error']['code'] ) ? (string) $parsed['error']['code'] : 'cryptogate_error';

			return new WP_Error(
				$code,
				$message,
				array(
					'status'     => $status,
					'validation' => isset( $parsed['validation'] ) ? $parsed['validation'] : null,
				)
			);
		}

		return isset( $parsed['data'] ) && is_array( $parsed['data'] ) ? $parsed['data'] : array();
	}
}
