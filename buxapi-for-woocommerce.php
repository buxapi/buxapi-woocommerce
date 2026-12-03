<?php
/**
 * Plugin Name: BuxAPI for WooCommerce
 * Plugin URI:  https://buxapi.com/plugins
 * Description: Accept Bitcoin, Litecoin, and USDC, USDT and DAI on Base, Ethereum, Polygon, BNB Chain and Solana. Nothing to sign up for, 0.5% per payment.
 * Version:     1.0.0
 * Author:      BuxAPI
 * Author URI:  https://buxapi.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: buxapi-for-woocommerce
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.4
 *
 * @package BuxAPI_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'BUXAPI_WC_VERSION', '1.0.0' );
define( 'BUXAPI_WC_FILE', __FILE__ );

/**
 * Declare High-Performance Order Storage compatibility.
 *
 * Without this WooCommerce shows the store a compatibility warning and refuses
 * to enable HPOS while the plugin is active. The plugin reads and writes orders
 * only through the CRUD API (wc_get_order, get_meta, update_meta_data,
 * wc_get_orders), which is what makes the claim true. Do not add a direct query
 * against the posts or postmeta tables without removing this.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				BUXAPI_WC_FILE,
				true
			);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				BUXAPI_WC_FILE,
				false
			);
		}
	}
);

/**
 * Boot once WooCommerce itself has loaded.
 *
 * The gateway extends WC_Payment_Gateway, so it cannot even be declared before
 * WooCommerce exists. Loading on plugins_loaded and checking for the class is
 * what stops a fatal error when WooCommerce is deactivated.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>';
					esc_html_e(
						'BuxAPI for WooCommerce needs WooCommerce to be installed and active.',
						'buxapi-for-woocommerce'
					);
					echo '</p></div>';
				}
			);
			return;
		}

		require_once __DIR__ . '/includes/class-buxapi-client.php';
		require_once __DIR__ . '/includes/class-buxapi-gateway.php';
		require_once __DIR__ . '/includes/class-buxapi-webhook.php';

		BuxAPI_Webhook::init();

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'BuxAPI_Gateway';
				return $gateways;
			}
		);
	}
);

/**
 * Settings link on the plugins list.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=buxapi' );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'buxapi-for-woocommerce' ) . '</a>'
		);
		return $links;
	}
);

/**
 * Safety net on the order-received page.
 *
 * The webhook is the authority, but it can fail to arrive: the site was down
 * for the retry window, a security plugin blocked the POST, the endpoint sat
 * behind HTTP auth on a staging domain. When that happens the customer has paid
 * and the order says pending, which is the single worst state to be in.
 *
 * So when a returning customer lands on a BuxAPI order that is still unpaid,
 * ask the API directly. This is a read: it cannot mark anything paid that
 * BuxAPI does not already consider paid.
 */
add_action(
	'woocommerce_thankyou_buxapi',
	function ( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}

		$invoice_id = $order->get_meta( BuxAPI_Gateway::META_INVOICE_ID );
		if ( ! $invoice_id ) {
			return;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( empty( $gateways['buxapi'] ) ) {
			return;
		}
		$gateway = $gateways['buxapi'];

		$client  = new BuxAPI_Client( $gateway->get_option( 'secret_key' ), $gateway->get_option( 'api_base' ) );
		$invoice = $client->get_invoice( $invoice_id );

		if ( is_wp_error( $invoice ) || empty( $invoice['status'] ) ) {
			return;
		}

		if ( in_array( $invoice['status'], array( 'paid', 'overpaid' ), true ) ) {
			$expected = (int) round( (float) $order->get_total() * 100 );
			$invoiced = isset( $invoice['amount'] ) ? (int) $invoice['amount'] : 0;
			if ( $invoiced > 0 && $invoiced !== $expected ) {
				return;
			}

			$order->add_order_note(
				__( 'Payment confirmed by polling BuxAPI from the order-received page. The webhook had not arrived.', 'buxapi-for-woocommerce' )
			);
			$order->payment_complete( $invoice_id );
			$order->save();
			$gateway->log( 'order ' . $order_id . ' completed from thankyou poll (webhook missing)' );
			return;
		}

		echo '<p class="woocommerce-info">';
		esc_html_e(
			'We have not seen your payment confirm yet. This page updates once it does, and you will get an email. Confirmation usually takes under a minute.',
			'buxapi-for-woocommerce'
		);
		echo '</p>';
	}
);
