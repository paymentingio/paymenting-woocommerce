<?php
/**
 * Order screen box and "check now" action.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin-only parts.
 */
class CryptoGate_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 10, 2 );
		add_action( 'admin_post_cryptogate_check', array( __CLASS__, 'check_now' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Adds the box on both the classic and the HPOS order screen.
	 *
	 * @param string $screen_id Screen.
	 * @param mixed  $post_or_order Post or order.
	 */
	public static function add_meta_box( $screen_id, $post_or_order = null ) {
		$screens = array( 'shop_order' );

		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		if ( ! in_array( $screen_id, $screens, true ) ) {
			return;
		}

		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : null );

		if ( ! $order || 'cryptogate' !== $order->get_payment_method() ) {
			return;
		}

		add_meta_box( 'cryptogate-payment', __( 'Paymenting payment', 'paymenting-crypto-payments' ), array( __CLASS__, 'render_meta_box' ), $screen_id, 'side', 'high' );
	}

	/**
	 * Box content.
	 *
	 * @param mixed $post_or_order Post or order.
	 */
	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order ) {
			return;
		}

		$uuid = (string) $order->get_meta( CryptoGate_Order_Sync::META_PAYMENT_ID );

		if ( '' === $uuid ) {
			echo '<p>' . esc_html__( 'No invoice has been created for this order yet.', 'paymenting-crypto-payments' ) . '</p>';
			return;
		}

		$gateway  = CryptoGate_WC_Gateway::instance();
		$status   = (string) $order->get_meta( CryptoGate_Order_Sync::META_STATUS );
		$crypto   = (string) $order->get_meta( CryptoGate_Order_Sync::META_CRYPTO );
		$received = (string) $order->get_meta( CryptoGate_Order_Sync::META_RECEIVED );
		$tx       = (string) $order->get_meta( CryptoGate_Order_Sync::META_TX_HASH );
		$pay_url  = (string) $order->get_meta( CryptoGate_Order_Sync::META_PAY_URL );
		$checked  = (int) $order->get_meta( CryptoGate_Order_Sync::META_CHECKED );
		$amount   = (string) $order->get_meta( CryptoGate_Order_Sync::META_AMOUNT );
		$currency = (string) $order->get_meta( CryptoGate_Order_Sync::META_CURRENCY );

		$rows = array(
			__( 'Invoice', 'paymenting-crypto-payments' ) => '<code style="font-size:11px;word-break:break-all">' . esc_html( $uuid ) . '</code>',
			__( 'Status', 'paymenting-crypto-payments' )  => esc_html( self::status_label( $status ) ),
			__( 'Amount', 'paymenting-crypto-payments' )  => esc_html( trim( $amount . ' ' . $currency ) . ( $crypto ? ' ≈ ' . $crypto : '' ) ),
		);

		if ( '' !== $received ) {
			$rows[ __( 'Received', 'paymenting-crypto-payments' ) ] = esc_html( $received );
		}

		if ( '' !== $tx ) {
			$rows[ __( 'Transaction', 'paymenting-crypto-payments' ) ] = '<code style="font-size:11px;word-break:break-all">' . esc_html( $tx ) . '</code>';
		}

		$rows[ __( 'Last check', 'paymenting-crypto-payments' ) ] = $checked
			? esc_html( sprintf( /* translators: %s: time difference */ __( '%s ago', 'paymenting-crypto-payments' ), human_time_diff( $checked ) ) )
			: '—';

		echo '<table style="width:100%;border-collapse:collapse">';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th style="text-align:start;padding:4px 0;vertical-align:top;font-weight:600;width:38%">' . esc_html( $label ) . '</th><td style="padding:4px 0">' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</table>';

		$check_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'cryptogate_check',
					'order_id' => $order->get_id(),
				),
				admin_url( 'admin-post.php' )
			),
			'cryptogate_check_' . $order->get_id()
		);

		echo '<p style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px">';
		if ( ! $order->is_paid() ) {
			echo '<a class="button" href="' . esc_url( $check_url ) . '">' . esc_html__( 'Check now', 'paymenting-crypto-payments' ) . '</a>';
		}
		if ( $gateway ) {
			echo '<a class="button" target="_blank" rel="noopener" href="' . esc_url( $gateway->get_gateway_url() . '/payments/' . rawurlencode( $uuid ) ) . '">' . esc_html__( 'Open in panel', 'paymenting-crypto-payments' ) . '</a>';
		}
		if ( $pay_url && ! $order->is_paid() ) {
			echo '<a class="button-link" target="_blank" rel="noopener" href="' . esc_url( $pay_url ) . '" style="align-self:center">' . esc_html__( 'Payment page', 'paymenting-crypto-payments' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * "Check now" button.
	 */
	public static function check_now() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

		check_admin_referer( 'cryptogate_check_' . $order_id );

		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'paymenting-crypto-payments' ) );
		}

		$order   = wc_get_order( $order_id );
		$gateway = CryptoGate_WC_Gateway::instance();
		$result  = ( $order && $gateway ) ? CryptoGate_Order_Sync::refresh( $order, $gateway->get_api() ) : new WP_Error( 'missing', __( 'Order not found.', 'paymenting-crypto-payments' ) );

		set_transient(
			'cryptogate_notice_' . get_current_user_id(),
			is_wp_error( $result )
				? array( 'error', sprintf( /* translators: %s: error */ __( 'Paymenting check failed: %s', 'paymenting-crypto-payments' ), $result->get_error_message() ) )
				: array( 'success', __( 'Paymenting: the order was checked with the gateway.', 'paymenting-crypto-payments' ) ),
			60
		);

		$back = $order ? $order->get_edit_order_url() : admin_url( 'admin.php?page=wc-orders' );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * One-time notice after "check now".
	 */
	public static function notices() {
		$key    = 'cryptogate_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}

	/**
	 * Readable invoice status.
	 *
	 * @param string $status Gateway status.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'pending'    => __( 'Waiting for currency choice', 'paymenting-crypto-payments' ),
			'awaiting'   => __( 'Waiting for payment', 'paymenting-crypto-payments' ),
			'confirming' => __( 'Confirming on the blockchain', 'paymenting-crypto-payments' ),
			'underpaid'  => __( 'Partly paid', 'paymenting-crypto-payments' ),
			'completed'  => __( 'Paid', 'paymenting-crypto-payments' ),
			'expired'    => __( 'Expired', 'paymenting-crypto-payments' ),
			'failed'     => __( 'Failed', 'paymenting-crypto-payments' ),
			'late'       => __( 'Late payment — decide in the panel', 'paymenting-crypto-payments' ),
			'refunded'   => __( 'Refunded', 'paymenting-crypto-payments' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ( '' !== $status ? $status : '—' );
	}
}
