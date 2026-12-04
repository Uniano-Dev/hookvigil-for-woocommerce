=== Hookvigil – Webhook Monitor & Alerts for WooCommerce ===
Contributors: uniano
Tags: woocommerce, webhooks, webhook monitor, failed webhook, alerts
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Webhook monitor: email, Telegram or Slack alerts for failed and disabled webhooks, a list of missed orders and a button to send each again.

== Description ==

WooCommerce sends orders to other systems — ERPs, CRMs, accounting, fulfilment, Zapier, Make, n8n — through webhooks. When the receiving system fails several times in a row (a timeout, a deploy, an expired certificate), **WooCommerce silently disables the webhook**. It sends no notice and never retries. Orders keep coming in, but they stop reaching the other system until someone notices days later.

Hookvigil is a webhook monitor for WooCommerce. It tells you about a failed webhook within minutes, shows which orders were missed and lets you send them again one by one.

= What it does =

* **Warns you before WooCommerce disables a webhook** — after 3 failed deliveries in a row (you choose the number) you get an alert while the webhook is still active, and a notice when deliveries work again.
* **Alerts when a webhook is disabled** — a clear email, Telegram or Slack message with the webhook, receiving host, readable last error, time in your time zone and the number of orders missed so far. One alert per problem, a reminder every 24 hours while it stays broken, and a notice when it recovers.
* **Lists the orders that were missed** — for order webhooks, every order whose delivery failed and every order created or updated while the webhook was disabled, with links and a CSV download, so you know what the other system lacks. Short failures that healed by themselves are listed too.
* **Sends a missed order again** — a button next to every order in the list. You see where it goes and a warning that a duplicate is possible, you confirm, and WooCommerce delivers the order as it is now. The answer of the receiver is shown straight away.
* **Re-enable and reset in one click** — WooCommerce keeps the old failure counter when you re-activate a webhook, so a single new error disables it again. "Re-enable and reset" clears it.
* **Webhook health at a glance** — status, last successful delivery, failure streak, 24-hour volume and last error for every webhook, on desktop and phone.
* **Stuck queue warning** — if the background queue stops (for example when WP-Cron is not running), deliveries wait silently. You get an alert when they are overdue.

It works with the webhooks you already have, including the ones created by connectors. Nothing to reconfigure, no delivery URLs change, no third-party monitoring service.

= You stay in control =

Hookvigil sends an order again only when you click and confirm, one order at a time, so the receiver gets no surprise retries or bulk sends. Before you confirm, check the order in the receiving system; after sending, you see its answer right away. The delivery log keeps metadata only (status, duration, time): figures and order numbers, without the content of old requests.

= Compatibility =

WordPress 6.5+, WooCommerce 9.0+, PHP 7.4+. High-Performance Order Storage (HPOS) and the Cart and Checkout blocks are supported.

= Privacy =

The plugin stores delivery metadata only (webhook ID, topic, resource ID, HTTP status or error code, duration and time) for 7 days by default. So that the list of an outage stays complete, the IDs of its undelivered orders, with the last response code and the time of the last attempt, are kept with the outage until 30 days after it ends. When you send an order again, its ID, the response code and the time are kept with the outage or the delivery history; the result is kept for you until it has been shown. Request and response bodies are never stored. The plugin makes no outgoing requests except the alerts you configure (email through your site's mail setup, the Telegram Bot API at api.telegram.org and your Slack incoming webhook) and the orders you choose to send again. No tracking, no telemetry.

== External services ==

Hookvigil sends alerts only through the channels you turn on in **WooCommerce → Hookvigil → Alerts & settings**. Nothing is sent to Telegram or Slack until you enable the channel and enter its details.

**Telegram Bot API** (api.telegram.org, provided by Telegram Messenger Inc.)
Used to deliver alerts to your Telegram chat through your own bot. When an alert is sent (deliveries to a webhook keep failing or work again, a webhook is disabled, still disabled after the reminder interval, active again, webhook deliveries are overdue, or you click "Send test alert"), the plugin sends your bot token (in the request URL), your chat ID and the alert text. The alert text contains your store name, the webhook name and topic, the receiving host name, the last error, the time, the number of failed deliveries in a row, the number of missed orders and a link to this plugin's admin page on your site. No customer or order details are sent.
Terms: https://telegram.org/tos/bot-developers — Privacy policy: https://telegram.org/privacy

**Slack incoming webhooks** (hooks.slack.com or the webhook URL you enter, provided by Slack Technologies, LLC)
Used to deliver alerts to a Slack channel. On the same events as above, the plugin sends the same alert text to the incoming webhook URL you entered.
Terms: https://slack.com/terms-of-service/api — Privacy policy: https://slack.com/trust/privacy/privacy-policy

**Your own webhooks**
When you click "Send again" next to an order and confirm, WooCommerce delivers that order to the delivery URL of the webhook, with the data and the signature of a normal delivery. Nothing goes to any other address.

Email alerts are sent with WordPress's own mail function through your site's mail setup; the plugin itself does not contact an email service.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to **WooCommerce → Hookvigil → Alerts & settings**. Email alerts go to the site admin address by default.
3. Optionally add a Telegram bot token and chat ID, or a Slack incoming webhook URL. The settings screen tells you straight away if an address, token or URL is not valid.
4. Click **Send test alert** to confirm the alerts reach you.

== Frequently Asked Questions ==

= Why does WooCommerce disable webhooks? =

After more than five consecutive failed deliveries (in our tests with WooCommerce 11.2, on the 7th failure), WooCommerce sets the webhook status to "Disabled". Any response outside HTTP 200–302 counts as a failure, as do timeouts and DNS errors.

= Does it work with webhooks created by other plugins and connectors? =

Yes. It watches every WooCommerce webhook on the site, whoever created it.

= When do I get an early alert? =

After 3 failed deliveries in a row by default, at most once an hour per webhook. You can choose another number in **Alerts & settings**, or 0 to turn early alerts off.

= Which orders are in the list? =

Orders whose last delivery to the webhook failed, and orders created or updated while the webhook was disabled. An order whose delivery failed leaves the list when a later delivery to the same webhook succeeds. Failed deliveries outside any outage are listed separately, for as long as the delivery history is kept.

= Will it slow down my store? =

No work is added to checkout or order creation. The plugin writes one small database row per webhook delivery; alerts and checks run in the background.

= Does it re-send the missed orders? =

Only when you ask for it, one order at a time. Open the webhook, click "Send again" next to the order, read the warning and confirm. WooCommerce sends the order as it is now, signed like any other delivery. There are no automatic retries and no bulk sending; for many orders, use the CSV and import them in the receiving system.

= Can sending again create a duplicate? =

Yes, if the receiver took the first delivery but answered with an error or too late. Check the order in the receiving system first. Hookvigil asks you to confirm every time and does not offer orders that are already up to date.

= Why can I not send an order again? =

The webhook has to be about orders and must not be paused, and the order must still be in the list. A disabled webhook can send a single order, but new orders are not delivered until you re-enable it. If a delivery fails, sending stops: you see the error, and the next attempt waits for your click. A failed attempt does not count towards the limit at which WooCommerce disables the webhook.

= Is it compatible with HPOS and the block checkout? =

Yes. Orders are read only through WooCommerce APIs, and compatibility with High-Performance Order Storage and the Cart and Checkout blocks is declared.

= What happens if WP-Cron does not run on my site? =

Background checks then run when an administrator opens the WordPress admin, and the plugin warns you that scheduled tasks are not running — which also delays webhook deliveries.

== Screenshots ==

1. Every webhook's health at a glance.
2. Orders that were not delivered, each with a button to send it again.
3. Email, Telegram and Slack alert settings.
4. The email alert for a disabled webhook.

== Upgrade Notice ==

= 0.5.0 =
Send a missed order again from the list, one at a time, with a warning about duplicates.

= 0.4.0 =
The list of missed orders now includes orders whose delivery failed, and an alert warns you before WooCommerce disables a webhook.

= 0.3.1 =
Tested with WordPress 7.2 and PHP 8.5; the missed-orders CSV no longer triggers a PHP 8.4+ deprecation notice.

= 0.3.0 =
New name and a quieter admin notice.

== Changelog ==

= 0.5.0 =
* New: "Send again" next to every missed order. One order at a time, with a confirmation, a warning about duplicates and the answer of the receiver. No automatic retries, no bulk sending.
* New: orders delivered again leave the list of missed orders and are shown under "Delivered again".
* New: long lists of orders are folded; the CSV still holds all of them.
* The plugin is now called Hookvigil – Webhook Monitor & Alerts for WooCommerce. Nothing else changes: same plugin, same settings, same menu.

= 0.4.0 =
* New: the list of missed orders, the CSV and the alerts include orders whose delivery failed, not only those created while the webhook was disabled. The CSV has new columns at the end: reason, last response and time of the last attempt.
* New: early alert after 3 failed deliveries in a row (adjustable, 0 turns it off), before WooCommerce disables the webhook, and a notice when deliveries work again.
* New: failures that healed by themselves are listed with their orders, and the Health screen shows a failing webhook as "Failing".
* Fix: unfinished checkouts (draft orders) are no longer listed as missed.
* Tested with WooCommerce 11.3 and a development build of 11.4.

= 0.3.1 =
* Tested with WordPress 7.2, WooCommerce 11.3 and PHP 7.4 to 8.5.
* Fix: downloading the missed-orders CSV no longer raises a PHP 8.4+ deprecation notice for fputcsv(); the file is written as standard RFC 4180 CSV.

= 0.3.0 =
* Renamed to Hookvigil for WooCommerce.
* The disabled-webhook notice now appears only on WooCommerce screens and can be hidden for 24 hours.
* Readme: documented the Telegram and Slack services the alerts use.

= 0.2.0 =
* New: formatted alerts. HTML email with a plain-text version, Telegram and Slack messages with bold titles and a link to the webhook page.
* New: alerts show a readable last error (for example "HTTP 503 Service Unavailable") and how many orders were missed so far.
* New: times on screen, in alerts and in the CSV use the site's date format and time zone.
* New: the Health screen has a summary, status labels and a layout that works on phones.
* Fix: invalid email addresses, Telegram tokens, chat IDs and Slack URLs are reported on save instead of being dropped silently; a working value is never replaced by an invalid one.

= 0.1.0 =
* First release: disable alerts (email, Telegram, Slack), missed orders list with CSV, re-enable and reset, webhook health screen, overdue delivery queue alerts.
