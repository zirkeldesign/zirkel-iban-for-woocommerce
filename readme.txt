=== Zirkel Virtual IBAN for WooCommerce ===
Contributors: zirkeldesign, d.sturm
Tags: bank transfer, vorkasse, banküberweisung, sepa, iban
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept reconciled bank transfer payments in WooCommerce via Stripe. Each order gets unique virtual bank account details, reconciled automatically.

== Description ==

Zirkel Virtual IBAN for WooCommerce lets your store accept bank transfers the modern way: powered by Stripe's customer_balance funding flow, every order receives its **own unique virtual bank account** (SEPA IBAN, UK Bacs, US ACH, Mexican SPEI or Japanese Zengin). When the customer sends the transfer, a Stripe webhook marks the order paid **automatically** — no manual bank-statement matching.

Built DACH-first: SEPA / EUR is the default, with a German (Sie and Du) interface.

**Free means free.** This plugin processes real, live payments out of the box. There is no test-mode-only limitation and no paywall on taking money.

**Features**

* Per-order virtual bank account details shown on the thank-you page and in order emails.
* Automatic reconciliation via Stripe webhooks (paid, failed, cancelled, processing, partially funded, overpaid).
* **GiroCode (EPC-QR)** on the thank-you page — customers scan it with their banking app to pre-fill the transfer.
* Full and partial **refunds** straight from the WooCommerce order screen.
* Works in both the **block-based checkout** and the classic checkout.
* A dedicated "Awaiting Bank Transfer" order status, or choose your own (On hold / Pending payment).
* Underpayment detection: partial transfers are flagged on the order.
* Optional reuse of Stripe API keys already configured by the official WooCommerce Stripe Gateway, Payment Plugins for Stripe WooCommerce, or Payment Gateway Stripe and WooCommerce Integration.
* German translations, informal (Du) and formal (Sie).
* HPOS (High-Performance Order Storage) compatible.

This plugin requires a Stripe account and the WooCommerce plugin. Stripe is a third-party payment service; by using this plugin payment data is transmitted to Stripe (see the Stripe [Privacy Policy](https://stripe.com/privacy) and [Terms](https://stripe.com/legal)).

= More from zirkel.design =

* [Course Embed for Viona](https://wordpress.org/plugins/course-embed-for-viona/): embed the Viona course list of your IBB partner account with a block or a shortcode.
* [Privacy CAPTCHA for Cap](https://wordpress.org/plugins/privacy-captcha-for-cap/): privacy-friendly spam protection for login, comments, WooCommerce and form plugins, verified against your own Cap server.
* [Regex Validation for Gravity Forms](https://wordpress.org/plugins/regex-validation-for-gravity-forms/): regular expression validation for Gravity Forms fields, with Unicode support and ready-made presets.
* [Zirkel AI Image Disclosure](https://wordpress.org/plugins/zirkel-ai-image-disclosure/): a small, accessible label for AI-generated images, set automatically from their IPTC or C2PA metadata on upload.

== External services ==

This plugin connects to the Stripe API to create a payment intent and a virtual bank account for an order, and to receive confirmation when the transfer arrives. Without that connection the plugin cannot do its job, so the service is required rather than optional.

**Service:** Stripe (Stripe, Inc. / Stripe Payments Europe, Ltd.)

**When data is sent:** when a customer places an order and chooses this payment method, when an order is refunded, and when the shop owner opens the customer balance panel in the admin.

**What is sent:** the order number, order total and currency, the shop name, the shop's country (which decides the country of the IBAN), and the customer's name and email address. The name and email are used to create a Stripe customer, which the bank-transfer flow requires because the virtual account belongs to that customer record.

**What is received:** the virtual bank account details (IBAN/BIC or the equivalent for other rails) that are shown to the customer, and webhook notifications about the payment status.

No data is sent to Stripe until the customer actively selects this payment method. This plugin sends nothing to any other third party, and it does not load any script or font from a remote host.

Stripe [Terms of Service](https://stripe.com/legal) · Stripe [Privacy Policy](https://stripe.com/privacy) · Stripe [Data Processing Agreement](https://stripe.com/legal/dpa)

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` and activate it.
2. Go to WooCommerce → Settings → Payments → Bank Transfer and enable it.
3. Enter your Stripe secret key (test and live), or let the plugin reuse keys from an existing Stripe plugin.
4. In your Stripe Dashboard, add a webhook endpoint pointing to the URL shown in the gateway settings, and paste the signing secret into the Webhook Secret field. Subscribe it to `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `payment_intent.processing`, `payment_intent.requires_action`, `payment_intent.partially_funded` and `customer_cash_balance_transaction.created`.

== Frequently Asked Questions ==

= Do I need a Stripe account? =
Yes. This plugin uses Stripe's bank-transfer (customer_balance) feature; availability of specific bank-transfer types depends on your Stripe account country and currency.

= Does it work with the official WooCommerce Stripe gateway installed? =
Yes. It can reuse the API credentials stored by the official WooCommerce Stripe Gateway or by Payment Plugins for Stripe WooCommerce, so you do not have to enter keys twice.

= Is the webhook required? =
Yes, for automatic reconciliation. A signing secret must be configured — the plugin refuses to process unverified webhook requests.

= Can I keep the Stripe keys out of the database? =
Yes. Define them in `wp-config.php` and they take precedence over the settings page: `define( 'BTPW_LIVE_SECRET_KEY', 'sk_live_...' );`, `define( 'BTPW_TEST_SECRET_KEY', 'sk_test_...' );` and `define( 'BTPW_WEBHOOK_SECRET', 'whsec_...' );`. Each field set this way is shown disabled. Keys saved on the settings page are never printed back into the page; leave a field empty to keep the saved key.

= Can I really take live payments with the free version? =
Yes. The free version is not limited to Stripe test mode. Stripe's own transaction fees apply, as with any payment method.

= It works in test mode but not live. Why? =
Bank transfers must be enabled on your Stripe account for live payments, which is a separate thing from anything in this plugin. In the Stripe Dashboard go to Settings → Payment methods and enable **Bank transfers** (Banküberweisungen). Availability also depends on your account's country and currency, and some accounts need Stripe to approve it first. Until that is done, Stripe rejects the payment with a capability error.

= How long does payment take to arrive? =
Stripe confirms bank transfers within roughly 0–3 business days, depending on the customer's bank. The order stays in "Awaiting Bank Transfer" until the money lands, then the webhook marks it paid automatically.

= Is there a minimum order amount? =
Yes. Stripe requires at least 0.50 EUR (or the equivalent) for a bank transfer. Below that the payment method is hidden at checkout, since it could not be completed. You can change the threshold with the `btpw_minimum_amount` filter.

= Are chargebacks possible? =
Bank transfers do not support disputes in the way cards do, which is part of their appeal for merchants. Refunds are supported, including partial refunds, from the WooCommerce order screen.

= What if a customer transfers too little? =
Stripe holds the part-payment in the customer balance and waits for the rest. The plugin records the shortfall as an order note so you can follow up.

= My customer's bank says the recipient name does not match. What now? =
Since 9 October 2025 every SEPA transfer in the EU/EEA goes through Verification of Payee: the customer's bank checks the recipient name against the IBAN before releasing the payment. Nothing is required of your shop technically, the bank does this on its own. The account that receives the money is held by Stripe, so the name to enter is the one shown as "Account Holder Name" in the payment instructions, not your shop name. That is the exact name Stripe answers the check with, and it comes from Business Name under Settings → Business details in your Stripe Dashboard. If a customer reports a mismatch, check that field first. For Belgian virtual IBANs Stripe currently advises customers to confirm the warning after verifying the details are correct.

= Does it support WooCommerce Subscriptions? =
Bank transfers cannot be charged automatically, so subscription renewals are always manual: each renewal issues a fresh virtual bank account for the customer to pay. This is available as an optional add-on feature.

= Which personal data does the plugin store, and how do I export or erase it? =

The Stripe customer ID on the customer's account and on each order, and the virtual bank account details on the order. Both show up in the personal data export under Tools. When WooCommerce anonymizes an order, the customer ID and the bank details go with it. The eraser removes the customer ID from the account once no order carries it any more, which with WooCommerce's default settings means the orders keep it; the eraser then says so. The payment intent IDs stay on the order, because refunds need them. The plugin never deletes anything at Stripe: the customer record and the name and email in each payment's metadata stay there, and the eraser names the customer so you can handle it in the Stripe Dashboard. Under Settings, Privacy, the plugin suggests a paragraph for your privacy policy.

= Where do I report a security issue? =

Please do not post it in an issue or the support forum. Report it privately through [GitHub security advisories](https://github.com/zirkeldesign/zirkel-iban-for-woocommerce/security/advisories/new). We confirm receipt, fix it, and credit you in the changelog unless you prefer not to be named.

= Found a bug or have an idea? =

Please open an issue on [GitHub](https://github.com/zirkeldesign/zirkel-iban-for-woocommerce/issues) or ask in the [support forum](https://wordpress.org/support/plugin/zirkel-iban-for-woocommerce/).

== Screenshots ==

1. The payment method at checkout.
2. After the order: the virtual bank account for this customer, with a GiroCode for banking apps.
3. Amount and payment reference in the customer account.
4. The payment method settings.

== Changelog ==

= 1.2.0 =
* New: WordPress's privacy tools under Tools now cover the plugin's data. The personal data export lists the Stripe customer ID and the virtual bank account of each order, the eraser removes the customer ID once no order carries it any more, and anonymized orders lose both. A suggested paragraph for your privacy policy is added under Settings, Privacy.

= 1.1.16 =
* New: The payment settings show, for live and test mode, whether bank transfers are switched on in your Stripe account, with a link to the right place in the Stripe dashboard when they are not.
* Fixed: The notice that the Stripe keys come from another Stripe plugin was not shown on the payment settings page.

= 1.1.15 =
* Security: The settings page no longer prints the saved Stripe keys and the webhook secret into the page. Leave a field empty to keep the saved key. The keys can also be set in `wp-config.php` with `BTPW_LIVE_SECRET_KEY`, `BTPW_TEST_SECRET_KEY` and `BTPW_WEBHOOK_SECRET`.
* Security: The "Awaiting Bank Transfer" order status is no longer public, like WooCommerce's own order statuses.
* Improved: A request to Stripe that is retried after a lost connection no longer creates a second payment, customer or refund.

= 1.1.14 =
* Fixed: Orders in Japanese yen asked Stripe for a hundred times the order total and could never be paid in full. Refunds and the amounts shown on the order were off by the same factor. Yen orders placed before this update have to be paid again from the "Pay for order" page.
* Fixed: The plain-text email with the bank details showed the order number as a second payment reference. It is now labelled as the order number, so customers use the reference Stripe matches the transfer by.

= 1.1.13 =
* Fixed: Stripe payment notifications now only update the order they belong to. Before, a shop sharing its Stripe account with another shop (for example staging and live) could see orders marked as paid by a payment in the other shop, and an older payment request from the "Pay for order" page could cancel an order that was already paid. An order is now only marked as paid when the amount and currency match.

= 1.1.12 =
* Added: Screenshots on the plugin page. No change to the plugin itself.

= 1.1.11 =
* Fixed: The payment method is no longer offered when the shop currency does not match the selected bank transfer type (for example a US dollar shop with EU bank transfers). Stripe refuses such payments, so these orders always ended in "Payment failed".
* Fixed: The bank details in the customer account line up again, also with longer labels such as the German ones.
* Added: The payment method settings show a warning when the shop currency does not match the bank transfer type, so it is clear why the method is hidden.
* Improved: Updated the bundled Stripe library.

= 1.1.10 =
* Improved: tested and confirmed compatible with WordPress 7.2.

= 1.1.9 =
* Fixed: the GiroCode in the customer account is shown at its normal size again instead of filling the page width.

= 1.1.8 =
* Fixed: the GiroCode for banking apps now appears on the thank-you page and in the customer account.
* Fixed: after a partial payment the GiroCode pre-fills the amount still outstanding and the payment reference Stripe needs to match the transfer.
* Improved: clearer German wording for the payment reference and payee notices.

= 1.1.7 =
* Added: FAQ entries on how to report a security issue privately and where to send bugs and ideas.
* Improved: tested and confirmed compatible with WooCommerce 11.3.

= 1.1.6 =
* Fixed: The bank transfer instructions could not be shown on the order confirmation page, in My Account and in the email since 1.1.5.

= 1.1.5 =
* Added: Customers see the bank details on their order in My Account while the transfer is outstanding, and after a partial payment how much is still open.
* Improved: The instructions show the payment reference the transfer is matched by.

= 1.1.4 =
* Fixed: A partial bank transfer now shows the amount actually received and what is still outstanding.
* Added: An overpayment is noted on the order, with the amount left as the customer's balance in Stripe.
* Improved: Missing German translations.

= 1.1.3 =
* Fixed: Payments made with other Stripe payment methods no longer change the status of their orders.

= 1.1.2 =
* Improved: The bundled Stripe library now trusts only the certificates Stripe currently uses for its connections.

= 1.1.1 =
* Changed: the plugin page lists the right authors, zirkel.design and Daniel Sturm.

= 1.1.0 =
* Improved: Updated to the latest Stripe API version and Stripe PHP library.

= 1.0.2 =
* Improved: Smaller download, a developer configuration file is no longer included.

= 1.0.1 =
* Improved: Tested with WordPress 7.1.
* Improved: Payment instructions now explain the SEPA recipient-name check (Verification of Payee) so customers know a name notice from their bank is normal.
* Improved: The account holder name is shown first in the bank details, as it is the field banks now verify.
* Fixed: The GiroCode is no longer generated with a guessed recipient name when Stripe does not supply one.

= 1.0.0 =
* Initial release: Stripe bank-transfer gateway with per-order virtual bank accounts and automatic webhook reconciliation.
* Added: GiroCode (EPC-QR) on the thank-you page for SEPA payments.
* Added: Full and partial refunds from the order screen.
* Added: Block-based checkout support.
* Added: Configurable awaiting-payment order status.
* Added: Underpayment detection for partially funded transfers.
