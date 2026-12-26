# Changelog

All notable changes to this project are documented here. This file is for
developers; the end-user changelog lives in `readme.txt`.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.2.0] - 2026-12-26

### Added

- WordPress privacy tools: the personal data export includes the Stripe customer ID of the user (`_stripe_customer_id` user meta) and, through `woocommerce_privacy_export_order_personal_data`, the customer ID and the virtual bank account of each order paid with this gateway. The eraser deletes the user meta and names the customer ID in its message, since the record at Stripe stays; while an order of the user still carries the ID it is retained instead, because `PluginIntegration::getCustomerIdFromOrders()` would copy it back. `woocommerce_privacy_remove_order_personal_data` deletes `_stripe_customer_id` and `_stripe_bank_transfer_details` from an anonymized order that was paid with this gateway or still carries its bank details; the payment intent IDs stay for refunds (their metadata at Stripe holds the customer's name and email). A suggested privacy policy paragraph is registered with `wp_add_privacy_policy_content()`.

## [1.1.16] - 2026-12-17

### Added

- The gateway settings page shows, for live and test mode, whether the connected Stripe account accepts bank transfers (`customer_balance`), and links to the payment method settings of that account in the Stripe dashboard when it does not. The link carries the account ID, so it opens the right account for a sandbox key or a login with several accounts. The status is read from the account's default payment method configuration, which is what the dashboard switch changes. The plugin only reads it and never changes it, because every other Stripe checkout on the account shares that configuration.

### Fixed

- The notice about a detected Stripe plugin on the gateway settings page carried the `inline` class. WordPress only moves notices without it below the page heading, and WooCommerce hides the list the others stay in, so the notice was never visible. The new bank transfer status notice leaves the class off for the same reason.

## [1.1.15] - 2026-12-16

### Security

- The settings page no longer prints the stored Stripe secret keys and webhook secret into the HTML. The fields show a placeholder instead, and saving with an empty field keeps the stored value. The optional `wp-config.php` constants `BTPW_LIVE_SECRET_KEY`, `BTPW_TEST_SECRET_KEY` and `BTPW_WEBHOOK_SECRET` take precedence over the settings; a field set by a constant is shown disabled and saving leaves the stored option untouched. The gateway, the webhook and the customer balance in the user profile all read the keys through `BankTransferGateway::secret_option()`.

- The "Awaiting Bank Transfer" order status is registered with `public => false`, like WooCommerce's own statuses. It was public, which made it eligible for front-end queries. The status still shows in the admin order lists and the order can still be paid on the order-pay page.

- Requests that create a Stripe PaymentIntent, customer or refund now carry an idempotency key, so a request retried after a lost response does not create a second object. The PaymentIntent key is per order and attempt, so a new attempt on the order-pay page still gets a new intent. The refund key is derived from the WooCommerce refund being created, so two refunds of the same amount stay two refunds. Each key also contains a hash of the request, which keeps keys apart for shops that share one Stripe account.

## [1.1.14] - 2026-12-15

### Fixed

- Japanese yen amounts are no longer multiplied by 100. Stripe counts JPY in whole yen, but the plugin converted every currency to cents, so a yen order asked Stripe for a hundred times its total and could never be paid in full. Refunds, the amount check in the webhook, order notes, the received and outstanding amounts on the order and the customer balance in the user profile were off by the same factor. All conversions now go through `Payment\Amount`. Yen orders placed before this fix still carry the old payment in Stripe; the customer has to pay them again from the "Pay for order" page, which creates a payment with the right amount.

- The plain-text bank details email no longer gives two different payment references. It printed the order number as "Payment reference" right below the Stripe reference that the email asks the customer to use; a transfer with the order number is only matched by amount. The line is now labelled as the order number.

### Changed

- The readme section on external services named the customer's billing country as sent to Stripe. It is the shop's country, which decides the country of the IBAN.

## [1.1.13] - 2026-12-15

### Fixed

- A Stripe webhook now changes an order only when it belongs to that order's own payment. Before, the order number in the payment was enough: with two shops on one Stripe account (staging and live, for example), a payment in one shop could mark the order with the same number in the other shop as paid, and an older, unused payment of an order that was cancelled in Stripe later could cancel the order after it had been paid. Paid orders are no longer set to failed or cancelled, and an order is only marked as paid when the amount and currency match; otherwise it gets a note asking to check the payment in Stripe. A customer who paid with the bank details shown before a second attempt on the payment page still gets the order completed.

- The deploy to WordPress.org no longer fails when a package source on the CI runner is unavailable. Installing Subversion failed on the first attempt for 1.1.11 and 1.1.12, each time because of a different source, and the release reached WordPress.org only after the run was restarted. `bin/install-svn.sh` now tolerates a failing source and retries.

## [1.1.12] - 2026-12-13

### Added

- Four screenshots for the WordPress.org listing, which had none: checkout, the bank details after the order, the payment reference in the customer account and the gateway settings.

## [1.1.11] - 2026-12-10

### Added

- The gateway settings show a warning when the shop currency does not fit the bank transfer type, naming the currency that type needs. Without it the merchant had no way to see why the payment method was missing from the checkout.

### Changed

- The bundled Stripe library moves from stripe-php 22.0.1 to 23.1.0, and the pinned Stripe API version from `2026-09-30.endive` to `2026-11-18.endive`. No plugin code changes: the plugin does not serialize Stripe objects and sets no Stripe account, which is what 23.0 changed. The library now rejects a webhook signing secret made only of whitespace.

### Fixed

- The payment method is no longer offered when the shop currency does not fit the configured bank transfer type (euro for EU, pound for UK, dollar for US, yen for Japan, peso for Mexico). Stripe refuses any other currency when the payment is created, so every such order ended in "Payment failed".
- The integration environment now sets up a euro shop in Germany. It kept WooCommerce's default of a dollar shop in the US, where the order-placing browser test could not pass. Nobody saw it because that test is skipped without a Stripe test key, and CI has none.
- The bank details in the customer account line up again. The label column had a fixed minimum width, so a longer label such as the German "Name des Kontoinhabers:" pushed its value to the right. On narrow screens the value now sits below its label. The amount, order number and payment reference also keep a little more distance from their labels.

## [1.1.10] - 2026-12-08

### Changed

- "Tested up to" is now 7.2. Verified against WordPress 7.2 RC5 and again against the final release: Pint, PHPStan, the unit tests and Plugin Check on the built zip (0 errors, 0 warnings). The integration suite against the Stripe test API was last run for 1.1.9 against RC1 and not repeated; nothing in the plugin changed since.

## [1.1.9] - 2026-12-08

### Fixed

- The bank transfer stylesheet now also loads on the order view in My Account, so the GiroCode keeps its 220px cap there instead of filling the content column.

### Changed

- Verified against WordPress 7.2 RC1: Pint, PHPStan, 92 unit tests and Plugin Check on the built zip (0 errors, 0 warnings); the integration suite (20) with WooCommerce 11.3 against the Stripe test API. Exposure: no blocks, no media pipeline, no REST routes of its own. "Tested up to" stays at 7.1 until WordPress 7.2 is released, because Plugin Check cannot install an unreleased version.

## [1.1.8] - 2026-11-23

### Fixed
- The GiroCode never appeared: `scripts/build-dist.sh` excluded every directory named `vendor`, so `assets/js/vendor/qrcode.js` was missing from the release zip and from wordpress.org. Only the root `vendor/` and `vendor-prefixed/` are excluded now.
- After a partial payment the GiroCode pre-filled the order total instead of the outstanding amount.
- The GiroCode pre-filled the order number as remittance, which Stripe does not reconcile against. It now carries Stripe's payment reference, and the order number only when there is none.

### Changed
- German: the reference notice asks for "den oben genannten Verwendungszweck", and the payee notice says "Firmennamen" instead of "Shop-Namen".

## [1.1.7] - 2026-11-17

### Added
- readme FAQ entries: private security reporting via GitHub Security Advisories, and where to report bugs and ideas.
- The description lists the other zirkel.design plugins on wordpress.org.

### Changed
- `WC tested up to` raised to 11.3.

## [1.1.6] - 2026-11-12

### Fixed
- TypeError when rendering the transfer instructions: `WC_Order::get_total()` returns a string and the amount helper from 1.1.5 required a float. Affected the thank-you page, the My Account order view and the HTML email.

## [1.1.5] - 2026-11-12

### Added
- The order view in My Account shows the transfer instructions while the order awaits the transfer (`woocommerce_view_order`).
- After a partial payment the instructions show the order total, the amount received and what is still outstanding.

### Changed
- The instructions show Stripe's payment reference and ask for it instead of the order number, which Stripe does not reconcile against. Without a reference the previous notice stays.

## [1.1.4] - 2026-11-12

### Fixed
- Partial payments: the received amount comes from `next_action.display_bank_transfer_instructions.amount_remaining`, because a `customer_balance` PaymentIntent keeps `amount_received` at 0 until it succeeds. The note and `btpw_payment_partially_funded` reported 0 before.

### Added
- `customer_cash_balance_transaction.created` is handled: an overpayment is noted on the paid order (`_btpw_cash_balance_left`) and `btpw_payment_overfunded` fires. Existing webhook endpoints need this event added.

### Changed
- Translation files regenerated; two untranslated strings translated, unused strings dropped.

## [1.1.3] - 2026-11-12

### Fixed
- The webhook handler only acts on orders paid by bank transfer. It receives every PaymentIntent event of the Stripe account, and card or SEPA intents of other gateways carry the same `order_id` metadata, so a canceled, failed or succeeded payment of another gateway changed its order status.

## [1.1.2] - 2026-10-29

### Security
- stripe-php 22.0.1. It replaces the bundled CA certificates with Stripe's current trusted roots; the old bundle still contained emSign ECC Root CA - G3, whose intermediate CAs were compromised. stripe-php verifies every API connection against this bundle by default.

### Changed
- Dev tooling: PHPStan 2.3.4, WordPress stubs 7.1.2, WooCommerce stubs 11.2.0, Playwright 1.64.1.

## [1.1.1] - 2026-10-28

### Fixed

- `Contributors` in `readme.txt` named `dsturm`, which WordPress.org resolves to an unrelated account (@dsturm-1). It now lists `zirkeldesign, d.sturm`: the zirkel.design organisation account and Daniel Sturm's login.
- A release deploy no longer goes red when the SVN commit reports an error after WordPress.org has accepted it, which happened on 1.0.1 and 1.1.0. On a reported failure, `bin/verify-svn-release.sh` compares `tags/<version>` with the build and trunk with the tag, and only a real mismatch or a missing tag fails the run.

## [1.1.0] - 2026-10-09

### Changed
- stripe-php 22 and Stripe API version `2026-09-30.endive` (from 21.3.2 and `2026-08-26.dahlia`). Endive removed the writable `payment_method_types` on PaymentIntents, so the bank transfer intent now passes `allowed_payment_method_types: ['customer_balance']`. Dynamic payment methods were not an option: the intent is confirmed on creation with a `customer_balance` payment method, and without an explicit list Stripe falls back to the dashboard's payment methods and demands a `return_url`. The allowed list cannot be combined with `payment_method_configuration`, so it replaces the dashboard configuration rather than filtering it, and the gateway keeps working when a merchant has bank transfers switched off there, as before.

## [1.0.2] - 2026-10-09

### Fixed
- `phpunit.integration.xml` is no longer packaged: `.distignore` only excluded `phpunit.xml`.
- The release deploy copied all of `.wordpress-org/assets` into SVN, so `banner.svg` and the README landed there next to the served art. `bin/stage-wporg-assets.sh` now holds the one list of deployable files, used by both deploy workflows, and the assets deploy deletes anything in SVN `assets/` that is not on it.
- The release deploy installs `dist-archive` with the same pin, auth and retry fixes as the test workflow.

### Added
- CI now runs Plugin Check against the built zip and a translation completeness
  check. Both cover failure modes nothing caught before: "Tested up to" drift is
  silent until the plugin disappears from wp.org search, and a lost `msgstr` still
  parses, still builds a `.mo`, and is invisible to the test suite.

## [1.0.1] - 2026-08-31

### Fixed
- `translate:pot` now scans `templates/` as well. It only looked at the plugin file
  and `src/`, so every string in the awaiting-transfer email templates was dropped
  from the POT, and their German translations were deleted from both locales on any
  `bun run translate`. Latent since the email templates were added.
- The GiroCode no longer falls back to the shop name when Stripe omits
  `account_holder_name`. Encoding a beneficiary the IBAN is not registered under
  guarantees a Verification of Payee mismatch on a payment we generated ourselves,
  so the QR code is now dropped instead and the customer uses the details table.

### Changed
- Updated the bundled Stripe SDK to stripe-php 21 and moved the pinned Stripe API
  version from `2023-10-16` to `2026-08-26.dahlia` to match it. The two are coupled:
  stripe-php 21 raises Stripe's "outdated API version" notice as an `E_USER_WARNING`
  on every API call, so an SDK bump alone would emit a PHP warning per order on a
  live store. A unit test now fails if the pin drifts from the SDK's target.
- Tested up to WordPress 7.1. Dev-only toolchain updated to match: `wordpress-stubs`
  7.1, `woocommerce-stubs` 11.0, PHPStan 2.2.10. None of these ship in the plugin zip.
- "Account Holder Name" is now the first row for SEPA (`iban`) and Bacs
  (`sort_code`) addresses. Since VoP became mandatory on 9 October 2025 it is the
  field the customer must transcribe most carefully.
- SEPA payment instructions carry a Verification of Payee note explaining that the
  payer's bank checks the recipient name against the IBAN, and that the payee of
  record is the Stripe business name rather than the shop name. Filterable via
  `btpw_vop_notice`; shown on the thank-you page and in both HTML and plain-text
  emails.

## [1.0.0] - 2026-08-13

Initial release.

### Added
- WooCommerce Cart/Checkout **blocks** support (the gateway is otherwise invisible in
  block-based checkout, which is the WooCommerce default).
- Full and partial **refunds** via `process_refund()` / the `refunds` gateway capability.
- **GiroCode (EPC069-12)** QR on the thank-you page for SEPA/EUR orders, rendered from a
  locally vendored MIT QR library (no CDN, DSGVO-safe).
- Handling for `payment_intent.partially_funded` (underpayments), with a
  `btpw_payment_partially_funded` hook.
- Configurable awaiting-payment order status.
- Optional manual-renewal WooCommerce Subscriptions support.
- `Features` capability layer providing the declarative free/Pro tier split.
- Stripe bank-transfer payment gateway using the `customer_balance` funding flow.
- Per-order virtual bank account details (SEPA / ACH / Bacs / SPEI) on the
  thank-you page and in order emails.
- Automatic reconciliation via signed Stripe webhooks (succeeded, failed,
  cancelled, processing, requires_action).
- Custom "Awaiting Bank Transfer" order status.
- Pluggable Stripe-credential reuse via an adapter registry: the official
  WooCommerce Stripe Gateway, Payment Plugins for Stripe WooCommerce, and
  WP Swings' Payment Gateway Stripe and WooCommerce Integration — extendable
  through the `btpw_stripe_plugin_adapters` filter.
- Admin customer balance / virtual-account view on the user profile screen,
  driven by a capability-checked REST endpoint.
- HPOS (High-Performance Order Storage) compatibility.

### Security
- Webhooks are rejected unless a signing secret is configured and the Stripe
  signature verifies.
- The bundled Stripe PHP SDK is namespace-scoped at build time (Strauss) to
  avoid class collisions with other Stripe plugins.
