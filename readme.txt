=== morkva Payment Gateway for UAPAY ===
Contributors: bandido
Tags: uapay, payment gateway, apple pay, google pay, ukraine
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept card, Apple Pay and Google Pay payments in WooCommerce through UAPAY internet acquiring.

== Description ==

morkva Payment Gateway for UAPAY connects your WooCommerce store to UAPAY internet acquiring.

= Who it is for =

* Stores with an account in one of these banks: PUMB, Oschadbank, Sense Bank, Raiffeisen Bank.
* Stores that work with several banks or accounts.

= Features =

* **Two ways to pay:** redirect the buyer to the UAPAY payment page, or show the payment form in a frame on your own site.
* **Reliable status:** the order is marked paid only after the plugin checks the payment with UAPAY, never from the callback alone. Callbacks are verified by their signature.
* **Refunds** from the WooCommerce order screen, full or partial.
* **Classic and block checkout** (Cart and Checkout blocks), HPOS compatible.
* **Payment page language:** automatic (by site language), Ukrainian or English.
* **UAPAY logo** at checkout, for a light or dark background, with adjustable size.
* **Test mode** with the UAPAY sandbox and a "Check connection" button.

UAPAY accepts payments in Ukrainian hryvnia (UAH); the method is shown only when the store currency is UAH.

= Requirements =

* A merchant agreement with UAPAY: client ID and secret key from your UAPAY account.
* For live payments, UAPAY sends callbacks only to approved addresses: give your UAPAY manager the callback URL shown in the plugin settings, and your server IP.

== External services ==

This plugin connects to the following services.

= UAPAY =

UAPAY processes the payments. The plugin calls the UAPAY API (api.uapay.ua, or api.demo.uapay.ua in test mode) when a buyer places an order, when the payment status is checked, when the connection is checked in the settings, and when you refund an order. It sends the order number, amount, a payment description, the buyer's email (for the UAPAY receipt), and the return and callback addresses of your store. The buyer pays on the UAPAY payment page (payment.uapay.ua), opened directly or in a frame.

* UAPAY: https://uapay.ua/
* UAPAY terms of use: https://uapay.ua/terms-of-use/
* UAPAY privacy policy: https://uapay.ua/privacy-policy/

= morkva plugin list =

The settings screen shows a list of other morkva plugins, loaded from https://morkva.co.ua/wp-json/pluginManagementPro/v2 when an administrator opens the settings, and cached for 12 hours. It is a plain GET request: no order, customer or settings data is sent; like every WordPress HTTP request, it carries your site address and WordPress version in the User-Agent header. The service is provided by morkva.

* morkva: https://morkva.co.ua/
* morkva terms of use (public offer, in Ukrainian): https://morkva.co.ua/publichna-oferta/
* morkva privacy policy (in Ukrainian): https://morkva.co.ua/privacy-policy/

== Installation ==

1. Install and activate the plugin.
2. Go to WooCommerce → Settings → Payments → morkva Payment Gateway for UAPAY.
3. Enter the client ID and secret key, choose the payment page mode and save.
4. Press "Check connection".
5. Send the callback URL from the settings to your UAPAY manager.

== Frequently Asked Questions ==

= The payment went through, but the order is still pending =

The order is updated by the UAPAY callback, or when the buyer returns to the site. Make sure UAPAY has approved your callback URL and server IP.

= "Server clock is off by more than 20 seconds" =

UAPAY rejects requests whose time differs from theirs by more than 20 seconds. Ask your hosting provider to sync the server time (NTP).

= Does the frame mode work with Apple Pay and 3-D Secure? =

The frame is opened with payment permission (allow="payment"), but whether a wallet or a bank's 3-D Secure page works inside a frame depends on the browser and the bank. Under the frame the buyer always has a link to open the payment page directly. If your buyers often pay with wallets, test the frame mode on your devices or use the redirect mode.

== Screenshots ==

1. Checkout: UAPAY payment method with its logo. Works with the block and the classic checkout.
2. Frame mode: the UAPAY payment form opens in a window on the checkout, the buyer stays on your site.
3. Settings: keys, test mode, payment page (redirect or a frame on your site), checkout logo, callback URL and connection check.
4. Order screen: UAPAY payment details for fiscal receipts (card, approval code, RRN, commission) and a link to the UAPAY receipt.

== Changelog ==

= 0.2.2 =
* [ui] The description now says who the plugin is for.

= 0.2.1 =
* Fixed: a paid order could be processed twice when the UAPAY callback and the buyer's return arrived at the same moment — the buyer and the store got the order emails twice and the payment details were stored twice. Now only one of them applies the payment.
* The log (Debug option) now records the payment result: paid (invoice, payment, amount) or not completed (UAPAY statuses and reason, when given).
* After paying in the frame, the page moves to the thank-you page through an enqueued script instead of an inline one.

= 0.2.0 =
* UAPAY invoices are marked as created through this plugin (partner tag in `extraInfo`).
* With the Debug option on, the invoice request is written to the log (without keys, session or signature), to help with UAPAY support questions.

= 0.1.0 =
* First release: payments by redirect or in a frame, callbacks, refunds, block checkout.
