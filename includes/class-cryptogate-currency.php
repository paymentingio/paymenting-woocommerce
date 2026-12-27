<?php
/**
 * Store currency → gateway currency.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps WooCommerce currency codes to the fiat codes the gateway prices in.
 *
 * The list of accepted currencies comes from the gateway (GET /api/v1/fiat-currencies,
 * managed by the gateway admin) and is cached for six hours; the built-in list is used
 * only until the gateway answers.
 */
class CryptoGate_Currency {

	/**
	 * Built-in list (code => decimals), used when the gateway cannot be reached.
	 */
	const FALLBACK = array(
		'USD'  => 2,
		'EUR'  => 2,
		'GBP'  => 2,
		'IRR'  => 0,
		'IRT'  => 0,
		'AED'  => 2,
		'TRY'  => 2,
		'CAD'  => 2,
		'AUD'  => 2,
		'JPY'  => 0,
		'CNY'  => 2,
		'CHF'  => 2,
		'USDT' => 2,
	);

	/**
	 * Kept for code written against 2.0.
	 */
	const GATEWAY_CODES = array( 'USD', 'EUR', 'GBP', 'IRR', 'IRT', 'AED', 'TRY', 'CAD', 'AUD', 'JPY', 'CNY', 'CHF', 'USDT' );

	/**
	 * Store codes that are multiples of a gateway code (Persian WooCommerce
	 * plugins add "thousand toman" and "thousand rial").
	 */
	const ALIASES = array(
		'IRHT' => array( 'IRT', 1000 ),
		'IRHR' => array( 'IRR', 1000 ),
	);

	/**
	 * Transient holding the gateway's list.
	 */
	const CACHE_KEY = 'cryptogate_fiat_currencies';

	/**
	 * Accepted gateway currencies: code => decimals.
	 *
	 * @param bool $fresh Ignore the cache (settings screen).
	 * @return array
	 */
	public static function gateway_currencies( $fresh = false ) {
		// Nothing is requested from the gateway until the merchant has entered the API keys.
		if ( ! self::has_keys() ) {
			return apply_filters( 'cryptogate_wc_gateway_currency_list', self::FALLBACK );
		}

		$cached = $fresh ? false : get_transient( self::CACHE_KEY );

		if ( is_array( $cached ) && $cached ) {
			return apply_filters( 'cryptogate_wc_gateway_currency_list', $cached );
		}

		$list = self::fetch();

		if ( $list ) {
			set_transient( self::CACHE_KEY, $list, 6 * HOUR_IN_SECONDS );
		} else {
			// Gateway unreachable: built-in list for an hour, then try again.
			$list = self::FALLBACK;
			set_transient( self::CACHE_KEY, $list, HOUR_IN_SECONDS );
		}

		return apply_filters( 'cryptogate_wc_gateway_currency_list', $list );
	}

	/**
	 * Whether the merchant has entered both API keys in the gateway settings.
	 *
	 * @return bool
	 */
	public static function has_keys() {
		$settings = get_option( 'woocommerce_cryptogate_settings', array() );

		return is_array( $settings )
			&& ! empty( $settings['api_key'] ) && '' !== trim( (string) $settings['api_key'] )
			&& ! empty( $settings['api_secret'] ) && '' !== trim( (string) $settings['api_secret'] );
	}

	/**
	 * Reads the list from the gateway.
	 *
	 * @return array code => decimals, empty on failure.
	 */
	private static function fetch() {
		$settings = get_option( 'woocommerce_cryptogate_settings', array() );
		$url      = ! empty( $settings['gateway_url'] ) ? $settings['gateway_url'] : CRYPTOGATE_WC_GATEWAY_URL;
		$result   = ( new CryptoGate_API( $url, '' ) )->get_fiat_currencies();

		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			return array();
		}

		$list = array();
		foreach ( $result as $row ) {
			if ( is_array( $row ) && ! empty( $row['code'] ) ) {
				$list[ strtoupper( (string) $row['code'] ) ] = isset( $row['decimals'] ) ? max( 0, min( 3, (int) $row['decimals'] ) ) : 2;
			}
		}

		return $list;
	}

	/**
	 * Gateway currency and multiplier for a store currency, or null when unsupported.
	 *
	 * @param string $store_currency WooCommerce currency code.
	 * @return array|null array( code, multiplier )
	 */
	public static function map( $store_currency ) {
		$code = strtoupper( (string) $store_currency );
		$list = self::gateway_currencies();

		$aliases = apply_filters( 'cryptogate_wc_currency_aliases', self::ALIASES );
		if ( isset( $aliases[ $code ] ) ) {
			return isset( $list[ $aliases[ $code ][0] ] ) ? $aliases[ $code ] : null;
		}

		return isset( $list[ $code ] ) ? array( $code, 1 ) : null;
	}

	/**
	 * Whether the store currency can be charged.
	 *
	 * @param string $store_currency WooCommerce currency code.
	 * @return bool
	 */
	public static function is_supported( $store_currency ) {
		return null !== self::map( $store_currency );
	}

	/**
	 * Every store code this plugin can charge (gateway codes plus aliases), for messages.
	 *
	 * @return array
	 */
	public static function supported_codes() {
		$codes = array_keys( self::gateway_currencies() );

		foreach ( self::ALIASES as $alias => $target ) {
			if ( in_array( $target[0], $codes, true ) ) {
				$codes[] = $alias;
			}
		}

		return $codes;
	}

	/**
	 * Converts an order total to the amount and currency sent to the gateway.
	 *
	 * @param float  $amount         Amount in the store currency.
	 * @param string $store_currency WooCommerce currency code.
	 * @return array|null array( 'amount' => float, 'currency' => string )
	 */
	public static function to_gateway( $amount, $store_currency ) {
		$map = self::map( $store_currency );

		if ( null === $map ) {
			return null;
		}

		$list     = self::gateway_currencies();
		$decimals = isset( $list[ $map[0] ] ) ? (int) $list[ $map[0] ] : 2;

		return array(
			'amount'   => round( (float) $amount * $map[1], $decimals ),
			'currency' => $map[0],
		);
	}
}
