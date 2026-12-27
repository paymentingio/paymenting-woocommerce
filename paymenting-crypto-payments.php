<?php
/**
 * Plugin Name:          Paymenting Crypto Payments
 * Description:          Accept USDT, TRX, BTC and other cryptocurrencies in WooCommerce through the Paymenting gateway. Works with both the classic and the block checkout.
 * Version:              2.3.0
 * Author:               Paymenting
 * Author URI:           https://paymenting.io
 * Text Domain:          paymenting-crypto-payments
 * Domain Path:          /languages
 * Requires at least:    5.8
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 6.0
 * WC tested up to:      11.2
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/*
 * Older copies of this plugin live in other folders: "cryptogate-woocommerce" (before 2.2) and
 * "paymenting-for-woocommerce" (2.2, renamed because WordPress.org does not allow "WooCommerce"
 * in plugin names). If one is still active it has already loaded the same functions and
 * classes: stop here instead of crashing, and ask the admin to remove the old copy.
 * All copies share the same settings, so nothing has to be entered again. The settings are
 * backed up first, because deleting an old copy runs its uninstall.php, which deletes them.
 */
if ( defined( 'CRYPTOGATE_WC_VERSION' ) ) {
	add_action(
		'admin_init',
		function () {
			$settings = get_option( 'woocommerce_cryptogate_settings' );
			if ( is_array( $settings ) ) {
				update_option( 'cryptogate_wc_settings_backup', $settings, false );
			}
		}
	);
	add_action(
		'admin_notices',
		function () {
			// Plugins screen only, where the other copy can be deactivated.
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>';
			esc_html_e( 'Another copy of the Paymenting plugin (an older version in a different folder) is still active. Deactivate and delete it; this version keeps your settings.', 'paymenting-crypto-payments' );
			echo '</p></div>';
		}
	);
	return;
}

define( 'CRYPTOGATE_WC_VERSION', '2.3.0' );
define( 'CRYPTOGATE_WC_FILE', __FILE__ );
define( 'CRYPTOGATE_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CRYPTOGATE_WC_URL', plugin_dir_url( __FILE__ ) );

// Default gateway (API) address. Merchants can change it in the settings.
define( 'CRYPTOGATE_WC_GATEWAY_URL', 'https://account.paymenting.io' );

// WP-Cron hook that re-checks unpaid orders with the gateway.
define( 'CRYPTOGATE_WC_CRON_HOOK', 'cryptogate_wc_sync_orders' );

/*
 * Translations come from translate.wordpress.org. The copy downloaded from the Paymenting
 * panel also ships its own translation files and a loader for them; the WordPress.org
 * package has neither, so this file is simply absent there.
 */
if ( file_exists( CRYPTOGATE_WC_PATH . 'includes/bundled-translations.php' ) ) {
	require_once CRYPTOGATE_WC_PATH . 'includes/bundled-translations.php';
}

/**
 * Keeps a copy of the gateway settings and puts them back if they disappear.
 *
 * Deleting an older copy of this plugin (another folder name) from the Plugins screen runs
 * its uninstall.php, which deletes woocommerce_cryptogate_settings that this copy also uses.
 * The backup is not autoloaded and is only read when the settings are missing.
 */
function cryptogate_wc_restore_settings() {
	if ( false !== get_option( 'woocommerce_cryptogate_settings' ) ) {
		return;
	}
	$backup = get_option( 'cryptogate_wc_settings_backup' );
	if ( is_array( $backup ) ) {
		update_option( 'woocommerce_cryptogate_settings', $backup );
	}
}
add_action( 'init', 'cryptogate_wc_restore_settings', 0 );

/**
 * Saves the backup whenever the settings are saved.
 *
 * @param mixed $old_value Previous settings (unused).
 * @param mixed $value     New settings.
 */
function cryptogate_wc_backup_settings( $old_value, $value ) {
	if ( is_array( $value ) ) {
		update_option( 'cryptogate_wc_settings_backup', $value, false );
	}
}
add_action( 'update_option_woocommerce_cryptogate_settings', 'cryptogate_wc_backup_settings', 10, 2 );
add_action( 'add_option_woocommerce_cryptogate_settings', 'cryptogate_wc_backup_settings', 10, 2 );

/**
 * Makes the first backup on stores that were set up before 2.3.
 */
function cryptogate_wc_first_backup() {
	if ( false === get_option( 'cryptogate_wc_settings_backup' ) ) {
		cryptogate_wc_backup_settings( null, get_option( 'woocommerce_cryptogate_settings' ) );
	}
}
add_action( 'admin_init', 'cryptogate_wc_first_backup' );

/**
 * Notice shown when WooCommerce is missing.
 */
function cryptogate_wc_missing_woocommerce_notice() {
	// Plugins screen only, where WooCommerce can be activated.
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	esc_html_e( 'Paymenting needs WooCommerce. Please install and activate WooCommerce first.', 'paymenting-crypto-payments' );
	echo '</p></div>';
}

/**
 * Adds the gateway to WooCommerce's payment methods.
 *
 * @param array $gateways Registered gateways.
 * @return array
 */
function cryptogate_wc_add_gateway( $gateways ) {
	$gateways[] = 'CryptoGate_WC_Gateway';
	return $gateways;
}

/**
 * Boots the plugin once all plugins are loaded.
 */
function cryptogate_wc_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action( 'admin_notices', 'cryptogate_wc_missing_woocommerce_notice' );
		return;
	}

	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-logger.php';
	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-api.php';
	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-currency.php';
	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-order-sync.php';
	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-wc-gateway.php';
	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-cron.php';

	add_filter( 'woocommerce_payment_gateways', 'cryptogate_wc_add_gateway' );

	CryptoGate_Cron::init();

	if ( is_admin() ) {
		require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-admin.php';
		CryptoGate_Admin::init();
	}
}
add_action( 'plugins_loaded', 'cryptogate_wc_init', 11 );

/**
 * Block checkout (Cart & Checkout blocks) support.
 */
function cryptogate_wc_register_blocks() {
	if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
		return;
	}

	require_once CRYPTOGATE_WC_PATH . 'includes/class-cryptogate-blocks.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			$registry->register( new CryptoGate_Blocks() );
		}
	);
}
add_action( 'woocommerce_blocks_loaded', 'cryptogate_wc_register_blocks' );

/**
 * Declares compatibility with HPOS (custom order tables) and the block checkout.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRYPTOGATE_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRYPTOGATE_WC_FILE, true );
		}
	}
);

/**
 * "Settings" shortcut on the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function cryptogate_wc_settings_link( $links ) {
	$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cryptogate' );

	array_unshift(
		$links,
		'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'paymenting-crypto-payments' ) . '</a>'
	);

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'cryptogate_wc_settings_link' );

/**
 * "Documentation" and "Support" links under the plugin's description.
 *
 * @param array  $meta Row meta links.
 * @param string $file Plugin file.
 * @return array
 */
function cryptogate_wc_row_meta( $meta, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file ) {
		return $meta;
	}

	$meta[] = '<a href="' . esc_url( 'https://account.paymenting.io/docs/api' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'paymenting-crypto-payments' ) . '</a>';
	$meta[] = '<a href="' . esc_url( 'https://paymenting.io' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support', 'paymenting-crypto-payments' ) . '</a>';

	return $meta;
}
add_filter( 'plugin_row_meta', 'cryptogate_wc_row_meta', 10, 2 );

/**
 * Suggested text for the store's privacy policy (Settings → Privacy).
 */
function cryptogate_wc_privacy_policy() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	wp_add_privacy_policy_content(
		'Paymenting Crypto Payments',
		'<p>' . esc_html__( 'When a customer pays with cryptocurrency, the order number, order amount and currency, and the customer\'s name and email address are sent to Paymenting (paymenting.io) to create the payment. The customer then pays on the Paymenting payment page. Paymenting\'s privacy policy: https://paymenting.io/privacy', 'paymenting-crypto-payments' ) . '</p>'
	);
}
add_action( 'admin_init', 'cryptogate_wc_privacy_policy' );

/**
 * Every-five-minutes interval for the order sync.
 *
 * @param array $schedules Cron schedules.
 * @return array
 */
function cryptogate_wc_cron_schedules( $schedules ) {
	$schedules['cryptogate_five_minutes'] = array(
		'interval' => 5 * MINUTE_IN_SECONDS,
		'display'  => __( 'Every five minutes (Paymenting)', 'paymenting-crypto-payments' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'cryptogate_wc_cron_schedules' ); // phpcs:ignore WordPress.WP.CronInterval

/**
 * Schedules the order sync on activation.
 */
function cryptogate_wc_activate() {
	if ( ! wp_next_scheduled( CRYPTOGATE_WC_CRON_HOOK ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'cryptogate_five_minutes', CRYPTOGATE_WC_CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'cryptogate_wc_activate' );

/**
 * Removes the scheduled sync on deactivation.
 */
function cryptogate_wc_deactivate() {
	wp_clear_scheduled_hook( CRYPTOGATE_WC_CRON_HOOK );
}
register_deactivation_hook( __FILE__, 'cryptogate_wc_deactivate' );
