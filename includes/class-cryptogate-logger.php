<?php
/**
 * WooCommerce log writer.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around WC_Logger that writes only when debug logging is on.
 * Keys and signatures are never logged.
 */
class CryptoGate_Logger {

	/**
	 * Whether logging is on.
	 *
	 * @var bool
	 */
	private static $enabled = false;

	/**
	 * WooCommerce logger.
	 *
	 * @var WC_Logger_Interface|null
	 */
	private static $logger = null;

	/**
	 * Turns logging on or off.
	 *
	 * @param bool $enabled On or off.
	 */
	public static function set_enabled( $enabled ) {
		self::$enabled = (bool) $enabled;
	}

	/**
	 * Writes one line.
	 *
	 * @param string $message Text.
	 * @param string $level   info | warning | error.
	 */
	public static function log( $message, $level = 'info' ) {
		// Errors are always written; details only in debug mode.
		if ( ( ! self::$enabled && 'error' !== $level ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		if ( null === self::$logger ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->log( $level, $message, array( 'source' => 'cryptogate' ) );
	}
}
