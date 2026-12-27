<?php
/**
 * Applies the gateway's payment state to WooCommerce orders.
 *
 * Shared by the signed webhook, the background re-check (WP-Cron), the
 * thank-you page and the "check now" button, so every path makes the same
 * decision for the same state.
 *
 * @package Paymenting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order ↔ gateway payment state.
 */
class CryptoGate_Order_Sync {

	/** Current invoice id (uuid). */
	const META_PAYMENT_ID = '_cryptogate_payment_id';
	/** Every invoice id ever created for the order (one row each). */
	const META_PAYMENT_REF = '_cryptogate_payment_ref';
	const META_PAY_URL     = '_cryptogate_payment_url';
	const META_TX_HASH     = '_cryptogate_tx_hash';
	/** Amount and currency sent to the gateway for the current invoice. */
	const META_AMOUNT   = '_cryptogate_amount';
	const META_CURRENCY = '_cryptogate_currency';
	const META_EXPIRES  = '_cryptogate_expires_at';
	/** Last applied state (status|invoice|received), so repeats do not add notes again. */
	const META_STATE    = '_cryptogate_state';
	const META_STATUS   = '_cryptogate_status';
	const META_CHECKED  = '_cryptogate_checked_at';
	const META_CRYPTO   = '_cryptogate_crypto';
	const META_RECEIVED = '_cryptogate_received';

	/**
	 * Gateway statuses after which the invoice no longer changes.
	 */
	const FINAL_STATUSES = array( 'completed', 'expired', 'failed', 'refunded' );

	/**
	 * Finds the order a gateway payment belongs to.
	 *
	 * @param array $data Webhook or API payment data.
	 * @return WC_Order|null
	 */
	public static function find_order( array $data ) {
		// Invoice ids are stored on the order, so they are the safest key. A repeat
		// deposit has its own id and points to the original through parent_payment_id.
		foreach ( array( 'payment_id', 'parent_payment_id' ) as $key ) {
			if ( empty( $data[ $key ] ) ) {
				continue;
			}

			$uuid = sanitize_text_field( (string) $data[ $key ] );

			foreach ( array( self::META_PAYMENT_REF, self::META_PAYMENT_ID ) as $meta_key ) {
				$matches = wc_get_orders(
					array(
						'limit'          => 1,
						'payment_method' => 'cryptogate',
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
							array(
								'key'     => $meta_key,
								'value'   => $uuid,
								'compare' => '=',
							),
						),
					)
				);

				if ( ! empty( $matches ) ) {
					return $matches[0];
				}
			}
		}

		// Fall back to the order number. Sequential-number plugins map numbers to ids
		// through this filter; the number must still match and the order must be ours.
		if ( empty( $data['order_id'] ) ) {
			return null;
		}

		$number   = sanitize_text_field( (string) $data['order_id'] );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, which sequential-number plugins hook into.
		$order_id = absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number ) );
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order || 'cryptogate' !== $order->get_payment_method() || (string) $order->get_order_number() !== $number ) {
			return null;
		}

		return $order;
	}

	/**
	 * Sanitizes data received from the gateway (webhook body or API response).
	 *
	 * Strings go through sanitize_text_field(); numbers, booleans and null keep their
	 * type, because amounts and flags are compared as such. Arrays are cleaned recursively.
	 *
	 * @param mixed $value Decoded JSON value.
	 * @return mixed
	 */
	public static function clean( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean[ is_string( $key ) ? sanitize_text_field( $key ) : (int) $key ] = self::clean( $item );
			}
			return $clean;
		}

		if ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		}

		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}

		return null;
	}

	/**
	 * Turns an API payment object into the webhook shape.
	 *
	 * @param array $payment API payment.
	 * @return array
	 */
	public static function from_api( array $payment ) {
		$payment               = self::clean( $payment );
		$payment['payment_id'] = isset( $payment['uuid'] ) ? $payment['uuid'] : '';
		return $payment;
	}

	/**
	 * Fetches the current invoice from the gateway and applies it.
	 *
	 * @param WC_Order       $order Order.
	 * @param CryptoGate_API $api   API client.
	 * @return true|WP_Error
	 */
	public static function refresh( WC_Order $order, CryptoGate_API $api ) {
		$uuid = (string) $order->get_meta( self::META_PAYMENT_ID );

		if ( '' === $uuid ) {
			return new WP_Error( 'cryptogate_no_invoice', __( 'This order has no Paymenting invoice.', 'paymenting-crypto-payments' ) );
		}

		$payment = $api->get_payment( $uuid );

		$order->update_meta_data( self::META_CHECKED, time() );

		if ( is_wp_error( $payment ) ) {
			$order->save();
			return $payment;
		}

		self::apply( $order, self::from_api( $payment ) );

		return true;
	}

	/**
	 * Applies a payment state to the order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Payment data (webhook body, or API object through from_api()).
	 */
	public static function apply( WC_Order $order, array $data ) {
		$status  = isset( $data['status'] ) ? sanitize_key( (string) $data['status'] ) : '';
		$event   = isset( $data['event'] ) ? sanitize_text_field( (string) $data['event'] ) : '';
		$uuid    = isset( $data['payment_id'] ) ? sanitize_text_field( (string) $data['payment_id'] ) : '';
		$current = (string) $order->get_meta( self::META_PAYMENT_ID );

		// A new deposit to the address of an invoice that had already finished.
		if ( ! empty( $data['parent_payment_id'] ) ) {
			self::apply_child( $order, $data, $event, $status );
			$order->save();
			return;
		}

		if ( 'payment.late_refunded' === $event ) {
			$order->add_order_note( self::refund_note( $data ) );
			$order->save();
			return;
		}

		// The same state reported twice (webhook and re-check, or a retried webhook) changes nothing.
		$received = self::received_amount( $data );
		$state    = $status . '|' . $uuid . '|' . $received;

		if ( $state === $order->get_meta( self::META_STATE ) ) {
			return;
		}

		// Only the current invoice moves the order — except a completed older
		// invoice, which means the customer paid an earlier one.
		$is_current = '' === $current || $current === $uuid;

		if ( $order->is_paid() ) {
			if ( 'completed' === $status && ! $is_current ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount with symbol, 2: invoice id */
						__( 'Paymenting: another invoice of this already-paid order was also paid (%1$s, invoice %2$s). The customer may have paid twice — check the Paymenting panel.', 'paymenting-crypto-payments' ),
						self::crypto_amount( $data ),
						$uuid
					)
				);
				$order->update_meta_data( self::META_STATE, $state );
				$order->save();
			}
			return;
		}

		if ( $is_current || 'completed' === $status ) {
			self::store_details( $order, $data );
		}

		switch ( $status ) {
			case 'completed':
				if ( ! self::amount_matches( $order, $data, $is_current ) ) {
					$order->update_status(
						'on-hold',
						sprintf(
							/* translators: 1: paid amount and currency, 2: expected amount and currency */
							__( 'Paymenting: an invoice was paid, but its amount (%1$s) does not match this order (%2$s). The order was not marked as paid — check it by hand.', 'paymenting-crypto-payments' ),
							self::fiat( $data ),
							self::expected_label( $order, $is_current )
						)
					);
					break;
				}

				$order->add_order_note(
					sprintf(
						/* translators: 1: amount with symbol, 2: transaction hash */
						__( 'Paymenting: payment confirmed — %1$s. Transaction: %2$s', 'paymenting-crypto-payments' ),
						self::crypto_amount( $data ),
						! empty( $data['tx_hash'] ) ? sanitize_text_field( (string) $data['tx_hash'] ) : '—'
					)
				);

				if ( self::was_underpaid( $data ) ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: received amount with symbol, 2: invoice amount with symbol */
							__( 'Paymenting: the customer sent less than the invoice (%1$s of %2$s) and the shortfall was accepted in the Paymenting panel.', 'paymenting-crypto-payments' ),
							self::crypto_amount( $data ),
							self::invoice_crypto( $data )
						)
					);
				}

				if ( ! empty( $data['was_late'] ) ) {
					$order->add_order_note( self::late_accepted_note( $data ) );
				}

				// Also accepts orders cancelled when the invoice expired.
				$order->payment_complete( ! empty( $data['tx_hash'] ) ? sanitize_text_field( (string) $data['tx_hash'] ) : '' );

				CryptoGate_Logger::log( "Order {$order->get_id()} marked as paid ({$uuid})." );
				break;

			case 'confirming':
				if ( ! $is_current ) {
					break;
				}
				self::hold(
					$order,
					sprintf(
						/* translators: %s: amount with symbol */
						__( 'Paymenting: payment of %s seen on the blockchain — waiting for network confirmations.', 'paymenting-crypto-payments' ),
						self::crypto_amount( $data )
					)
				);
				break;

			case 'underpaid':
				$note = sprintf(
					/* translators: 1: received amount with symbol, 2: invoice amount with symbol */
					__( 'Paymenting: the customer sent less than the invoice (%1$s of %2$s). Waiting for the rest; the shortfall can also be accepted in the Paymenting panel.', 'paymenting-crypto-payments' ),
					self::crypto_amount( $data ),
					self::invoice_crypto( $data )
				);
				if ( $is_current ) {
					self::hold( $order, $note );
				} else {
					$order->add_order_note( $note );
				}
				break;

			case 'late':
				$note = sprintf(
					/* translators: %s: amount with symbol */
					__( 'Paymenting: a late payment of %s arrived after the invoice expired. It is not counted yet — accept it at the current rate or refund it in the Paymenting panel.', 'paymenting-crypto-payments' ),
					self::crypto_amount( $data )
				);
				if ( $order->has_status( array( 'pending', 'cancelled', 'failed' ) ) ) {
					$order->update_status( 'on-hold', $note );
				} else {
					$order->add_order_note( $note );
				}
				break;

			case 'expired':
				if ( ! $is_current ) {
					break;
				}
				if ( (float) $received > 0 ) {
					self::hold(
						$order,
						sprintf(
							/* translators: %s: received amount with symbol */
							__( 'Paymenting: the invoice expired after a partial payment of %s. Decide in the Paymenting panel whether to accept it.', 'paymenting-crypto-payments' ),
							self::crypto_amount( $data )
						)
					);
				} elseif ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
					$order->update_status( 'cancelled', __( 'Paymenting: the invoice expired without payment.', 'paymenting-crypto-payments' ) );
				}
				break;

			case 'failed':
				if ( $is_current && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
					$order->update_status( 'failed', __( 'Paymenting: the payment failed.', 'paymenting-crypto-payments' ) );
				}
				break;

			case 'refunded':
				$order->add_order_note( __( 'Paymenting: the payment was refunded to the sender.', 'paymenting-crypto-payments' ) );
				if ( $is_current && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
					$order->update_status( 'cancelled' );
				}
				break;

			default:
				// pending / awaiting: the customer has not paid yet.
				break;
		}

		$order->update_meta_data( self::META_STATE, $state );
		if ( $is_current ) {
			$order->update_meta_data( self::META_STATUS, $status );
		}
		$order->save();
	}

	/**
	 * A new deposit to the address of a finished invoice (child payment).
	 * The order status only changes for an unpaid order whose late deposit was accepted.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $data   Payment data.
	 * @param string   $event  Event name.
	 * @param string   $status Child payment status.
	 */
	private static function apply_child( WC_Order $order, array $data, $event, $status ) {
		$amount = self::crypto_amount( $data );
		$kind   = isset( $data['deposit_kind'] ) ? sanitize_text_field( (string) $data['deposit_kind'] ) : '';
		$uuid   = isset( $data['payment_id'] ) ? sanitize_text_field( (string) $data['payment_id'] ) : '—';
		$state  = 'child|' . $uuid . '|' . $status . '|' . $event;

		// The same child state twice (a retried webhook) adds no note.
		if ( $state === $order->get_meta( self::META_STATE ) ) {
			return;
		}
		$order->update_meta_data( self::META_STATE, $state );

		if ( 'payment.late_refunded' === $event ) {
			$order->add_order_note( self::refund_note( $data ) );
			return;
		}

		if ( 'late' === $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount with symbol, 2: invoice id */
					__( 'Paymenting: a new deposit of %1$s reached this order\'s old payment address (invoice %2$s). It waits to be accepted or refunded in the Paymenting panel; the order status was not changed.', 'paymenting-crypto-payments' ),
					$amount,
					$uuid
				)
			);
			return;
		}

		if ( 'completed' !== $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: status, 2: amount with symbol */
					__( 'Paymenting: status "%1$s" received for a repeat deposit of %2$s.', 'paymenting-crypto-payments' ),
					$status,
					$amount
				)
			);
			return;
		}

		if ( 'late' === $kind && ! $order->is_paid() ) {
			$order->add_order_note( self::late_accepted_note( $data ) );
			$order->payment_complete( ! empty( $data['tx_hash'] ) ? sanitize_text_field( (string) $data['tx_hash'] ) : '' );
			CryptoGate_Logger::log( "Order {$order->get_id()} marked as paid after a late deposit was accepted." );
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: amount with symbol, 2: transaction hash */
				__( 'Paymenting: a repeat deposit of %1$s to this order\'s payment address was confirmed. Transaction: %2$s — the order status was not changed.', 'paymenting-crypto-payments' ),
				$amount,
				! empty( $data['tx_hash'] ) ? sanitize_text_field( (string) $data['tx_hash'] ) : '—'
			)
		);
	}

	/**
	 * Puts an order on hold, or only adds the note when it already is.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Note.
	 */
	private static function hold( WC_Order $order, $note ) {
		if ( $order->has_status( array( 'pending', 'failed', 'cancelled' ) ) ) {
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
		}
	}

	/**
	 * Saves the payment details shown in the order screen.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Payment data.
	 */
	private static function store_details( WC_Order $order, array $data ) {
		if ( ! empty( $data['tx_hash'] ) ) {
			$order->update_meta_data( self::META_TX_HASH, sanitize_text_field( (string) $data['tx_hash'] ) );
		}

		if ( ! empty( $data['crypto_symbol'] ) ) {
			$order->update_meta_data( self::META_CRYPTO, self::invoice_crypto( $data ) );
		}

		$received = self::received_amount( $data );
		if ( (float) $received > 0 ) {
			$order->update_meta_data( self::META_RECEIVED, $received );
		}
	}

	/**
	 * Whether a paid invoice's fiat amount matches the order.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $data       Payment data.
	 * @param bool     $is_current Whether it is the order's current invoice.
	 * @return bool
	 */
	private static function amount_matches( WC_Order $order, array $data, $is_current ) {
		if ( ! isset( $data['amount'], $data['currency'] ) || ! is_numeric( $data['amount'] ) ) {
			return true; // Nothing to compare against (older gateway versions).
		}

		$expected = self::expected( $order, $is_current );

		if ( null === $expected ) {
			return true;
		}

		if ( strtoupper( (string) $data['currency'] ) !== $expected['currency'] ) {
			return false;
		}

		$tolerance = max( 0.01, $expected['amount'] * 0.001 );

		return (float) $data['amount'] + $tolerance >= $expected['amount'];
	}

	/**
	 * The amount and currency the order should have been invoiced for.
	 *
	 * @param WC_Order $order      Order.
	 * @param bool     $is_current Whether the invoice is the order's current one.
	 * @return array|null
	 */
	private static function expected( WC_Order $order, $is_current ) {
		$amount   = $order->get_meta( self::META_AMOUNT );
		$currency = (string) $order->get_meta( self::META_CURRENCY );

		if ( $is_current && is_numeric( $amount ) && '' !== $currency ) {
			return array(
				'amount'   => (float) $amount,
				'currency' => $currency,
			);
		}

		return CryptoGate_Currency::to_gateway( $order->get_total(), $order->get_currency() );
	}

	/**
	 * "1,000 USD" label of the expected amount.
	 *
	 * @param WC_Order $order      Order.
	 * @param bool     $is_current Whether the invoice is the order's current one.
	 * @return string
	 */
	private static function expected_label( WC_Order $order, $is_current ) {
		$expected = self::expected( $order, $is_current );
		return $expected ? $expected['amount'] . ' ' . $expected['currency'] : '—';
	}

	/**
	 * "1,000 USD" label of the invoice's fiat amount.
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function fiat( array $data ) {
		return trim(
			( isset( $data['amount'] ) ? (float) $data['amount'] : '—' ) . ' '
			. ( isset( $data['currency'] ) ? sanitize_text_field( (string) $data['currency'] ) : '' )
		);
	}

	/**
	 * Whether a completed invoice was paid short and the shortfall accepted.
	 *
	 * @param array $data Payment data.
	 * @return bool
	 */
	private static function was_underpaid( array $data ) {
		if ( ! empty( $data['was_underpaid'] ) ) {
			return true;
		}

		$received = (float) self::received_amount( $data );
		$invoice  = isset( $data['amount_crypto'] ) ? (float) $data['amount_crypto'] : 0.0;

		return $received > 0 && $invoice > 0 && $received < $invoice * 0.999;
	}

	/**
	 * Amount that actually arrived on chain, as a string.
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function received_amount( array $data ) {
		return isset( $data['amount_received'] ) && is_numeric( $data['amount_received'] )
			? self::number( $data['amount_received'] )
			: '0';
	}

	/**
	 * Received amount with the symbol (the invoice amount when nothing arrived yet).
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	public static function crypto_amount( array $data ) {
		$received = self::received_amount( $data );

		if ( (float) $received <= 0 ) {
			return self::invoice_crypto( $data );
		}

		return trim( $received . ' ' . ( isset( $data['crypto_symbol'] ) ? sanitize_text_field( (string) $data['crypto_symbol'] ) : '' ) );
	}

	/**
	 * Invoice crypto amount with the symbol.
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function invoice_crypto( array $data ) {
		$amount = isset( $data['amount_crypto'] ) && is_numeric( $data['amount_crypto'] ) ? self::number( $data['amount_crypto'] ) : '—';

		return trim( $amount . ' ' . ( isset( $data['crypto_symbol'] ) ? sanitize_text_field( (string) $data['crypto_symbol'] ) : '' ) );
	}

	/**
	 * A decimal without trailing zeros ("12.50000000" → "12.5").
	 *
	 * @param mixed $value Number.
	 * @return string
	 */
	private static function number( $value ) {
		$text = (string) $value;

		if ( false !== strpos( $text, 'E' ) || false !== strpos( $text, 'e' ) ) {
			$text = sprintf( '%.10F', (float) $value );
		}

		return false !== strpos( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
	}

	/**
	 * Note for an accepted late deposit, with its value at the current rate.
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function late_accepted_note( array $data ) {
		$late     = isset( $data['late'] ) && is_array( $data['late'] ) ? $data['late'] : array();
		$fiat     = isset( $late['fiat_value'] ) && is_numeric( $late['fiat_value'] ) ? (float) $late['fiat_value'] : null;
		$currency = isset( $data['currency'] ) ? sanitize_text_field( (string) $data['currency'] ) : '';
		$invoice  = isset( $data['amount'] ) && is_numeric( $data['amount'] ) ? (float) $data['amount'] : 0.0;

		if ( null === $fiat ) {
			return __( 'Paymenting: the late payment was accepted (its current value was not reported).', 'paymenting-crypto-payments' );
		}

		$share = $invoice > 0
			? sprintf(
				/* translators: %s: percentage */
				__( '%s%% of the invoice', 'paymenting-crypto-payments' ),
				number_format_i18n( $fiat / $invoice * 100, 1 )
			)
			: __( 'share of the invoice unknown', 'paymenting-crypto-payments' );

		$by = isset( $late['accepted_by'] ) ? sanitize_text_field( (string) $late['accepted_by'] ) : '';

		return sprintf(
			/* translators: 1: fiat value, 2: currency, 3: share of the invoice, 4: rate in USD, 5: who accepted it */
			__( 'Paymenting: the late payment was accepted at the current rate — worth %1$s %2$s (%3$s). Rate: %4$s USD%5$s', 'paymenting-crypto-payments' ),
			number_format_i18n( $fiat, 2 ),
			$currency,
			$share,
			isset( $late['accept_rate_usd'] ) ? sanitize_text_field( (string) $late['accept_rate_usd'] ) : '—',
			/* translators: %s: who accepted the late payment */
			$by ? sprintf( __( ', by %s', 'paymenting-crypto-payments' ), $by ) : ''
		);
	}

	/**
	 * Note for a late deposit refunded to the sender.
	 *
	 * @param array $data Payment data.
	 * @return string
	 */
	private static function refund_note( array $data ) {
		$refund = isset( $data['refund'] ) && is_array( $data['refund'] ) ? $data['refund'] : array();
		$symbol = isset( $data['crypto_symbol'] ) ? sanitize_text_field( (string) $data['crypto_symbol'] ) : '';

		return sprintf(
			/* translators: 1: amount with symbol, 2: address, 3: refund status */
			__( 'Paymenting: the late payment is being refunded to the sender — %1$s to %2$s (status: %3$s).', 'paymenting-crypto-payments' ),
			isset( $refund['amount'] ) ? trim( self::number( $refund['amount'] ) . ' ' . $symbol ) : self::crypto_amount( $data ),
			isset( $refund['to_address'] ) ? sanitize_text_field( (string) $refund['to_address'] ) : '—',
			isset( $refund['status'] ) ? sanitize_text_field( (string) $refund['status'] ) : '—'
		);
	}
}
