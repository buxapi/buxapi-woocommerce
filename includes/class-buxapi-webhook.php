<?php
/**
 * Webhook receiver.
 *
 * This endpoint is public and anybody can POST to it. Everything it does is
 * gated on the signature check below, because the only thing standing between
 * a stranger and a free order is that check.
 *
 * @package BuxAPI_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class BuxAPI_Webhook {

	/**
	 * Reject a delivery whose timestamp is further than this from now, in
	 * either direction. Without it a signature captured from a log stays valid
	 * forever and can be replayed.
	 */
	const TOLERANCE_SECONDS = 300;

	/** How long a processed delivery id is remembered, for deduplication. */
	const DEDUPE_TTL = 7 * DAY_IN_SECONDS;

	public static function init() {
		// WooCommerce's own API router: /?wc-api=buxapi. No rewrite rules to
		// flush, and it works on every permalink configuration.
		add_action( 'woocommerce_api_buxapi', array( __CLASS__, 'handle' ) );
	}

	public static function endpoint_url() {
		return add_query_arg( 'wc-api', 'buxapi', home_url( '/' ) );
	}

	public static function handle() {
		$gateway = self::gateway();
		if ( ! $gateway ) {
			self::respond( 500, 'gateway unavailable' );
		}

		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			self::respond( 405, 'method not allowed' );
		}

		// Raw, exactly as received. json_decode then re-encode would change the
		// bytes (key order, spacing, unicode escapes) and no signature over the
		// result could ever match.
		$raw = file_get_contents( 'php://input' );
		if ( false === $raw || '' === $raw ) {
			self::respond( 400, 'empty body' );
		}

		$secret = trim( (string) $gateway->get_option( 'webhook_secret' ) );
		if ( '' === $secret ) {
			$gateway->log( 'webhook rejected: no webhook secret configured' );
			self::respond( 500, 'not configured' );
		}

		$signature = self::header( 'HTTP_X_BUXAPI_SIGNATURE' );
		if ( ! self::verify( $raw, $signature, $secret ) ) {
			$gateway->log( 'webhook rejected: signature did not verify' );
			// Deliberately vague, and deliberately not 200: an attacker learns
			// nothing, and a real delivery that fails here is retried.
			self::respond( 401, 'bad signature' );
		}

		$event    = self::header( 'HTTP_X_BUXAPI_EVENT' );
		$delivery = self::header( 'HTTP_X_BUXAPI_DELIVERY' );
		$payload  = json_decode( $raw, true );

		if ( ! is_array( $payload ) ) {
			self::respond( 400, 'malformed payload' );
		}

		// Deliveries are retried up to seven times and the same event can
		// legitimately arrive twice. Recording the id and skipping repeats
		// keeps payment_complete() from running twice on one order.
		if ( '' !== $delivery ) {
			$key = 'buxapi_dlv_' . md5( $delivery );
			if ( get_transient( $key ) ) {
				$gateway->log( 'webhook ' . $delivery . ' already handled, skipping' );
				self::respond( 200, 'duplicate' );
			}
			set_transient( $key, 1, self::DEDUPE_TTL );
		}

		$gateway->log( 'webhook ' . $event . ' delivery ' . $delivery . ' invoice ' . ( isset( $payload['id'] ) ? $payload['id'] : '?' ) );

		$order = self::find_order( $payload );
		if ( ! $order ) {
			// 200, not 404. The order genuinely does not exist here (deleted,
			// or a different store on the same wallet) and retrying for 33
			// hours will not change that.
			self::respond( 200, 'no matching order' );
		}

		self::apply( $order, $event, $payload, $gateway );
		self::respond( 200, 'ok' );
	}

	/**
	 * Constant-time signature verification.
	 *
	 * Header format: t=<unix seconds>,v1=<hmac sha256 hex>
	 * Signed value:  "<t>.<raw body>"
	 *
	 * @param string $raw
	 * @param string $header
	 * @param string $secret
	 * @return bool
	 */
	public static function verify( $raw, $header, $secret ) {
		if ( '' === $header ) {
			return false;
		}

		$parts = array();
		foreach ( explode( ',', $header ) as $piece ) {
			$bits = explode( '=', trim( $piece ), 2 );
			if ( 2 === count( $bits ) ) {
				$parts[ trim( $bits[0] ) ] = trim( $bits[1] );
			}
		}

		if ( empty( $parts['t'] ) || empty( $parts['v1'] ) ) {
			return false;
		}

		$timestamp = (int) $parts['t'];
		if ( abs( time() - $timestamp ) > self::TOLERANCE_SECONDS ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw, $secret );

		// hash_equals, never ===. A short-circuiting comparison leaks how much
		// of the signature was correct through its timing, which is enough to
		// forge one byte at a time.
		return hash_equals( $expected, $parts['v1'] );
	}

	/**
	 * Locate the order this invoice belongs to.
	 *
	 * The WooCommerce order id travels in the invoice metadata, so the common
	 * path is a direct lookup with no meta query at all. The stored invoice id
	 * is then compared, so a payload naming someone else's order cannot move it.
	 *
	 * @param array $payload
	 * @return WC_Order|null
	 */
	private static function find_order( $payload ) {
		$invoice_id = isset( $payload['id'] ) ? (string) $payload['id'] : '';
		if ( '' === $invoice_id ) {
			return null;
		}

		if ( ! empty( $payload['metadata']['order_id'] ) ) {
			$order = wc_get_order( (int) $payload['metadata']['order_id'] );
			if ( $order && $order->get_meta( BuxAPI_Gateway::META_INVOICE_ID ) === $invoice_id ) {
				return $order;
			}
		}

		// Fallback for an invoice created before metadata carried the id, or
		// one whose metadata was stripped. meta_query works on both the legacy
		// post storage and HPOS.
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_query' => array(
					array(
						'key'     => BuxAPI_Gateway::META_INVOICE_ID,
						'value'   => $invoice_id,
						'compare' => '=',
					),
				),
			)
		);

		return ( is_array( $orders ) && ! empty( $orders[0] ) ) ? $orders[0] : null;
	}

	/**
	 * Move the order, once, according to the event.
	 *
	 * @param WC_Order        $order
	 * @param string          $event
	 * @param array           $payload
	 * @param BuxAPI_Gateway  $gateway
	 */
	private static function apply( $order, $event, $payload, $gateway ) {
		$status = isset( $payload['status'] ) ? (string) $payload['status'] : '';
		$order->update_meta_data( BuxAPI_Gateway::META_STATUS, $status );
		if ( isset( $payload['received'] ) && is_array( $payload['received'] ) ) {
			$order->update_meta_data( BuxAPI_Gateway::META_RECEIVED, wp_json_encode( $payload['received'] ) );
		}

		switch ( $event ) {
			case 'invoice.paid':
			case 'invoice.overpaid':
				if ( $order->is_paid() ) {
					$order->save();
					return;
				}

				// The invoice was created from this order's total. If the two
				// disagree the invoice is not this order's, whatever the
				// metadata says, and completing it would ship goods for a
				// price nobody agreed to.
				$expected = (int) round( (float) $order->get_total() * 100 );
				$invoiced = isset( $payload['amount'] ) ? (int) $payload['amount'] : 0;
				if ( $invoiced > 0 && $invoiced !== $expected ) {
					$order->update_status(
						'on-hold',
						sprintf(
							/* translators: 1: invoiced cents, 2: expected cents. */
							__( 'BuxAPI reported payment of %1$d cents but this order totals %2$d cents. Held for review.', 'buxapi-for-woocommerce' ),
							$invoiced,
							$expected
						)
					);
					$order->save();
					return;
				}

				$note = sprintf(
					/* translators: 1: invoice id, 2: what was received. */
					__( 'BuxAPI invoice %1$s paid. Received: %2$s', 'buxapi-for-woocommerce' ),
					isset( $payload['id'] ) ? $payload['id'] : '',
					self::describe_received( $payload )
				);
				if ( 'invoice.overpaid' === $event ) {
					$note .= ' ' . __( 'The customer overpaid. Refund the difference manually if you wish.', 'buxapi-for-woocommerce' );
				}
				$order->add_order_note( $note );

				// payment_complete() records the transaction, reduces stock and
				// picks processing or completed by what is in the order.
				$order->payment_complete( isset( $payload['id'] ) ? $payload['id'] : '' );

				$forced = $gateway->get_option( 'status_paid', 'default' );
				if ( 'default' !== $forced ) {
					$order->update_status( $forced );
				}
				$order->save();
				return;

			case 'invoice.detected':
				// Seen on-chain, not yet confirmed and not yet credited. A note
				// only: this is information, not payment.
				$order->add_order_note(
					__( 'BuxAPI has seen a payment on-chain. Waiting for confirmation.', 'buxapi-for-woocommerce' )
				);
				$order->save();
				return;

			case 'invoice.partially_paid':
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: %s: what was received so far. */
						__( 'BuxAPI: the customer underpaid. Received so far: %s', 'buxapi-for-woocommerce' ),
						self::describe_received( $payload )
					)
				);
				$order->save();
				return;

			case 'invoice.expired':
				if ( $order->is_paid() ) {
					$order->save();
					return;
				}
				$order->update_status(
					'cancelled',
					__( 'BuxAPI invoice expired without payment.', 'buxapi-for-woocommerce' )
				);
				$order->save();
				return;

			default:
				$gateway->log( 'unhandled event ' . $event );
				$order->save();
		}
	}

	/**
	 * "49990000 base:usdc" from the received map, for the order note.
	 *
	 * Deliberately raw units: converting would need per-chain decimals, and a
	 * wrong conversion in an audit note is worse than an exact raw figure.
	 *
	 * @param array $payload
	 * @return string
	 */
	private static function describe_received( $payload ) {
		if ( empty( $payload['received'] ) || ! is_array( $payload['received'] ) ) {
			return __( 'nothing recorded', 'buxapi-for-woocommerce' );
		}
		$parts = array();
		foreach ( $payload['received'] as $pair => $amount ) {
			$parts[] = $amount . ' ' . $pair;
		}
		return implode( ', ', $parts );
	}

	private static function header( $key ) {
		return isset( $_SERVER[ $key ] ) ? trim( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/** @return BuxAPI_Gateway|null */
	private static function gateway() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways['buxapi'] ) ? $gateways['buxapi'] : null;
	}

	private static function respond( $code, $message ) {
		status_header( $code );
		header( 'Content-Type: application/json' );
		echo wp_json_encode( array( 'message' => $message ) );
		exit;
	}
}
