# Busha Pay for WooCommerce

Busha Pay for WooCommerce lets your store create Busha payment requests directly from checkout and show the payment instructions on the WooCommerce order-received page.

## What Changed In 2.0.0

- Replaced the legacy Busha Pay `charges` flow with the current payment-request flow from `docs.busha.io`.
- Added sandbox/live public key settings.
- Added webhook-based payment confirmation with API retrieval fallback.
- Added configurable customer-selectable payment options.
- Added Cart and Checkout Blocks compatibility.

## Installation

1. Copy the plugin into your `/wp-content/plugins/` directory.
2. Activate the plugin in `Plugins`.
3. Go to `WooCommerce > Settings > Payments > Busha`.

## Configuration

### Sandbox Mode

Enable `Sandbox mode` if you want the plugin to use Busha sandbox credentials.

### API Keys

Provide:

- `Sandbox Public API Key`
- `Sandbox Webhook Secret`
- `Live Public API Key`
- `Live Webhook Secret`

The plugin uses the current Busha payment-request endpoints:

- Sandbox: `https://api.sandbox.busha.so`
- Live: `https://api.busha.io`

Create and retrieve payment requests through:

- `POST /v1/payments/requests`
- `GET /v1/payments/requests/{id}`

### Webhook URL

Register this WooCommerce webhook URL in Busha:

`https://your-store.example/?wc-api=WC_Gateway_Busha`

### Payment Options

Configure one option per line using this format:

`Label|Source Currency|Network|Target Currency`

Example:

```text
USDT (TRON)|USDT|TRX|USDT
USDC (Ethereum)|USDC|ETH|USDC
BTC|BTC|BTC|BTC
```

Customers will choose from these options at checkout.

## Checkout Flow

1. The customer selects a Busha payment option.
2. The plugin creates a Busha payment request for the WooCommerce order total.
3. The customer is redirected to the WooCommerce order-received page.
4. The page shows the Busha amount, network, payment address, status, and expiry.
5. Busha confirms the payment through webhooks, with API retrieval as a fallback.

## Status Handling

- `pending` and `processing` keep the order `on-hold`
- `completed` marks the order paid
- `expired` and `cancelled` cancel the order
- `failed` marks the order failed

## Notes

- Legacy `_busha_charge_id` order metadata is still displayed for old orders.
- End-to-end validation requires working Busha sandbox credentials and webhook delivery to your WooCommerce store.
