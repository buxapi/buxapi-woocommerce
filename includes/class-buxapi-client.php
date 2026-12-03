<?php
/**
 * Thin HTTP client for the BuxAPI REST API.
 *
 * Everything that talks to buxapi.com goes through here, so there is one place
 * that knows the base URL, one place that attaches the bearer token, and one
 * place that decides what an error looks like.
 *
 * @package BuxAPI_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class BuxAPI_Client {

	/** Default API origin. Overridable in settings for staging. */
	const DEFAULT_BASE_URL = 'https://buxapi.com';

	/**
	 * Requests are given 30 seconds. Invoice creation waits on a live price
	 * quote, so the usual 5-second default is long enough to fail on a slow
	 * day and leave the shopper looking at a generic checkout error.
	 */
	const TIMEOUT = 30;

	/** @var string */
	private $base_url;

	/** @var string bux_sec_... private key, used as the bearer token. */
	private $secret_key;

	public function __construct( $secret_key, $base_url = '' ) {
		$this->secret_key = trim( (string) $secret_key );
		$base_url         = trim( (string) $base_url );
		$this->base_url   = untrailingslashit( '' !== $base_url ? $base_url : self::DEFAULT_BASE_URL );
	}

	/**
	 * Create an invoice.
	 *
	 * order_id is unique per wallet on the BuxAPI side. Sending one that
	 * already exists returns HTTP 200 with the ORIGINAL invoice and
	 * idempotent_replay: true, rather than creating a second one. That is what
	 * makes a shopper who abandons checkout and comes back land on the same
	 * payment page instead of a new one, and it is why the plugin does not need
	 * its own duplicate guard.
	 *
	 * @param array $args amount_cents, order_id, success_url, cancel_url, webhook_url, metadata, accepted, expires_in.
	 * @return array|WP_Error Decoded invoice, or WP_Error.
	 */
	public function create_invoice( array $args ) {
		$body = array(
			'amount'   => (int) $args['amount_cents'],
			'currency' => 'usd',
		);

		foreach ( array( 'order_id', 'success_url', 'cancel_url', 'webhook_url' ) as $key ) {
			if ( ! empty( $args[ $key ] ) ) {
				$body[ $key ] = $args[ $key ];
			}
		}

		if ( ! empty( $args['accepted'] ) && is_array( $args['accepted'] ) ) {
			$body['accepted'] = array_values( $args['accepted'] );
		}

		if ( ! empty( $args['expires_in'] ) ) {
			$body['expires_in'] = (int) $args['expires_in'];
		}

		if ( ! empty( $args['metadata'] ) && is_array( $args['metadata'] ) ) {
			$body['metadata'] = $args['metadata'];
		}

		return $this->request( 'POST', '/v1/invoices', $body );
	}

	/**
	 * Read an invoice back.
	 *
	 * Used by the order-received page as a safety net: if the webhook has not
	 * arrived (endpoint was down, firewall blocked it, event is still queued),
	 * this is what stops an order the customer has already paid for from
	 * sitting on pending forever.
	 *
	 * @param string $invoice_id
	 * @return array|WP_Error
	 */
	public function get_invoice( $invoice_id ) {
		return $this->request( 'GET', '/v1/invoices/' . rawurlencode( $invoice_id ) );
	}

	/**
	 * Fetch the wallet, to prove the key works.
	 *
	 * Called when settings are saved so a mistyped key is caught then, by the
	 * person who typed it, rather than at checkout by a customer.
	 *
	 * @return array|WP_Error
	 */
	public function get_wallet() {
		return $this->request( 'GET', '/v1/wallet' );
	}

	/**
	 * @param string     $method
	 * @param string     $path
	 * @param array|null $body
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null ) {
		if ( '' === $this->secret_key ) {
			return new WP_Error(
				'buxapi_no_key',
				__( 'No BuxAPI private key is configured.', 'buxapi-for-woocommerce' )
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->secret_key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'BuxAPI-WooCommerce/' . BUXAPI_WC_VERSION . '; ' . home_url( '/' ),
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . $path, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$parsed = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			if ( ! is_array( $parsed ) ) {
				return new WP_Error(
					'buxapi_bad_response',
					__( 'BuxAPI returned a response that could not be read.', 'buxapi-for-woocommerce' )
				);
			}
			return $parsed;
		}

		// The API's error shape is { error: { code, message } }. Surfacing its
		// message verbatim matters: "Minimum invoice amount is 100 cents" tells
		// the merchant exactly what to change, where "payment failed" does not.
		$code    = isset( $parsed['error']['code'] ) ? $parsed['error']['code'] : 'buxapi_http_' . $status;
		$message = isset( $parsed['error']['message'] )
			? $parsed['error']['message']
			: sprintf(
				/* translators: %d: HTTP status code. */
				__( 'BuxAPI returned HTTP %d.', 'buxapi-for-woocommerce' ),
				$status
			);

		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
