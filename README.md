<p align="center">
  <img src="docs/banner-1544x500.png" alt="Hookvigil for WooCommerce" width="100%">
</p>

# Hookvigil – Webhook Monitor & Alerts for WooCommerce

Email, Telegram or Slack alerts for failed and disabled webhooks and stuck background tasks, with lists of missed orders, products and customers and a button to resend each.

**[Get it from the WordPress plugin directory →](https://wordpress.org/plugins/hookvigil-for-woocommerce/)**

WooCommerce sends orders, products and customers to other systems — ERPs, CRMs, accounting, fulfilment, Zapier, Make, n8n — through webhooks. When the receiving system fails several times in a row, **WooCommerce silently disables the webhook**: no notice, no retries. Orders keep coming in but stop reaching the other system until someone notices days later. Hookvigil tells you within minutes and shows you what to fix.

## Features

- **Early alert** — after 3 failed deliveries in a row (you choose the number), while the webhook is still active, and a notice when deliveries work again.
- **Alert when a webhook is disabled** — email, Telegram or Slack, with the webhook, receiving host, readable last error and the number of orders, products or customers missed so far. One alert per problem, a daily reminder while it stays broken, and a notice when it recovers.
- **Missed orders, products and customers** — everything whose delivery failed and everything created or updated while the webhook was disabled, with links and a CSV download. Customers are shown by number only.
- **Resend what was missed** — a "Send again" button next to every missed order, product and customer: a manual retry of the failed delivery. One at a time, with a confirmation, a warning about duplicates and the answer of the receiver, so you stay in control of every resend.
- **Re-enable and reset** — clears the failure counter WooCommerce keeps, so one new error does not disable the webhook again.
- **Webhook health** — status, last successful delivery, failure streak, recent volume and last error for every webhook, on desktop and phone.
- **Stuck queue warning** — an alert when deliveries are overdue because the background queue stopped.
- **Background tasks of every plugin** — emails, syncs, subscription renewals and imports run through the same Action Scheduler queue. The Health screen shows overdue and failed tasks with the five hooks that have the most, and you get one alert when they pile up (5 tasks by default) and a notice when the queue runs on time again.

It works with the webhooks you already have. Nothing to reconfigure, no third-party monitoring service.

## Screenshots

| Webhook health | Outage and missed orders |
|---|---|
| <img src="docs/webhook-health.png" alt="Webhook health"> | <img src="docs/outage-missed-orders.png" alt="Outage and missed orders"> |
| **Alerts and settings** | **Email alert** |
| <img src="docs/alerts-settings.png" alt="Alerts and settings"> | <img src="docs/email-alert.png" alt="Email alert"> |
| **Outage and missed products** | |
| <img src="docs/outage-missed-products.png" alt="Outage and missed products"> | |

## Requirements

WordPress 6.5+, WooCommerce 9.0+, PHP 7.4+. High-Performance Order Storage (HPOS) and the Cart and Checkout blocks are supported.

## Privacy

Only delivery metadata is stored (webhook ID, topic, resource ID, status or error code, duration and time), for 7 days by default. The IDs of the undelivered orders, products and customers of an outage are kept until 30 days after it ends. Request and response bodies are never stored. The only outgoing requests are the alerts you configure (email through your site's mail setup, the Telegram Bot API and your Slack incoming webhook) and the orders, products and customers you choose to send again. No tracking, no telemetry.

## Install

In WordPress go to **Plugins → Add New**, search for **Hookvigil**, then install and activate it. WordPress will offer updates automatically. The plugin page is [wordpress.org/plugins/hookvigil-for-woocommerce](https://wordpress.org/plugins/hookvigil-for-woocommerce/).

To install manually, download `hookvigil-for-woocommerce.zip` from the [latest release](https://github.com/Uniano-Dev/hookvigil-for-woocommerce/releases/latest) and upload it in **Plugins → Add New → Upload Plugin**.

## Development

The tests run WordPress and WooCommerce in [WordPress Playground](https://wordpress.org/playground/), so no local server is needed.

```bash
cd tools && npm install && cd ..
node tests/run-scenarios.mjs        # scenario tests
node tests/plugin-check.mjs         # WordPress Plugin Check
```

## License

GPLv2 or later. See [LICENSE](LICENSE).

---

Built by [Uniano Dev](https://uniano.dev) — a product and development studio.
