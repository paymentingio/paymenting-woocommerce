<?php
/**
 * Background re-check of unpaid orders.
 *
 * The gateway sends a webhook when a payment completes, but a firewall, a
 * security plugin or downtime can stop it from arriving. It also sends no
 * webhook when an invoice expires. Every five minutes this asks the gateway
 * about open orders so they are paid or cancelled even then.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order re-check.
 */
class CryptoGate_Cron {

	/**
	 * Orders checked per run (the gateway allows 300 reads a minute).
	 */
	const BATCH = 40;

	/**
	 * How long after creation an unpaid order is still checked.
	 */
	const MAX_AGE_DAYS = 7;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( CRYPTOGATE_WC_CRON_HOOK, array( __CLASS__, 'run' ) );

		// After init: scheduling reads the interval labels, which are translated.
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ), 20 );
	}

	/**
	 * The schedule is lost when the plugin is updated by copying files.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( CRYPTOGATE_WC_CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'cryptogate_five_minutes', CRYPTOGATE_WC_CRON_HOOK );
		}
	}

	/**
	 * Checks a batch of open orders.
	 */
	public static function run() {
		$gateway = CryptoGate_WC_Gateway::instance();

		if ( ! $gateway || ! $gateway->has_keys() ) {
			return;
		}

		// One run at a time.
		if ( get_transient( 'cryptogate_sync_lock' ) ) {
			return;
		}
		set_transient( 'cryptogate_sync_lock', 1, 4 * MINUTE_IN_SECONDS );

		$orders = wc_get_orders(
			array(
				'limit'          => self::BATCH * 3,
				'payment_method' => 'cryptogate',
				'status'         => array( 'pending', 'on-hold' ),
				'date_created'   => '>' . ( time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ),
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		$checked = 0;

		foreach ( $orders as $order ) {
			if ( $checked >= self::BATCH ) {
				break;
			}

			if ( ! $order->get_meta( CryptoGate_Order_Sync::META_PAYMENT_ID ) || ! self::is_due( $order ) ) {
				continue;
			}

			$result = CryptoGate_Order_Sync::refresh( $order, $gateway->get_api() );
			++$checked;

			if ( is_wp_error( $result ) ) {
				CryptoGate_Logger::log( "Re-check of order {$order->get_id()} failed: " . $result->get_error_message(), 'warning' );

				// The gateway is down or refusing us — try again next run.
				if ( in_array( $result->get_error_code(), array( 'cryptogate_network', 'cryptogate_maintenance', 'RATE_LIMITED', 'TOO_MANY_REQUESTS' ), true ) ) {
					break;
				}
			}
		}

		delete_transient( 'cryptogate_sync_lock' );

		if ( $checked ) {
			CryptoGate_Logger::log( "Re-checked {$checked} order(s)." );
		}
	}

	/**
	 * Fresh orders every run, older ones less often.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_due( WC_Order $order ) {
		$last    = (int) $order->get_meta( CryptoGate_Order_Sync::META_CHECKED );
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$age     = time() - $created;
		$expires = (int) $order->get_meta( CryptoGate_Order_Sync::META_EXPIRES );

		if ( $age < 2 * HOUR_IN_SECONDS || ( $expires && abs( time() - $expires ) < HOUR_IN_SECONDS ) ) {
			$every = 4 * MINUTE_IN_SECONDS;
		} elseif ( $age < DAY_IN_SECONDS ) {
			$every = 15 * MINUTE_IN_SECONDS;
		} else {
			$every = HOUR_IN_SECONDS;
		}

		return time() - $last >= $every;
	}
}
