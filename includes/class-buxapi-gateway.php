<?php
/**
 * The WooCommerce payment gateway.
 *
 * @package BuxAPI_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class BuxAPI_Gateway extends WC_Payment_Gateway {

	/**
	 * BuxAPI prices invoices in USD cents and has no foreign exchange of any
	 * kind. A store selling in EUR that sent its total here would be charging
	 * the euro figure as dollars, silently, on every order. So the gateway
	 * refuses to appear at checkout unless the store currency is USD, and says
	 * why on its settings screen.
	 */
	const REQUIRED_CURRENCY = 'USD';

	/** Order meta keys. */
	const META_INVOICE_ID = '_buxapi_invoice_id';
	const META_STATUS     = '_buxapi_invoice_status';
	const META_RECEIVED   = '_buxapi_received';

	public function __construct() {
		$this->id                 = 'buxapi';
		$this->method_title       = __( 'BuxAPI', 'buxapi-for-woocommerce' );
		$this->method_description = __(
			'Accept Bitcoin, Litecoin, ETH, BNB, SOL, and USDC, USDT and DAI on Base, Ethereum, Polygon, BNB Chain and Solana. The customer is sent to a hosted checkout page and the order is completed from a signed webhook.',
			'buxapi-for-woocommerce'
		);
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			array( $this, 'process_admin_options' )
		);
	}

	/**
	 * Hide the gateway at checkout when it cannot work correctly.
	 *
	 * Being unavailable is the right failure: a gateway that is visible but
	 * broken costs a sale AND the customer's patience, and one that is visible
	 * and silently wrong about the currency costs real money.
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}
		if ( self::REQUIRED_CURRENCY !== get_woocommerce_currency() ) {
			return false;
		}
		if ( '' === trim( (string) $this->get_option( 'secret_key' ) ) ) {
			return false;
		}
		if ( '' === trim( (string) $this->get_option( 'webhook_secret' ) ) ) {
			// Without the webhook secret no delivery can be verified, so no
			// order could ever be marked paid. Better to not take the payment.
			return false;
		}
		return parent::is_available();
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'buxapi-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable BuxAPI', 'buxapi-for-woocommerce' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'       => __( 'Title', 'buxapi-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What the customer sees at checkout.', 'buxapi-for-woocommerce' ),
				'default'     => __( 'Cryptocurrency', 'buxapi-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'       => __( 'Description', 'buxapi-for-woocommerce' ),
				'type'        => 'textarea',
				'default'     => __( 'Pay with Bitcoin, Litecoin, or USDC, USDT or DAI on Base, Ethereum, Polygon, BNB Chain or Solana.', 'buxapi-for-woocommerce' ),
			),
			'credentials'    => array(
				'title'       => __( 'Credentials', 'buxapi-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: link to wallet creation. */
					__( 'From the response when you created your wallet. No account or email is involved. %s', 'buxapi-for-woocommerce' ),
					'<a href="https://buxapi.com/create" target="_blank" rel="noopener">' . esc_html__( 'Create a wallet', 'buxapi-for-woocommerce' ) . '</a>'
				),
			),
			'secret_key'     => array(
				'title'       => __( 'Private key', 'buxapi-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your bux_sec_... key. It authenticates every API call, so treat it like a password. Never your recovery phrase.', 'buxapi-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'buxapi-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'The whsec_... value from wallet creation. Used to verify that a webhook really came from BuxAPI.', 'buxapi-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_url'    => array(
				'title'       => __( 'Your webhook URL', 'buxapi-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					'<code>%s</code><br><span class="description">%s</span>',
					esc_html( BuxAPI_Webhook::endpoint_url() ),
					esc_html__( 'This is sent with every invoice, so there is nothing to paste anywhere. It must be reachable from the public internet.', 'buxapi-for-woocommerce' )
				),
			),
			'behaviour'      => array(
				'title' => __( 'Behaviour', 'buxapi-for-woocommerce' ),
				'type'  => 'title',
			),
			'accepted_pairs' => array(
				'title'       => __( 'Accepted chains and tokens', 'buxapi-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Comma-separated, for example: base:usdc, solana:usdc, polygon:usdt. Leave empty to accept everything activated on your wallet, which is the usual choice.', 'buxapi-for-woocommerce' ),
				'default'     => '',
				'placeholder' => 'base:usdc, solana:usdc',
			),
			'expires_in'     => array(
				'title'       => __( 'Payment window (seconds)', 'buxapi-for-woocommerce' ),
				'type'        => 'number',
				'description' => __( 'How long the quoted amount stays valid. Between 60 and 86400. The API refuses any value above 3600 when the invoice accepts a volatile coin such as BTC, LTC, ETH, BNB or SOL, so a longer window will make those checkouts fail. Only go above 3600 if your accepted pairs are stablecoin-only.', 'buxapi-for-woocommerce' ),
				'default'     => '1200',
				'custom_attributes' => array(
					'min' => '60',
					'max' => '86400',
				),
			),
			'status_paid'    => array(
				'title'       => __( 'Status when paid', 'buxapi-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Leave on the default unless you ship manually. The default marks the order paid and lets WooCommerce decide between processing and completed.', 'buxapi-for-woocommerce' ),
				'default'     => 'default',
				'options'     => array(
					'default'   => __( 'WooCommerce default (recommended)', 'buxapi-for-woocommerce' ),
					'processing' => __( 'Processing', 'buxapi-for-woocommerce' ),
					'completed' => __( 'Completed', 'buxapi-for-woocommerce' ),
				),
			),
			'advanced'       => array(
				'title' => __( 'Advanced', 'buxapi-for-woocommerce' ),
				'type'  => 'title',
			),
			'api_base'       => array(
				'title'       => __( 'API base URL', 'buxapi-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Only change this if you were told to.', 'buxapi-for-woocommerce' ),
				'default'     => BuxAPI_Client::DEFAULT_BASE_URL,
			),
			'debug'          => array(
				'title'       => __( 'Debug log', 'buxapi-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log API calls and webhooks to the WooCommerce log', 'buxapi-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'WooCommerce, Status, Logs. Keys and signatures are never written to it.', 'buxapi-for-woocommerce' ),
			),
		);
	}

	/**
	 * Warn on the settings screen about the two things that silently prevent
	 * this gateway from working.
	 */
	public function admin_options() {
		if ( self::REQUIRED_CURRENCY !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-error inline"><p>';
			printf(
				/* translators: %s: the store's configured currency code. */
				esc_html__( 'Your store currency is %s. BuxAPI prices invoices in USD and does no currency conversion, so the gateway will stay hidden at checkout until the store currency is USD.', 'buxapi-for-woocommerce' ),
				esc_html( get_woocommerce_currency() )
			);
			echo '</p></div>';
		}

		if ( ! is_ssl() && 'yes' === $this->get_option( 'enabled' ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			esc_html_e( 'This site is not served over HTTPS. Webhook deliveries and customer redirects should not travel in the clear.', 'buxapi-for-woocommerce' );
			echo '</p></div>';
		}

		parent::admin_options();
	}

	/**
	 * Validate the credentials when they are saved.
	 *
	 * A wrong key discovered here costs the merchant ten seconds. Discovered at
	 * checkout, it costs a customer.
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		$key = trim( (string) $this->get_option( 'secret_key' ) );
		if ( '' === $key ) {
			return $saved;
		}

		$client = new BuxAPI_Client( $key, $this->get_option( 'api_base' ) );
		$wallet = $client->get_wallet();

		if ( is_wp_error( $wallet ) ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: error message from the API. */
					__( 'BuxAPI rejected those credentials: %s', 'buxapi-for-woocommerce' ),
					$wallet->get_error_message()
				)
			);
			return $saved;
		}

		$public_key = isset( $wallet['public_key'] ) ? $wallet['public_key'] : '';
		WC_Admin_Settings::add_message(
			sprintf(
				/* translators: %s: the wallet public key. */
				__( 'Connected to BuxAPI wallet %s.', 'buxapi-for-woocommerce' ),
				$public_key
			)
		);

		return $saved;
	}

	/**
	 * Create the invoice and send the customer to the hosted checkout.
	 *
	 * @param int $order_id
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		// Guard the currency again here rather than trusting is_available().
		// A gateway can be selected through the Store API or a stale cached
		// checkout, and charging a euro total as dollars must not be reachable
		// by any path.
		if ( self::REQUIRED_CURRENCY !== $order->get_currency() ) {
			wc_add_notice(
				__( 'This payment method is not available for orders in this currency.', 'buxapi-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		// wc_format_decimal to 2 places, then to an integer number of cents.
		// Multiplying a float by 100 and casting is how 19.99 becomes 1998.
		$cents = (int) round( (float) $order->get_total() * 100 );
		if ( $cents <= 0 ) {
			wc_add_notice( __( 'This order has no payable total.', 'buxapi-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$client = new BuxAPI_Client( $this->get_option( 'secret_key' ), $this->get_option( 'api_base' ) );

		$invoice = $client->create_invoice(
			array(
				'amount_cents' => $cents,
				// Prefixed with the site URL host so two stores sharing one
				// BuxAPI wallet cannot collide on order number 1000.
				'order_id'     => $this->order_reference( $order ),
				'success_url'  => $order->get_checkout_order_received_url(),
				'cancel_url'   => $order->get_cancel_order_url_raw(),
				'webhook_url'  => BuxAPI_Webhook::endpoint_url(),
				'accepted'     => $this->accepted_pairs(),
				'expires_in'   => (int) $this->get_option( 'expires_in', 1200 ),
				'metadata'     => array(
					'source'       => 'woocommerce',
					'order_id'     => (string) $order->get_id(),
					'order_number' => (string) $order->get_order_number(),
					'site'         => home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $invoice ) ) {
			$this->log( 'invoice creation failed for order ' . $order->get_id() . ': ' . $invoice->get_error_message() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message. */
					__( 'BuxAPI could not create an invoice: %s', 'buxapi-for-woocommerce' ),
					$invoice->get_error_message()
				)
			);
			wc_add_notice(
				__( 'We could not start the crypto payment. Please try again, or choose another payment method.', 'buxapi-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		if ( empty( $invoice['checkout_url'] ) || empty( $invoice['id'] ) ) {
			$this->log( 'invoice response missing checkout_url for order ' . $order->get_id() );
			wc_add_notice( __( 'We could not start the crypto payment. Please try again.', 'buxapi-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( self::META_INVOICE_ID, $invoice['id'] );
		$order->update_meta_data( self::META_STATUS, isset( $invoice['status'] ) ? $invoice['status'] : 'pending' );
		$order->update_status(
			'pending',
			sprintf(
				/* translators: %s: BuxAPI invoice id. */
				__( 'BuxAPI invoice %s created. Waiting for payment.', 'buxapi-for-woocommerce' ),
				$invoice['id']
			)
		);
		$order->save();

		// Empty the cart now. The customer is leaving the site and a cart still
		// full when they come back is a second order waiting to happen.
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $invoice['checkout_url'],
		);
	}

	/**
	 * BuxAPI has no refund endpoint: a refund is a send from your wallet to the
	 * customer's address, which the plugin cannot do on your behalf because it
	 * has no address to send to. Returning false leaves WooCommerce's refund
	 * button working for bookkeeping without claiming money moved.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return new WP_Error(
			'buxapi_no_refunds',
			__( 'Crypto payments cannot be refunded automatically. Send the refund from your BuxAPI wallet to the customer address, then record it here as a manual refund.', 'buxapi-for-woocommerce' )
		);
	}

	/**
	 * A reference that is unique across stores sharing one wallet.
	 *
	 * @param WC_Order $order
	 * @return string
	 */
	public function order_reference( $order ) {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$host = $host ? preg_replace( '/[^a-z0-9.-]/i', '', $host ) : 'wc';
		// The API caps order_id at 100 characters.
		return substr( 'wc_' . $host . '_' . $order->get_id(), 0, 100 );
	}

	/** @return array */
	private function accepted_pairs() {
		$raw = trim( (string) $this->get_option( 'accepted_pairs' ) );
		if ( '' === $raw ) {
			return array();
		}
		$pairs = array_filter( array_map( 'trim', explode( ',', strtolower( $raw ) ) ) );
		// Anything not shaped like chain:token is dropped rather than sent: the
		// API would reject the whole invoice for one bad entry.
		return array_values( array_filter( $pairs, function ( $pair ) {
			return (bool) preg_match( '/^[a-z0-9]+:[a-z0-9]+$/', $pair );
		} ) );
	}

	public function log( $message ) {
		if ( 'yes' !== $this->get_option( 'debug' ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->info( $message, array( 'source' => 'buxapi' ) );
	}
}
