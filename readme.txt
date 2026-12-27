=== Paymenting Crypto Payments ===
Contributors: hojatdehnavi
Tags: crypto payments, usdt, cryptocurrency, payment gateway, woocommerce
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT, TRX, BTC and other cryptocurrencies in WooCommerce through the Paymenting payment gateway.

== Description ==

**Let your customers pay with USDT, Bitcoin, Ethereum, TRX and other cryptocurrencies, and have every WooCommerce order update itself.**

This plugin connects your WooCommerce store to [Paymenting](https://paymenting.io), a crypto payment gateway for online businesses. At checkout the customer chooses "Pay with crypto" and goes to a payment page with the exact amount, a one-time address, a QR code and a timer. When the network confirms the payment, the order is marked as paid. There is no code to write, and no wallet or blockchain node to run on your server.

= How it works =

1. The customer chooses crypto at checkout and places the order.
2. The Paymenting payment page shows the coin, the network, the exact amount, the address and a QR code.
3. The customer pays from any wallet or exchange and watches the confirmations on the page.
4. The gateway tells your store, and the plugin checks the signature and the amount before it marks the order as paid.
5. The money is added to your Paymenting balance, and you withdraw it to your own wallet.

= Coins and networks =

* **USDT** on TRC20, BEP20, ERC20 and Polygon
* **TRX** on Tron
* **Bitcoin (BTC)**
* **Ethereum (ETH)**
* **BNB** on BNB Smart Chain
* **Litecoin (LTC)**
* **POL (MATIC)** on Polygon

You choose the coins for your site in the Paymenting panel. In the plugin you can fix one coin or let the customer choose. The current list is on the [coins page](https://paymenting.io/en/currencies).

= Prices in your own currency =

Keep your prices in the currency you already use. The amount is converted when the customer pays. Supported store currencies: USD, EUR, GBP, AED, TRY, CAD, AUD, JPY, CNY, CHF, Iranian toman and rial (IRT, IRR, and IRHT and IRHR from Persian WooCommerce). Your store reads the list from the gateway, so new currencies work without a plugin update.

= What it costs =

The plugin is free. There is no setup fee and no monthly fee. Paymenting charges only for successful payments:

* **Gateway fee:** 0.5% to 1%, depending on the coin.
* **Network fee:** the cost of moving each payment on its blockchain. It is taken from your share, or you can have it added to the customer's invoice in your site settings.
* **Withdrawal fee:** a fixed amount per coin, shown in the panel.

Fees and minimum amounts can change. See the [pricing page](https://paymenting.io/en/pricing) for current figures and a worked example.

= Orders that stay correct =

* **Signed notifications.** Every message from the gateway is checked with your secret key before anything changes.
* **Background check.** Every five minutes the plugin also asks the gateway about unpaid orders, so an order is updated even if a firewall blocked the notification.
* **Amount check.** An order is marked as paid only when the amount matches.
* **Partial payments.** The order goes on hold until the rest arrives, or until you accept the shortfall in the panel.
* **Late payments.** Money that arrives after the invoice expired is not lost: accept it at the current rate, or refund it, in the panel.
* **Order notes.** Each step is written on the order with the amount and the transaction.

= What each order status means =

* **Pending payment:** the customer has not paid yet.
* **On hold:** the payment has been seen and is waiting for confirmations, or it is partial, late or needs your decision. The order note says which.
* **Processing or Completed:** the payment is confirmed. You choose the status in the settings.
* **Cancelled:** the invoice expired without a payment.
* **Failed:** the payment failed.

= Made for WooCommerce =

* Works with the block checkout and the classic checkout.
* Compatible with High-Performance Order Storage (HPOS).
* A "Paymenting payment" box on the order screen shows the invoice, the amount and the transaction, with a "Check now" button.
* The settings screen tests the connection and tells you what is missing.
* Payment page in English, Persian, Arabic and Turkish, or the same language as your store.
* Set how long an invoice stays open, from 5 minutes to 24 hours.
* Debug log in WooCommerce → Status → Logs, off by default.
* Translation-ready.

= What it does not do =

* It does not refund from the WooCommerce order screen. Refunds are sent from the Paymenting panel.
* It does not charge renewals of subscription products automatically.
* It does not turn crypto into bank money. You receive and withdraw cryptocurrency.

= Requirements =

* WordPress 5.8 or later, PHP 7.4 or later and WooCommerce 6.0 or later.
* A Paymenting account with an approved website. Signing up is free, and approval usually takes one business day.
* A store that is online at the domain you registered in Paymenting. The gateway does not accept payments from localhost or private addresses. HTTPS is recommended.

== External services ==

This plugin connects to the Paymenting payment gateway, a third-party service run by Paymenting (https://paymenting.io). It is required: without it the plugin cannot take payments.

The plugin sends requests to the gateway address set in the plugin settings (by default https://account.paymenting.io):

* When a customer places an order with this payment method: the order number, order total and store currency, the customer's billing name and email address, a short order description with your site name, the URL of your store's order-received page and your store's webhook URL, the chosen cryptocurrency, invoice lifetime and payment page language. The customer is then redirected to the Paymenting payment page.
* While an order is unpaid (on the order-received page, from the "Check now" button, and in a background task every few minutes for up to seven days): the payment ID, to read the payment status.
* On the plugin's settings screen, once the API keys are entered: a connection check with your API key, and the public lists of supported cryptocurrencies and store currencies (the store-currency list is refreshed every six hours).

Nothing is sent to the gateway until you enter your API keys. No usage or tracking data is collected. Every request except the public currency lists carries your API key. The gateway sends payment status updates back to your store's webhook URL, signed with your secret key.

* Terms of use: https://paymenting.io/terms
* Privacy policy: https://paymenting.io/privacy

== Installation ==

1. Create an account at https://account.paymenting.io, open "My websites", add your store's domain and wait for approval.
2. In WordPress go to Plugins → Add New, search for "Paymenting", then install and activate the plugin.
3. Go to WooCommerce → Settings → Payments → "Paymenting — Crypto".
4. Enter the API key (pk_…) and the secret key (sk_…) from the Paymenting panel and enable the method. A green "Connected to the gateway" notice confirms the keys.

You do not need to enter a webhook URL anywhere: the plugin sends it with every payment.

= Upgrading from the version downloaded from the Paymenting panel =

Earlier versions were installed from a zip file into the "cryptogate-woocommerce" or "paymenting-for-woocommerce" folder. Install this version, then deactivate and delete the old copy. Your settings are kept.

== Frequently Asked Questions ==

= Do I need a Paymenting account? =

Yes. The API key and the secret key come from your Paymenting panel, and your store's domain must be approved there first.

= Which coins can my customers pay with? =

USDT on four networks, TRX, BTC, ETH, BNB, LTC and POL (MATIC), as long as you have enabled them for your site in the Paymenting panel.

= Who receives the money? =

Payments are added to your balance in Paymenting, after the fees. You withdraw to your own wallet from the panel, to addresses you have confirmed by email.

= Do my customers need a Paymenting account? =

No. They only need a wallet or an exchange account that can send the coin on the network shown on the payment page.

= How long does a payment take? =

It depends on the network. The payment page shows the confirmations as they arrive, and the order stays on hold until there are enough of them.

= Is there a minimum order amount? =

Yes, it depends on the coin and network. The [pricing page](https://paymenting.io/en/pricing) and your panel show the current minimums.

= How can I test it before I open it to customers? =

Place one small order yourself and pay it. Check that the order moves to Processing or Completed and that the transaction appears on the order screen.

= What happens if I delete the plugin? =

Its settings, including the API keys, are removed. Your orders and their payment details stay in WooCommerce.

= Where can I get help? =

Use the Support tab on this page for questions about the plugin. For your account or a specific payment, write to support@paymenting.io. Never post your secret key in public.

= What if the customer sends less than the order amount? =

The order goes on hold and the payment page shows the customer how much is left. It is marked as paid only once the full amount arrives, or once you accept the shortfall in the Paymenting panel.

= What if money arrives after the invoice expired? =

The order goes on hold with a note. In the Paymenting panel you can accept it at the current rate (the order is then marked as paid) or refund it to the sender.

= What if my store is down when the payment is confirmed? =

The gateway retries the webhook, and the plugin also asks the gateway about open orders every five minutes, so the order is updated either way.

= My site uses WP-Cron only on visits =

The background check runs on WordPress's scheduler. On a low-traffic store, set up a real cron job that calls wp-cron.php every five minutes for the fastest updates.

= Why is the payment method hidden at checkout? =

It is shown only when it is enabled, both keys are filled in and your store currency is supported by the gateway. The settings screen tells you which of these is missing.

= Refunds =

Crypto refunds are sent from the Paymenting panel; the plugin does not refund from the order screen.

== Screenshots ==

1. Accept crypto in your store: no setup or monthly fee, and orders that update themselves.
2. "Pay with crypto" in the WooCommerce checkout.
3. The customer chooses a coin and network on the Paymenting payment page.
4. The payment page: exact amount, one-time address, QR code and timer (sample address).
5. Plugin settings in WooCommerce → Settings → Payments, with the connection check.
6. A paid order with the "Paymenting payment" box: invoice, amount and transaction.
7. Payment history in the Paymenting panel (sample data).

== Changelog ==

= 2.3.0 =
* Renamed to "Paymenting Crypto Payments" for WordPress.org, which does not allow "WooCommerce" in plugin names. The plugin folder and text domain are now "paymenting-crypto-payments".
* The settings are backed up, so deleting an older copy of the plugin no longer removes your API keys.
* Nothing is sent to the gateway until the API keys are entered; the store address is no longer sent with requests.
* Data received from the gateway is sanitized before use.
* Plugin notices are shown only on the Plugins screen.
* Tested with WordPress 7.2 and WooCommerce 11.2.

= 2.2.0 =
* Prepared for WordPress.org. The plugin folder and text domain were "paymenting-for-woocommerce".
* The logo in the classic checkout list keeps text height in every theme (it was shown at full size in some themes).
* "Documentation" and "Support" links on the Plugins screen.
* Suggested privacy policy text under Settings → Privacy.

= 2.1.0 =
* The list of accepted store currencies is read from the gateway (refreshed every six hours), so currencies the gateway enables later — for example PKR, RUB or SAR — work without a plugin update.
* Amounts are rounded to each currency's own decimals as reported by the gateway.

= 2.0.0 =
* Block checkout support.
* Background check of open orders: catches missed webhooks and cancels expired invoices.
* Paid amount is checked against the order.
* Orders stay "Pending payment" until money is seen, so customers can pay again from My Account.
* Order screen box with a "Check now" button.
* Settings for the status after payment and the payment page language.
* IRHT / IRHR store currencies.
* Translations: Persian, Arabic, Turkish, Kurdish (Sorani), Urdu, Chinese, Russian.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 2.3.0 =
If you installed an earlier version from the Paymenting panel, deactivate and delete that copy after installing this one. Your settings are kept.
