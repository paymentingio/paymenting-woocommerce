<?php
/**
 * Loads the translations shipped in /languages (fa, ar, ckb, ur, tr, ru, zh).
 *
 * Only in the zip downloaded from the Paymenting panel. The WordPress.org package leaves this
 * file and the translation files out, because WordPress.org delivers language packs itself.
 * Language packs in wp-content/languages still take precedence over these files.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the bundled translation folder.
 */
function cryptogate_wc_load_textdomain() {
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- panel download only, see above.
	load_plugin_textdomain( 'paymenting-crypto-payments', false, dirname( plugin_basename( CRYPTOGATE_WC_FILE ) ) . '/languages' );
}
add_action( 'init', 'cryptogate_wc_load_textdomain' );
