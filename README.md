# BuxAPI for WooCommerce

A crypto payment gateway for WooCommerce, built on [BuxAPI](https://buxapi.com).
Your customers pay in Bitcoin, Litecoin, or USDC, USDT or DAI on Base,
Ethereum, Polygon, BNB Chain or Solana, on a hosted checkout page, and the
order is completed from a signed webhook.

There is nothing to sign up for. A BuxAPI wallet is a keypair you make in a few
seconds at [buxapi.com/create](https://buxapi.com/create). The fee is 0.5% of a
confirmed payment, with no monthly fee.

## Install

1. Download `buxapi-for-woocommerce.zip` from [buxapi.com/plugins](https://buxapi.com/plugins).
2. In WordPress: Plugins, Add New, Upload Plugin, choose the zip, activate.
3. Create a wallet at [buxapi.com/create](https://buxapi.com/create) and keep
   the private key, the webhook secret and the recovery phrase. They are shown
   once.
4. WooCommerce, Settings, Payments, BuxAPI. Paste the private key and the
   webhook secret, enable the method, save.

The plugin verifies the key against the API as you save and names the wallet it
connected to. The webhook URL is sent with every invoice, so there is nothing
to paste anywhere else.

Requires WordPress 6.0, WooCommerce 7.0 and PHP 7.4, or later.

## How a payment goes

1. The customer confirms the order. The order exists in WooCommerce first, then
   the plugin creates a BuxAPI invoice for its total.
2. The customer is sent to the hosted checkout page and pays in the coin and
   chain they prefer.
3. BuxAPI calls the store back with a signed webhook and the plugin moves the
   order.

| Event | What the plugin does |
|---|---|
| `invoice.detected` | Adds a note to the order. Seen on-chain, not yet a payment. |
| `invoice.paid` | Marks the order paid |
| `invoice.overpaid` | Marks the order paid and notes the overpayment |
| `invoice.partially_paid` | Puts the order on hold for you to review |
| `invoice.expired` | Cancels the order, unless it is already paid |

If a webhook never arrives (the site was down, a security plugin blocked the
request), the order-received page asks the API directly when the customer comes
back. It is a read, so it can only confirm what BuxAPI already considers paid.

## Good to know

- **Store currency: USD.** BuxAPI prices in USD and does no currency
  conversion, so the gateway hides itself at checkout on any other currency
  rather than charge the wrong amount.
- **A public site.** The store must be reachable from the internet so the
  webhook can be delivered.
- **Refunds.** BuxAPI has no refund endpoint. A refund is a send from your
  BuxAPI wallet to an address the customer gives you, and the refund button in
  WooCommerce says so.
- **Choosing chains.** The settings take a comma-separated list such as
  `base:usdc, solana:usdc`. Leave it empty to accept everything activated on
  your wallet.
- **High-Performance Order Storage** is supported. The plugin only touches
  orders through WooCommerce's CRUD API.
- **The amount is checked.** Before marking anything paid, the plugin compares
  what the webhook says was invoiced with what the order totals, and holds the
  order for review on a mismatch.

## This repository

This is the source of the plugin, as it ships in the archive on
[buxapi.com/plugins](https://buxapi.com/plugins). Install from that archive
rather than from GitHub's "Download ZIP", so the plugin folder keeps its name.

## About BuxAPI

[BuxAPI](https://buxapi.com) is a crypto payment gateway and API: invoices with
a hosted checkout, deposit addresses of your own, and on-chain sends, all from
a wallet that is a keypair made with one API call.

- Documentation: [buxapi.com/docs](https://buxapi.com/docs)
- The plugins for PrestaShop and OpenCart: [buxapi.com/plugins](https://buxapi.com/plugins)
- A question or a request: [buxapi.com/contact](https://buxapi.com/contact)

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
