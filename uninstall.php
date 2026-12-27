<?php
/**
 * Removes the plugin's settings when it is deleted. Payment details stored on
 * orders are kept: they are part of the store's records.
 *
 * @package Paymenting
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_cryptogate_settings' );
delete_option( 'cryptogate_wc_settings_backup' );
delete_transient( 'cryptogate_currencies' );
delete_transient( 'cryptogate_ping' );
delete_transient( 'cryptogate_sync_lock' );
delete_transient( 'cryptogate_fiat_currencies' );
wp_clear_scheduled_hook( 'cryptogate_wc_sync_orders' );
