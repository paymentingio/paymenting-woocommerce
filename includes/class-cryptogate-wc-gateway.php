<?php
/**
 * Paymenting payment gateway for WooCommerce.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Crypto payments through Paymenting.
 */
class CryptoGate_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Default gateway URL.
	 */
	const DEFAULT_GATEWAY_URL = CRYPTOGATE_WC_GATEWAY_URL;

	/**
	 * Payment page languages the gateway offers.
	 */
	const PAGE_LANGUAGES = array( 'fa', 'en', 'ar', 'tr' );

	/**
	 * Kept for code written against 1.x.
	 */
	const META_PAYMENT_ID = CryptoGate_Order_Sync::META_PAYMENT_ID;
	const META_PAY_URL    = CryptoGate_Order_Sync::META_PAY_URL;
	const META_TX_HASH    = CryptoGate_Order_Sync::META_TX_HASH;

	/**
	 * Public key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Secret key — verifies webhook signatures.
	 *
	 * @var string
	 */
	private $api_secret;

	/**
	 * Gateway URL.
	 *
	 * @var string
	 */
	private $gateway_url;

	/**
	 * Fixed cryptocurrency, or empty to let the customer choose.
	 *
	 * @var string
	 */
	private $crypto;

	/**
	 * Invoice lifetime in minutes.
	 *
	 * @var int
	 */
	private $expires_in;

	/**
	 * API client.
	 *
	 * @var CryptoGate_API
	 */
	private $api;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'cryptogate';
		$this->method_title       = __( 'Paymenting — Crypto', 'paymenting-crypto-payments' );
		$this->method_description = __( 'Accept USDT, TRX, BTC and other cryptocurrencies through the Paymenting gateway. The customer pays on a secure Paymenting page and the order is updated automatically.', 'paymenting-crypto-payments' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->api_key     = trim( (string) $this->get_option( 'api_key' ) );
		$this->api_secret  = trim( (string) $this->get_option( 'api_secret' ) );
		$this->gateway_url = untrailingslashit( trim( (string) $this->get_option( 'gateway_url', self::DEFAULT_GATEWAY_URL ) ) );
		$this->crypto      = trim( (string) $this->get_option( 'crypto' ) );
		$this->expires_in  = max( 5, min( 1440, (int) $this->get_option( 'expires_in', 30 ) ) );

		if ( 'yes' === $this->get_option( 'show_icon', 'yes' ) ) {
			$this->icon = apply_filters( 'cryptogate_wc_icon', CRYPTOGATE_WC_URL . 'assets/images/icon.png' );
		}

		CryptoGate_Logger::set_enabled( 'yes' === $this->get_option( 'debug' ) );

		$this->api = new CryptoGate_API( $this->gateway_url, $this->api_key );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Gateway webhooks arrive here.
		add_action( 'woocommerce_api_cryptogate', array( $this, 'handle_webhook' ) );

		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'paid_order_status' ), 10, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_open_invoice' ), 10, 2 );
	}

	/**
	 * Logo next to the method title in the classic checkout.
	 *
	 * WooCommerce prints the icon as a bare <img>, so most themes show it at its natural size
	 * (the logo is 120×76 — far taller than the row). The inline size keeps it at text height
	 * in any theme; the block checkout sizes it in assets/js/blocks.js.
	 *
	 * @return string
	 */
	public function get_icon() {
		if ( empty( $this->icon ) ) {
			return '';
		}

		$img = sprintf(
			'<img src="%s" alt="%s" class="cryptogate-icon" style="max-height:24px;max-width:80px;width:auto;height:auto;display:inline-block;vertical-align:middle;margin-inline-start:.4em;border:0;box-shadow:none" />',
			esc_url( class_exists( 'WC_HTTPS' ) ? WC_HTTPS::force_https_url( $this->icon ) : $this->icon ),
			esc_attr( wp_strip_all_tags( $this->get_title() ) )
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as WC_Payment_Gateway::get_icon() does.
		return apply_filters( 'woocommerce_gateway_icon', $img, $this->id );
	}

	/**
	 * The gateway instance WooCommerce created (hooks are registered once).
	 *
	 * @return CryptoGate_WC_Gateway|null
	 */
	public static function instance() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		return isset( $gateways['cryptogate'] ) && $gateways['cryptogate'] instanceof self ? $gateways['cryptogate'] : null;
	}

	/**
	 * API client.
	 *
	 * @return CryptoGate_API
	 */
	public function get_api() {
		return $this->api;
	}

	/**
	 * Gateway URL (for links to the panel).
	 *
	 * @return string
	 */
	public function get_gateway_url() {
		return $this->gateway_url;
	}

	/**
	 * Whether the keys are filled in.
	 *
	 * @return bool
	 */
	public function has_keys() {
		return '' !== $this->api_key && '' !== $this->api_secret;
	}

	/**
	 * Webhook URL of this store.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return WC()->api_request_url( 'cryptogate' );
	}

	// ── Settings ─────────────────────────────────────────────────

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'       => array(
				'title'   => __( 'Enable', 'paymenting-crypto-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept crypto payments', 'paymenting-crypto-payments' ),
				'default' => 'no',
			),
			'title'         => array(
				'title'       => __( 'Title', 'paymenting-crypto-payments' ),
				'type'        => 'text',
				'description' => __( 'Shown to the customer at checkout.', 'paymenting-crypto-payments' ),
				'default'     => __( 'Pay with crypto', 'paymenting-crypto-payments' ),
				'desc_tip'    => true,
			),
			'description'   => array(
				'title'    => __( 'Description', 'paymenting-crypto-payments' ),
				'type'     => 'textarea',
				'default'  => __( 'Pay securely with USDT, TRX, BTC and other cryptocurrencies. You will be taken to the Paymenting payment page.', 'paymenting-crypto-payments' ),
				'desc_tip' => true,
			),
			'show_icon'     => array(
				'title'   => __( 'Logo', 'paymenting-crypto-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Show the Paymenting logo next to the title', 'paymenting-crypto-payments' ),
				'default' => 'yes',
			),

			'api_section'   => array(
				'title'       => __( 'Connection', 'paymenting-crypto-payments' ),
				'type'        => 'title',
				'description' => __( 'Take the keys from the Paymenting panel → My websites → your site. The site must be approved first.', 'paymenting-crypto-payments' ),
			),
			'api_key'       => array(
				'title'       => __( 'API key', 'paymenting-crypto-payments' ),
				'type'        => 'text',
				'description' => __( 'Starts with pk_.', 'paymenting-crypto-payments' ),
				'default'     => '',
			),
			'api_secret'    => array(
				'title'       => __( 'Secret key', 'paymenting-crypto-payments' ),
				'type'        => 'password',
				'description' => __( 'Starts with sk_. Used to check that notifications really come from the gateway. Never shown to anyone.', 'paymenting-crypto-payments' ),
				'default'     => '',
			),
			'gateway_url'   => array(
				'title'       => __( 'Gateway URL', 'paymenting-crypto-payments' ),
				'type'        => 'text',
				'default'     => self::DEFAULT_GATEWAY_URL,
				'description' => __( 'Leave as is unless Paymenting support tells you otherwise.', 'paymenting-crypto-payments' ),
			),

			'behaviour'     => array(
				'title' => __( 'Payment', 'paymenting-crypto-payments' ),
				'type'  => 'title',
			),
			'crypto'        => array(
				'title'       => __( 'Cryptocurrency', 'paymenting-crypto-payments' ),
				'type'        => 'select',
				'options'     => $this->get_crypto_options(),
				'default'     => '',
				'description' => __( 'Leave on "Customer chooses" to let the customer pick any currency enabled for your site.', 'paymenting-crypto-payments' ),
			),
			'expires_in'    => array(
				'title'             => __( 'Payment window (minutes)', 'paymenting-crypto-payments' ),
				'type'              => 'number',
				'default'           => '30',
				'custom_attributes' => array(
					'min' => '5',
					'max' => '1440',
				),
				'description'       => __( 'The invoice expires after this time and the order is cancelled. Money that arrives later waits in the panel to be accepted or refunded.', 'paymenting-crypto-payments' ),
			),
			'paid_status'   => array(
				'title'       => __( 'Status after payment', 'paymenting-crypto-payments' ),
				'type'        => 'select',
				'default'     => '',
				'options'     => array(
					''           => __( 'WooCommerce default (Processing, or Completed for virtual downloads)', 'paymenting-crypto-payments' ),
					'processing' => __( 'Processing', 'paymenting-crypto-payments' ),
					'completed'  => __( 'Completed', 'paymenting-crypto-payments' ),
				),
				'description' => __( 'Order status once the payment is confirmed on the blockchain.', 'paymenting-crypto-payments' ),
			),
			'page_language' => array(
				'title'   => __( 'Payment page language', 'paymenting-crypto-payments' ),
				'type'    => 'select',
				'default' => 'auto',
				'options' => array(
					'auto' => __( 'Same as the store', 'paymenting-crypto-payments' ),
					'fa'   => 'فارسی',
					'en'   => 'English',
					'ar'   => 'العربية',
					'tr'   => 'Türkçe',
				),
			),

			'advanced'      => array(
				'title'       => __( 'Advanced', 'paymenting-crypto-payments' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: webhook URL */
					__( 'Webhook URL of this store: %s — you do not need to enter it anywhere, the plugin sends it with every payment.', 'paymenting-crypto-payments' ),
					'<code>' . esc_html( self::webhook_url() ) . '</code>'
				),
			),
			'debug'         => array(
				'title'       => __( 'Debug log', 'paymenting-crypto-payments' ),
				'type'        => 'checkbox',
				'label'       => __( 'Write details to the WooCommerce log', 'paymenting-crypto-payments' ),
				'default'     => 'no',
				'description' => __( 'Turn on only while troubleshooting. See WooCommerce → Status → Logs (source "cryptogate").', 'paymenting-crypto-payments' ),
			),
		);
	}

	/**
	 * Currency list from the gateway, cached for half an hour.
	 *
	 * @return array
	 */
	private function get_crypto_options() {
		$options = array( '' => __( 'Customer chooses', 'paymenting-crypto-payments' ) );

		// Only fetched on the settings screen, and only once the merchant has entered the API keys.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		if ( ! is_admin() || 'cryptogate' !== $section || ! $this->has_keys() ) {
			$saved = $this->get_option( 'crypto' );
			return $saved ? $options + array( $saved => $saved ) : $options;
		}

		$cached = get_transient( 'cryptogate_currencies' );

		if ( is_array( $cached ) ) {
			return $options + $cached;
		}

		$url    = untrailingslashit( trim( (string) $this->get_option( 'gateway_url', self::DEFAULT_GATEWAY_URL ) ) );
		$result = ( new CryptoGate_API( $url, '' ) )->get_currencies();

		if ( is_wp_error( $result ) ) {
			return $options;
		}

		$list  = array();
		$items = isset( $result['currencies'] ) ? $result['currencies'] : $result;

		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['symbol'] ) ) {
				continue;
			}

			$name = isset( $item['name'] ) ? $item['name'] : $item['symbol'];

			$list[ $item['symbol'] ] = $name . ' (' . $item['symbol'] . ')';
		}

		if ( $list ) {
			set_transient( 'cryptogate_currencies', $list, 30 * MINUTE_IN_SECONDS );
		}

		return $options + $list;
	}

	/**
	 * Saves the settings and drops the cached currency list.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		delete_transient( 'cryptogate_currencies' );
		delete_transient( 'cryptogate_ping' );
		delete_transient( CryptoGate_Currency::CACHE_KEY );

		return parent::process_admin_options();
	}

	/**
	 * Status notices above the settings.
	 */
	public function admin_options() {
		$currency = get_woocommerce_currency();

		// With keys entered, the settings screen always shows the gateway's current list.
		if ( $this->has_keys() ) {
			CryptoGate_Currency::gateway_currencies( true );
		}

		if ( ! CryptoGate_Currency::is_supported( $currency ) ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: store currency, 2: supported currencies */
						__( 'Your store currency (%1$s) is not supported, so this payment method is hidden at checkout. Supported: %2$s.', 'paymenting-crypto-payments' ),
						$currency,
						implode( ', ', CryptoGate_Currency::supported_codes() )
					)
				)
			);
		}

		if ( ! $this->has_keys() ) {
			echo '<div class="notice notice-warning inline"><p>';
			esc_html_e( 'Enter the API key and the secret key. Until then the payment method is hidden at checkout.', 'paymenting-crypto-payments' );
			echo '</p></div>';
		} else {
			$ping = $this->api->ping();

			if ( is_wp_error( $ping ) ) {
				$maintenance = 'cryptogate_maintenance' === $ping->get_error_code();

				printf(
					'<div class="notice notice-%s inline"><p><strong>%s</strong> %s</p></div>',
					$maintenance ? 'warning' : 'error',
					$maintenance
						? esc_html__( 'The gateway is in maintenance:', 'paymenting-crypto-payments' )
						: esc_html__( 'Could not connect to the gateway:', 'paymenting-crypto-payments' ),
					esc_html( $ping->get_error_message() )
				);
			} else {
				$site = isset( $ping['website'] ) && is_string( $ping['website'] ) ? $ping['website'] : '';

				echo '<div class="notice notice-success inline"><p>';
				echo esc_html(
					$site
						/* translators: %s: website name in Paymenting */
						? sprintf( __( 'Connected to the gateway (site: %s).', 'paymenting-crypto-payments' ), $site )
						: __( 'Connected to the gateway.', 'paymenting-crypto-payments' )
				);
				echo '</p></div>';
			}
		}

		if ( 0 !== strpos( home_url( '/' ), 'https://' ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			esc_html_e( 'Your store does not use HTTPS. The gateway may refuse its webhook URL; payments are still picked up by the background check every few minutes.', 'paymenting-crypto-payments' );
			echo '</p></div>';
		}

		parent::admin_options();
	}

	/**
	 * Available only with both keys and a supported store currency.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled || ! $this->has_keys() ) {
			return false;
		}

		if ( ! CryptoGate_Currency::is_supported( get_woocommerce_currency() ) ) {
			return false;
		}

		return parent::is_available();
	}

	// ── Payment ──────────────────────────────────────────────────

	/**
	 * Creates the invoice and sends the customer to the payment page.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'paymenting-crypto-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$charge = CryptoGate_Currency::to_gateway( $order->get_total(), $order->get_currency() );

		if ( null === $charge ) {
			wc_add_notice( __( 'This store currency cannot be paid with crypto.', 'paymenting-crypto-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$payload = array(
			'amount'         => $charge['amount'],
			'currency'       => $charge['currency'],
			'order_id'       => (string) $order->get_order_number(),
			'customer_email' => $order->get_billing_email(),
			'customer_name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'description'    => sprintf(
				/* translators: 1: order number, 2: site name */
				__( 'Order %1$s at %2$s', 'paymenting-crypto-payments' ),
				$order->get_order_number(),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			),
			'callback_url'   => self::webhook_url(),
			'redirect_url'   => $this->get_return_url( $order ),
			'expires_in'     => $this->expires_in,
		);

		if ( '' !== $this->crypto ) {
			$payload['crypto'] = $this->crypto;
		}

		$lang = $this->page_language();
		if ( $lang ) {
			$payload['lang'] = $lang;
		}

		// An invalid email would make the gateway refuse the whole request.
		if ( ! is_email( $payload['customer_email'] ) ) {
			unset( $payload['customer_email'] );
		}

		$payload = apply_filters( 'cryptogate_wc_payment_payload', array_filter( $payload, array( $this, 'is_filled' ) ), $order );

		$result = $this->api->create_payment( $payload );

		if ( is_wp_error( $result ) ) {
			return $this->payment_failed( $order, $result );
		}

		if ( empty( $result['payment_url'] ) || empty( $result['uuid'] ) ) {
			CryptoGate_Logger::log( 'The gateway response had no payment URL.', 'error' );
			wc_add_notice( __( 'The gateway response was incomplete. Please contact the store.', 'paymenting-crypto-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$uuid     = sanitize_text_field( $result['uuid'] );
		$previous = (string) $order->get_meta( CryptoGate_Order_Sync::META_PAYMENT_ID );
		$known    = array_map(
			function ( $meta ) {
				return is_object( $meta ) && isset( $meta->value ) ? (string) $meta->value : (string) $meta;
			},
			(array) $order->get_meta( CryptoGate_Order_Sync::META_PAYMENT_REF, false )
		);

		$order->update_meta_data( CryptoGate_Order_Sync::META_PAYMENT_ID, $uuid );
		$order->update_meta_data( CryptoGate_Order_Sync::META_PAY_URL, esc_url_raw( $result['payment_url'] ) );
		$order->update_meta_data( CryptoGate_Order_Sync::META_AMOUNT, (string) $charge['amount'] );
		$order->update_meta_data( CryptoGate_Order_Sync::META_CURRENCY, $charge['currency'] );

		if ( ! in_array( $uuid, $known, true ) ) {
			$order->add_meta_data( CryptoGate_Order_Sync::META_PAYMENT_REF, $uuid, false );
		}

		$expires = ! empty( $result['expires_at'] ) ? strtotime( $result['expires_at'] ) : false;
		$order->update_meta_data( CryptoGate_Order_Sync::META_EXPIRES, $expires ? $expires : time() + $this->expires_in * MINUTE_IN_SECONDS );

		if ( $previous !== $uuid ) {
			$order->delete_meta_data( CryptoGate_Order_Sync::META_STATE );
			$order->update_meta_data( CryptoGate_Order_Sync::META_STATUS, isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'awaiting' );
			$order->add_order_note(
				sprintf(
					/* translators: 1: invoice id, 2: amount and currency */
					__( 'Paymenting: invoice %1$s created for %2$s. Waiting for the customer to pay.', 'paymenting-crypto-payments' ),
					$uuid,
					$charge['amount'] . ' ' . $charge['currency']
				)
			);
		}

		// The order stays "Pending payment" until money is seen on the blockchain,
		// so the customer can still pay it from My Account.
		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			$order->update_status( 'pending' );
		}

		$order->save();

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		CryptoGate_Logger::log( "Order {$order_id} sent to invoice {$uuid}." );

		return array(
			'result'   => 'success',
			'redirect' => $result['payment_url'],
		);
	}

	/**
	 * Keeps non-empty values (the gateway rejects empty strings for typed fields).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public function is_filled( $value ) {
		return null !== $value && '' !== $value;
	}

	/**
	 * Language code for the payment page, or null to let the gateway decide.
	 *
	 * @return string|null
	 */
	private function page_language() {
		$setting = (string) $this->get_option( 'page_language', 'auto' );

		if ( in_array( $setting, self::PAGE_LANGUAGES, true ) ) {
			return $setting;
		}

		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$code   = strtolower( substr( (string) $locale, 0, 2 ) );

		return in_array( $code, self::PAGE_LANGUAGES, true ) ? $code : null;
	}

	/**
	 * Handles a failed invoice creation.
	 *
	 * @param WC_Order $order Order.
	 * @param WP_Error $error Error.
	 * @return array
	 */
	private function payment_failed( WC_Order $order, WP_Error $error ) {
		$code    = $error->get_error_code();
		$message = $error->get_error_message();

		CryptoGate_Logger::log( "Invoice for order {$order->get_id()} failed: {$code} {$message}", 'error' );

		$order->add_order_note(
			sprintf(
				/* translators: %s: error message */
				__( 'Paymenting: the invoice could not be created — %s', 'paymenting-crypto-payments' ),
				$message
			)
		);

		switch ( $code ) {
			case 'cryptogate_maintenance':
				$notice = $message;
				break;
			case 'AMOUNT_TOO_LOW':
				$notice = __( 'The order amount is below the minimum for crypto payment. Please choose another payment method.', 'paymenting-crypto-payments' );
				break;
			case 'AMOUNT_TOO_HIGH':
				$notice = __( 'The order amount is above the maximum for crypto payment. Please choose another payment method.', 'paymenting-crypto-payments' );
				break;
			case 'TOO_MANY_OPEN_PAYMENTS':
			case 'RATE_LIMITED':
			case 'TOO_MANY_REQUESTS':
				$notice = __( 'The payment gateway is busy right now. Please try again in a minute.', 'paymenting-crypto-payments' );
				break;
			default:
				$notice = __( 'Could not reach the payment gateway. Please try again in a moment.', 'paymenting-crypto-payments' );
		}

		wc_add_notice( $notice, 'error' );

		return array( 'result' => 'failure' );
	}

	// ── Webhook ──────────────────────────────────────────────────

	/**
	 * Gateway webhook. Answers 200 for everything it accepted or ignored, so the
	 * gateway does not retry; 401 only for a wrong signature.
	 */
	public function handle_webhook() {
		$raw = file_get_contents( 'php://input' );

		if ( empty( $raw ) ) {
			$this->respond( 400, 'empty body' );
		}

		$signature = isset( $_SERVER['HTTP_X_GATEWAY_SIGNATURE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_GATEWAY_SIGNATURE'] ) )
			: '';

		if ( '' === $signature || '' === $this->api_secret || ! hash_equals( hash_hmac( 'sha256', $raw, $this->api_secret ), $signature ) ) {
			CryptoGate_Logger::log( 'Webhook with an invalid signature rejected.', 'error' );
			$this->respond( 401, 'invalid signature' );
		}

		// The raw body is only used for the signature check above; from here on every value is sanitized.
		$data = CryptoGate_Order_Sync::clean( json_decode( $raw, true ) );

		if ( ! is_array( $data ) ) {
			$this->respond( 400, 'invalid json' );
		}

		if ( empty( $data['event'] ) && isset( $_SERVER['HTTP_X_GATEWAY_EVENT'] ) ) {
			$data['event'] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_GATEWAY_EVENT'] ) );
		}

		CryptoGate_Logger::log( 'Webhook: ' . ( isset( $data['event'] ) && is_string( $data['event'] ) ? $data['event'] : '?' ) . ' ' . ( isset( $data['payment_id'] ) && is_string( $data['payment_id'] ) ? $data['payment_id'] : '' ) );

		// Payments made through payment links, donation pages or POS are not store orders.
		if ( isset( $data['source'] ) && 'api' !== $data['source'] ) {
			$this->respond( 200, 'ignored' );
		}

		$order = CryptoGate_Order_Sync::find_order( $data );

		if ( ! $order ) {
			CryptoGate_Logger::log( 'No order for webhook: ' . wp_json_encode( isset( $data['order_id'] ) ? $data['order_id'] : null ), 'warning' );
			$this->respond( 200, 'order not found' );
		}

		CryptoGate_Order_Sync::apply( $order, $data );

		$this->respond( 200, 'ok' );
	}

	/**
	 * Short JSON answer, then exit.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $message Message.
	 */
	private function respond( $code, $message ) {
		wp_send_json( array( 'status' => $message ), $code );
	}

	// ── Order flow helpers ───────────────────────────────────────

	/**
	 * Applies the "status after payment" setting.
	 *
	 * @param string   $status   Status WooCommerce would use.
	 * @param int      $order_id Order id.
	 * @param WC_Order $order    Order.
	 * @return string
	 */
	public function paid_order_status( $status, $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );

		if ( ! $order || $this->id !== $order->get_payment_method() ) {
			return $status;
		}

		$wanted = (string) $this->get_option( 'paid_status', '' );

		return in_array( $wanted, array( 'processing', 'completed' ), true ) ? $wanted : $status;
	}

	/**
	 * Stops WooCommerce's "hold stock" timer from cancelling an order whose
	 * invoice is still open or whose payment is already on its way.
	 *
	 * @param bool     $cancel Whether WooCommerce will cancel it.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function keep_open_invoice( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() ) {
			return $cancel;
		}

		$expires = (int) $order->get_meta( CryptoGate_Order_Sync::META_EXPIRES );
		$status  = (string) $order->get_meta( CryptoGate_Order_Sync::META_STATUS );

		if ( $expires > time() || in_array( $status, array( 'confirming', 'underpaid', 'late' ), true ) ) {
			return false;
		}

		return $cancel;
	}

	/**
	 * Re-checks an unpaid order with the gateway, at most every 15 seconds.
	 *
	 * @param WC_Order $order Order.
	 */
	public function maybe_refresh( WC_Order $order ) {
		if ( $order->is_paid() || ! $order->get_meta( CryptoGate_Order_Sync::META_PAYMENT_ID ) ) {
			return;
		}

		$key = 'cryptogate_live_' . $order->get_id();

		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, 15 );

		CryptoGate_Order_Sync::refresh( $order, $this->api );
	}

	// ── Customer-facing ──────────────────────────────────────────

	/**
	 * Payment status on the order-received page.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$this->maybe_refresh( $order );
		$order = wc_get_order( $order_id );

		echo '<section class="cryptogate-status" style="margin:1.5em 0;padding:1em 1.25em;border:1px solid rgba(0,0,0,.1);border-radius:8px">';

		if ( $order->is_paid() ) {
			$tx = $order->get_meta( CryptoGate_Order_Sync::META_TX_HASH );

			echo '<p style="margin:0"><strong>' . esc_html__( 'Your crypto payment is confirmed. Thank you!', 'paymenting-crypto-payments' ) . '</strong></p>';

			if ( $tx ) {
				echo '<p style="margin:.5em 0 0;font-size:13px;opacity:.75;word-break:break-all">'
					. esc_html__( 'Transaction:', 'paymenting-crypto-payments' ) . ' <code>' . esc_html( $tx ) . '</code></p>';
			}

			echo '</section>';
			return;
		}

		$status  = (string) $order->get_meta( CryptoGate_Order_Sync::META_STATUS );
		$pay_url = $order->get_meta( CryptoGate_Order_Sync::META_PAY_URL );

		if ( $order->has_status( array( 'cancelled', 'failed' ) ) ) {
			echo '<p style="margin:0">' . esc_html__( 'This payment has expired. If you still want the order, you can pay it again.', 'paymenting-crypto-payments' ) . '</p>';

			if ( $order->needs_payment() ) {
				echo '<p style="margin:.75em 0 0"><a class="button" href="' . esc_url( $order->get_checkout_payment_url() ) . '">'
					. esc_html__( 'Pay again', 'paymenting-crypto-payments' ) . '</a></p>';
			}

			echo '</section>';
			return;
		}

		if ( in_array( $status, array( 'confirming', 'late' ), true ) ) {
			echo '<p style="margin:0">' . esc_html__( 'We have seen your payment. It is waiting for network confirmations — this page updates when it is confirmed, and you will also get an email.', 'paymenting-crypto-payments' ) . '</p>';
		} elseif ( 'underpaid' === $status ) {
			echo '<p style="margin:0">' . esc_html__( 'The amount received is less than the invoice. Please send the rest from the payment page.', 'paymenting-crypto-payments' ) . '</p>';
		} else {
			echo '<p style="margin:0">' . esc_html__( 'Your payment has not been confirmed yet. If you have already sent it, confirmation can take a few minutes.', 'paymenting-crypto-payments' ) . '</p>';
		}

		echo '<p style="margin:.75em 0 0;display:flex;gap:.5em;flex-wrap:wrap">';
		if ( $pay_url && ! in_array( $status, array( 'confirming', 'late' ), true ) ) {
			echo '<a class="button" href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Back to the payment page', 'paymenting-crypto-payments' ) . '</a>';
		}
		echo '<a class="button" href="' . esc_url( $order->get_checkout_order_received_url() ) . '">' . esc_html__( 'Refresh status', 'paymenting-crypto-payments' ) . '</a>';
		echo '</p>';

		echo '</section>';
	}

	/**
	 * Payment link in the "pending/on-hold" customer emails.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the admin.
	 * @param bool     $plain_text    Plain-text email.
	 */
	public function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() || $order->is_paid() ) {
			return;
		}

		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return;
		}

		$status = (string) $order->get_meta( CryptoGate_Order_Sync::META_STATUS );
		$url    = $order->get_meta( CryptoGate_Order_Sync::META_PAY_URL );

		if ( in_array( $status, array( 'confirming', 'late' ), true ) ) {
			$text = __( 'We have received your crypto payment and are waiting for network confirmations. You will get another email once it is confirmed.', 'paymenting-crypto-payments' );
			$url  = '';
		} else {
			$text = __( 'Your order will be processed once your crypto payment is confirmed.', 'paymenting-crypto-payments' );
		}

		if ( $plain_text ) {
			echo esc_html( $text ) . "\n" . ( $url ? esc_url_raw( $url ) . "\n" : '' ) . "\n";
			return;
		}

		echo '<p>' . esc_html( $text ) . '</p>';

		if ( $url ) {
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the payment page', 'paymenting-crypto-payments' ) . '</a></p>';
		}
	}
}
