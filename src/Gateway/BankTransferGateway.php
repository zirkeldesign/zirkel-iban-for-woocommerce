<?php

declare(strict_types=1);

namespace ZirkelDesign\BankTransfersForWooCommerce\Gateway;

use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Throwable;
use WC_Order;
use WC_Order_Refund;
use WC_Payment_Gateway;
use WP_Error;
use ZirkelDesign\BankTransfersForWooCommerce\Payment\Amount;
use ZirkelDesign\BankTransfersForWooCommerce\Payment\GiroCode;
use ZirkelDesign\BankTransfersForWooCommerce\Stripe\BankTransferStatus;
use ZirkelDesign\BankTransfersForWooCommerce\Stripe\ClientFactory;
use ZirkelDesign\BankTransfersForWooCommerce\Stripe\PluginIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Bank-transfer payment gateway backed by Stripe's customer_balance funding
 * flow. Each order receives its own virtual bank-account details, and webhooks
 * reconcile the transfer back to the order automatically.
 */
final class BankTransferGateway extends WC_Payment_Gateway
{
    public const GATEWAY_ID = 'stripe_bank_transfer';

    /**
     * Secret settings and the wp-config.php constant that overrides each one.
     *
     * @var array<string, string>
     */
    public const SECRET_CONSTANTS = [
        'test_secret_key' => 'BTPW_TEST_SECRET_KEY',
        'live_secret_key' => 'BTPW_LIVE_SECRET_KEY',
        'webhook_secret' => 'BTPW_WEBHOOK_SECRET',
    ];

    /**
     * The constant names looked up; a static only so tests can point them at constants of their own.
     *
     * @var array<string, string>
     */
    public static array $secretConstants = self::SECRET_CONSTANTS;

    /**
     * Legacy setting values that were never valid Stripe bank-transfer types.
     *
     * Early versions stored "<cc>_bank_account" and sent it as both
     * `funding_type` and `bank_transfer.type`. Stripe expects the literal
     * `bank_transfer` for the former and `<cc>_bank_transfer` for the latter,
     * so stored settings are translated on read.
     *
     * @var array<string, string>
     */
    private const LEGACY_TRANSFER_TYPES = [
        'eu_bank_account' => 'eu_bank_transfer',
        'gb_bank_account' => 'gb_bank_transfer',
        'us_bank_account' => 'us_bank_transfer',
        'jp_bank_account' => 'jp_bank_transfer',
        'mx_bank_account' => 'mx_bank_transfer',
    ];

    /**
     * The one currency Stripe accepts for each transfer type. Any other is
     * refused when the PaymentIntent is created.
     *
     * @var array<string, string>
     */
    private const TRANSFER_CURRENCIES = [
        'eu_bank_transfer' => 'EUR',
        'gb_bank_transfer' => 'GBP',
        'us_bank_transfer' => 'USD',
        'jp_bank_transfer' => 'JPY',
        'mx_bank_transfer' => 'MXN',
    ];

    public bool $testmode = false;

    public string $test_secret_key = '';

    public string $live_secret_key = '';

    public string $transfer_type = 'eu_bank_transfer';

    public string $default_currency = 'eur';

    public bool $debug_mode = false;

    public string $order_status_awaiting = 'awaiting-transfer';

    public string $secret_key = '';

    /**
     * Stripe SDK client.
     *
     * @var StripeClient|object|null
     */
    private ?object $stripe = null;

    /**
     * The WooCommerce refund being created, so its Stripe refund can carry an idempotency key.
     */
    private ?WC_Order_Refund $pending_refund = null;

    public function __construct()
    {
        $this->id = self::GATEWAY_ID;
        $this->icon = '';
        $this->has_fields = true;
        $this->supports = ['products', 'refunds'];
        $this->method_title = __('Bank Transfer Payments', 'zirkel-iban-for-woocommerce');
        $this->method_description = __('Accept bank transfer payments via Stripe. Customers receive individual bank account details for each order.', 'zirkel-iban-for-woocommerce');

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');
        $this->testmode = $this->get_option('testmode') === 'yes';
        $this->test_secret_key = $this->secret_option('test_secret_key');
        $this->live_secret_key = $this->secret_option('live_secret_key');
        $this->transfer_type = self::normaliseTransferType((string) $this->get_option('transfer_type', 'eu_bank_transfer'));
        $this->default_currency = (string) $this->get_option('default_currency', 'eur');
        $this->debug_mode = $this->get_option('debug_mode') === 'yes';
        $this->order_status_awaiting = (string) $this->get_option('order_status_awaiting', 'awaiting-transfer');

        $this->secret_key = $this->resolve_secret_key();

        if ($this->secret_key !== '') {
            $this->stripe = ClientFactory::make($this->secret_key);
        }

        /**
         * Fires once the gateway is constructed and configured.
         *
         * The extension point for add-ons that need to attach to the gateway
         * itself, for example to declare additional `supports` entries or hook
         * payment callbacks. Add-ons own their own features entirely: nothing
         * ships here that is switched off by a licence, which the WordPress.org
         * guidelines on artificial limitations do not permit.
         *
         * @param  self  $gateway
         */
        do_action('btpw_gateway_initialised', $this);

        add_action('woocommerce_update_options_payment_gateways_'.$this->id, function (): void {
            $this->process_admin_options();
        });
        add_action('woocommerce_update_options_payment_gateways_'.$this->id, [$this, 'clear_integration_cache']);
        add_action('woocommerce_create_refund', [$this, 'remember_refund']);
        add_action('woocommerce_thankyou_'.$this->id, [$this, 'thankyou_page']);
        add_action('woocommerce_view_order', [$this, 'view_order_instructions'], 5);
        add_action('woocommerce_email_before_order_table', [$this, 'email_instructions'], 10, 3);
        add_action('admin_notices', [$this, 'admin_notices']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);
    }

    /**
     * Enqueue the customer-facing instruction styles on every page that shows
     * them: checkout, thank-you and the order view in My Account.
     */
    public function enqueue_frontend_assets(): void
    {
        if (! function_exists('is_checkout')) {
            return;
        }

        if (! is_checkout() && ! is_wc_endpoint_url('order-received') && ! is_wc_endpoint_url('view-order')) {
            return;
        }

        wp_enqueue_style(
            'btpw-frontend-bank-transfer',
            \BTPW_URL.'assets/css/frontend-bank-transfer.css',
            [],
            \BTPW_VERSION
        );
    }

    /**
     * A secret setting, taken from its wp-config.php constant when that is set.
     */
    public function secret_option(string $key): string
    {
        return self::secret_constant($key) ?? (string) $this->get_option($key);
    }

    /**
     * The value of the constant that overrides a secret setting, or null when it is not set.
     */
    public static function secret_constant(string $key): ?string
    {
        $constant = self::$secretConstants[$key] ?? '';

        return $constant !== '' && defined($constant) && (string) constant($constant) !== '' ? (string) constant($constant) : null;
    }

    /**
     * Render a secret field without its stored value, so the key never reaches the page source.
     *
     * @param  string  $key
     * @param  array<string, mixed>  $data
     */
    public function generate_password_html($key, $data): string
    {
        if (! isset(self::SECRET_CONSTANTS[$key])) {
            return parent::generate_password_html($key, $data);
        }

        if (self::secret_constant($key) !== null) {
            $data['disabled'] = true;
            $data['placeholder'] = __('Set in wp-config.php', 'zirkel-iban-for-woocommerce');
            $data['description'] = sprintf(
                /* translators: %s: PHP constant name */
                __('Defined by the %s constant in wp-config.php.', 'zirkel-iban-for-woocommerce'),
                '<code>'.esc_html(self::$secretConstants[$key]).'</code>'
            );
            $data['desc_tip'] = false;
        } elseif ((string) $this->get_option($key) !== '') {
            $data['placeholder'] = __('Saved. Leave empty to keep it.', 'zirkel-iban-for-woocommerce');
        }

        $stored = $this->settings[$key] ?? null;
        $this->settings[$key] = '';

        try {
            return (string) parent::generate_password_html($key, $data);
        } finally {
            $this->settings[$key] = $stored;
        }
    }

    /**
     * Keep the stored secret when the field comes back empty (it is rendered empty) or is set by a constant.
     *
     * @param  string  $key
     * @param  string|null  $value
     */
    public function validate_password_field($key, $value): string
    {
        $value = trim(stripslashes((string) $value));

        if (isset(self::SECRET_CONSTANTS[$key]) && ($value === '' || self::secret_constant($key) !== null)) {
            return (string) ($this->settings[$key] ?? '');
        }

        return $value;
    }

    /**
     * Resolve the secret key for the current mode.
     */
    private function resolve_secret_key(): string
    {
        return $this->secret_key_for($this->testmode);
    }

    /**
     * The secret key for the given mode: the gateway's own, else a detected Stripe plugin's.
     */
    public function secret_key_for(bool $testmode): string
    {
        $own = $testmode ? $this->test_secret_key : $this->live_secret_key;

        if ($own === '' && PluginIntegration::activeAdapter() !== null) {
            $credentials = PluginIntegration::getStripeCredentials($testmode);

            if ($credentials !== false && ! empty($credentials['secret_key'])) {
                $this->log('Using Stripe credentials from: '.$credentials['source']);

                return (string) $credentials['secret_key'];
            }
        }

        return $own;
    }

    public function admin_notices(): void
    {
        // WordPress admin screen params; read-only, no state change.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($page !== 'wc-settings' || $tab !== 'checkout' || $section !== $this->id) {
            return;
        }

        $notice = PluginIntegration::getIntegrationNotice();
        if ($notice !== false) {
            echo wp_kses_post($notice);
        }

        $currencyNotice = $this->currency_notice();
        if ($currencyNotice !== '') {
            echo '<div class="notice notice-warning"><p>'.esc_html($currencyNotice).'</p></div>';
        }

        echo wp_kses_post($this->bank_transfer_status_notice());
    }

    /**
     * Whether the Stripe account accepts bank transfers, per mode that has a
     * key. Links to the dashboard where it is switched on when it does not.
     * Empty when no mode has a key.
     */
    public function bank_transfer_status_notice(): string
    {
        $lines = [];
        $allActive = true;

        foreach (['live' => false, 'test' => true] as $mode => $testmode) {
            $key = $this->secret_key_for($testmode);

            if ($key === '') {
                continue;
            }

            $status = BankTransferStatus::forKey($key);
            $allActive = $allActive && $status === BankTransferStatus::ACTIVE;

            $label = $mode === 'live' ? __('Live mode', 'zirkel-iban-for-woocommerce') : __('Test mode', 'zirkel-iban-for-woocommerce');
            $text = match ($status) {
                BankTransferStatus::ACTIVE => __('active.', 'zirkel-iban-for-woocommerce'),
                BankTransferStatus::PENDING => __('switched on, but not yet activated by Stripe.', 'zirkel-iban-for-woocommerce'),
                BankTransferStatus::OFF => __('switched off.', 'zirkel-iban-for-woocommerce'),
                default => __('could not be read with this API key.', 'zirkel-iban-for-woocommerce'),
            };

            $line = '<strong>'.esc_html($label).':</strong> '.esc_html($text);

            if ($status !== BankTransferStatus::ACTIVE) {
                $line .= ' <a href="'.esc_url(BankTransferStatus::dashboardUrl($key, $testmode)).'" target="_blank" rel="noopener noreferrer">'
                    .esc_html__('Open the payment method settings in Stripe', 'zirkel-iban-for-woocommerce').'</a>';
            }

            $lines[] = $line;
        }

        if ($lines === []) {
            return '';
        }

        return '<div class="notice '.($allActive ? 'notice-success' : 'notice-warning').' inline"><p>'
            .esc_html__('Bank transfers in your Stripe account', 'zirkel-iban-for-woocommerce').'<br>'
            .implode('<br>', $lines).'</p></div>';
    }

    /**
     * Tells the merchant why the method is missing from the checkout. Empty
     * when the shop currency fits the transfer type.
     */
    public function currency_notice(): string
    {
        $currency = get_woocommerce_currency();

        if ($this->supports_currency($currency)) {
            return '';
        }

        return sprintf(
            /* translators: 1: currency the bank transfer type needs, e.g. EUR. 2: shop currency, e.g. USD. */
            __('This bank transfer type only works in %1$s, but the shop currency is %2$s. The payment method is hidden at checkout until the two match.', 'zirkel-iban-for-woocommerce'),
            self::TRANSFER_CURRENCIES[$this->transfer_type],
            $currency
        );
    }

    public function clear_integration_cache(): void
    {
        PluginIntegration::clearCache();
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'zirkel-iban-for-woocommerce'),
                'label' => __('Enable Bank Transfer Payments', 'zirkel-iban-for-woocommerce'),
                'type' => 'checkbox',
                'description' => '',
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'zirkel-iban-for-woocommerce'),
                'type' => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'zirkel-iban-for-woocommerce'),
                'default' => __('Bank Transfer', 'zirkel-iban-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'zirkel-iban-for-woocommerce'),
                'type' => 'textarea',
                'description' => __('Payment method description that the customer will see on your checkout.', 'zirkel-iban-for-woocommerce'),
                'default' => __('Pay securely using bank transfer. You will receive unique bank account details after placing your order.', 'zirkel-iban-for-woocommerce'),
                'desc_tip' => true,
            ],
            'testmode' => [
                'title' => __('Test mode', 'zirkel-iban-for-woocommerce'),
                'label' => __('Enable Test Mode', 'zirkel-iban-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Place the payment gateway in test mode using test API keys.', 'zirkel-iban-for-woocommerce'),
                'default' => 'yes',
                'desc_tip' => true,
            ],
            'test_secret_key' => [
                'title' => __('Test Secret Key', 'zirkel-iban-for-woocommerce'),
                'type' => 'password',
                'description' => __('Get your API keys from your Stripe account.', 'zirkel-iban-for-woocommerce'),
                'default' => '',
                'desc_tip' => true,
            ],
            'live_secret_key' => [
                'title' => __('Live Secret Key', 'zirkel-iban-for-woocommerce'),
                'type' => 'password',
                'description' => __('Get your API keys from your Stripe account.', 'zirkel-iban-for-woocommerce'),
                'default' => '',
                'desc_tip' => true,
            ],
            'webhook_secret' => [
                'title' => __('Webhook Secret', 'zirkel-iban-for-woocommerce'),
                'type' => 'password',
                'description' => sprintf(
                    /* translators: %s: Webhook URL */
                    __('Enter your webhook signing secret from the Stripe Dashboard. Webhook URL: %s', 'zirkel-iban-for-woocommerce'),
                    '<code>'.esc_url(rest_url('zirkel-iban-for-woocommerce/v1/webhook')).'</code>'
                ),
                'default' => '',
                'desc_tip' => false,
            ],
            'transfer_type' => [
                'title' => __('Bank Transfer Type', 'zirkel-iban-for-woocommerce'),
                'type' => 'select',
                'description' => __('Select the type of bank transfer to accept.', 'zirkel-iban-for-woocommerce'),
                'default' => 'eu_bank_transfer',
                'desc_tip' => true,
                'options' => [
                    'eu_bank_transfer' => __('EU Bank Account (SEPA)', 'zirkel-iban-for-woocommerce'),
                    'gb_bank_transfer' => __('UK Bank Account (Bacs)', 'zirkel-iban-for-woocommerce'),
                    'us_bank_transfer' => __('US Bank Account (ACH)', 'zirkel-iban-for-woocommerce'),
                    'jp_bank_transfer' => __('Japanese Bank Account', 'zirkel-iban-for-woocommerce'),
                    'mx_bank_transfer' => __('Mexican Bank Account (SPEI)', 'zirkel-iban-for-woocommerce'),
                ],
            ],
            'default_currency' => [
                'title' => __('Default Currency for Virtual Bank Accounts', 'zirkel-iban-for-woocommerce'),
                'type' => 'select',
                'description' => __('Currency used when creating virtual bank account details for customers.', 'zirkel-iban-for-woocommerce'),
                'default' => 'eur',
                'desc_tip' => true,
                'options' => [
                    'usd' => __('US Dollar (USD)', 'zirkel-iban-for-woocommerce'),
                    'eur' => __('Euro (EUR)', 'zirkel-iban-for-woocommerce'),
                    'gbp' => __('British Pound (GBP)', 'zirkel-iban-for-woocommerce'),
                    'jpy' => __('Japanese Yen (JPY)', 'zirkel-iban-for-woocommerce'),
                    'mxn' => __('Mexican Peso (MXN)', 'zirkel-iban-for-woocommerce'),
                ],
            ],
            'order_status_awaiting' => [
                'title' => __('Awaiting-payment order status', 'zirkel-iban-for-woocommerce'),
                'type' => 'select',
                'description' => __('Status to set on the order while waiting for the customer to complete the bank transfer.', 'zirkel-iban-for-woocommerce'),
                'default' => 'awaiting-transfer',
                'desc_tip' => true,
                'options' => [
                    'awaiting-transfer' => __('Awaiting Bank Transfer', 'zirkel-iban-for-woocommerce'),
                    'on-hold' => __('On hold', 'zirkel-iban-for-woocommerce'),
                    'pending' => __('Pending payment', 'zirkel-iban-for-woocommerce'),
                ],
            ],
            'debug_mode' => [
                'title' => __('Debug Mode', 'zirkel-iban-for-woocommerce'),
                'label' => __('Enable logging', 'zirkel-iban-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Log events to WooCommerce logs for debugging.', 'zirkel-iban-for-woocommerce'),
                'default' => 'no',
                'desc_tip' => true,
            ],
        ];
    }

    /**
     * The smallest amount Stripe will accept for a bank transfer.
     *
     * Stripe's floor is 0.50 EUR (or equivalent). Offering the method below
     * that would let the customer reach the end of checkout only to be refused
     * by the API, so it is hidden instead.
     */
    public function minimum_amount(): float
    {
        /**
         * Filter the minimum order total for bank transfer.
         *
         * @param  float  $minimum  In the store's currency.
         * @param  self  $gateway
         */
        return (float) apply_filters('btpw_minimum_amount', 0.50, $this);
    }

    /**
     * Whether Stripe accepts this currency for the configured transfer type.
     * A transfer type this list does not know is not second-guessed.
     */
    public function supports_currency(string $currency): bool
    {
        $accepted = self::TRANSFER_CURRENCIES[$this->transfer_type] ?? null;

        return $accepted === null || strtoupper($currency) === $accepted;
    }

    /**
     * Hide the gateway when Stripe would refuse the payment: the shop currency
     * does not fit the transfer type, or the cart total is below the minimum.
     */
    public function is_available(): bool
    {
        if (! parent::is_available()) {
            return false;
        }

        if (! $this->supports_currency(get_woocommerce_currency())) {
            return false;
        }

        if (! function_exists('WC') || WC()->cart === null) {
            return true; // Admin or REST context: nothing to measure.
        }

        $total = (float) WC()->cart->get_total('edit');

        // A zero total means the cart is not yet calculated, not that it is free.
        return $total <= 0 || $total >= $this->minimum_amount();
    }

    public function payment_fields(): void
    {
        if ($this->description) {
            echo wp_kses_post(wpautop($this->description));
        }

        echo '<div class="btpw-bank-transfer-info">';
        echo '<p>'.esc_html__('After placing your order, you will receive unique bank account details to complete your payment.', 'zirkel-iban-for-woocommerce').'</p>';
        echo '</div>';
    }

    /**
     * Build the Stripe PaymentIntent payload for an order.
     *
     * Pure and side-effect free so it can be unit-tested without the SDK.
     *
     * @return array<string, mixed>
     */
    public function build_payment_intent_data(WC_Order $order, string $customerId = ''): array
    {
        $orderId = $order->get_id();

        /**
         * Filter the PaymentIntent metadata.
         *
         * @param  array<string, mixed>  $metadata
         * @param  WC_Order  $order
         * @param  self  $gateway
         */
        $metadata = apply_filters('btpw_payment_intent_metadata', [
            'order_id' => $orderId,
            'customer_email' => $order->get_billing_email(),
            'customer_name' => trim($order->get_billing_first_name().' '.$order->get_billing_last_name()),
        ], $order, $this);

        // Stripe requires the literal `bank_transfer` funding type; the country
        // scheme goes on bank_transfer.type. EU additionally needs the country
        // that determines which localised IBAN the customer is shown.
        $bankTransfer = ['type' => $this->transfer_type];

        if ($this->transfer_type === 'eu_bank_transfer') {
            $bankTransfer['eu_bank_transfer'] = ['country' => $this->euBankTransferCountry($order)];
        }

        $data = [
            'amount' => self::get_order_total_in_cents($order),
            'currency' => strtolower($order->get_currency()),
            // API 2026-09-30.endive dropped the writable payment_method_types.
            // Dynamic payment methods are no substitute: this intent is
            // confirmed on the spot with a customer_balance payment method, so
            // it must accept exactly that type and nothing the account's
            // dashboard settings happen to add.
            'allowed_payment_method_types' => ['customer_balance'],
            'payment_method_data' => [
                'type' => 'customer_balance',
            ],
            'payment_method_options' => [
                'customer_balance' => [
                    'funding_type' => 'bank_transfer',
                    'bank_transfer' => $bankTransfer,
                ],
            ],
            // Bank transfers are only assigned a virtual account once the
            // intent is confirmed; without this there is no next_action and
            // therefore no bank details to show the customer.
            'confirm' => true,
            'metadata' => $metadata,
            /* translators: 1: Order number, 2: Site name */
            'description' => sprintf(__('Order %1$s from %2$s', 'zirkel-iban-for-woocommerce'), $order->get_order_number(), get_bloginfo('name')),
        ];

        // A cash balance belongs to a Stripe customer, so customer_balance
        // payments cannot be created without one.
        if ($customerId !== '') {
            $data['customer'] = $customerId;
        }

        /**
         * Filter the full PaymentIntent payload before it is sent to Stripe.
         *
         * @param  array<string, mixed>  $data
         * @param  WC_Order  $order
         * @param  self  $gateway
         */
        return apply_filters('btpw_payment_intent_data', $data, $order, $this);
    }

    /**
     * Translate a stored setting value into the Stripe bank-transfer type.
     */
    public static function normaliseTransferType(string $stored): string
    {
        return self::LEGACY_TRANSFER_TYPES[$stored] ?? $stored;
    }

    /**
     * The country whose localised IBAN the customer should be shown.
     *
     * Stripe requires this for eu_bank_transfer. Prefer the store's own
     * country; fall back to Germany, the primary market for this plugin.
     * Stripe cannot currently issue localised Spanish accounts, so ES falls
     * back too.
     */
    private function euBankTransferCountry(WC_Order $order): string
    {
        $country = '';

        if (function_exists('wc_get_base_location')) {
            $country = (string) (wc_get_base_location()['country'] ?? '');
        }

        $supported = ['DE', 'FR', 'IE', 'NL', 'BE'];

        if (! in_array($country, $supported, true)) {
            $country = 'DE';
        }

        /**
         * Filter the country used for the customer's localised EU IBAN.
         *
         * @param  string  $country  Two-letter country code.
         * @param  WC_Order  $order
         */
        return (string) apply_filters('btpw_eu_bank_transfer_country', $country, $order);
    }

    /**
     * Find or create the Stripe customer this order's cash balance belongs to.
     *
     * Reuses an id already stored by another Stripe plugin (via the adapter
     * registry) or by a previous order, so we do not litter the Stripe account
     * with duplicates.
     *
     * @throws RuntimeException When no customer can be resolved.
     */
    public function resolve_stripe_customer(WC_Order $order): string
    {
        $stored = (string) $order->get_meta('_stripe_customer_id');

        if ($stored !== '') {
            return $stored;
        }

        $userId = (int) $order->get_customer_id();

        if ($userId > 0) {
            $existing = PluginIntegration::getStripeCustomerId($userId, $this->testmode);

            if ($existing !== false && $existing !== '') {
                $order->update_meta_data('_stripe_customer_id', $existing);

                return $existing;
            }
        }

        if ($this->stripe === null) {
            throw new RuntimeException('Stripe client is not configured.');
        }

        /** @var StripeClient $stripe */
        $stripe = $this->stripe;
        $params = [
            'email' => $order->get_billing_email(),
            'name' => trim($order->get_billing_first_name().' '.$order->get_billing_last_name()),
            'metadata' => ['order_id' => (string) $order->get_id()],
        ];
        $customer = $stripe->customers->create($params, ['idempotency_key' => self::idempotency_key('cus', $params)]);

        $order->update_meta_data('_stripe_customer_id', $customer->id);

        if ($userId > 0) {
            update_user_meta($userId, '_stripe_customer_id', $customer->id);
        }

        return (string) $customer->id;
    }

    /**
     * Create the Stripe PaymentIntent for an order, store its virtual bank
     * account details, and move the order to "awaiting transfer".
     *
     * Shared by checkout ({@see process_payment()}) and subscription renewals.
     * The order is left awaiting the transfer; the webhook completes it once
     * the funds arrive.
     *
     * @return object The Stripe PaymentIntent.
     *
     * @throws RuntimeException When the Stripe client is not configured.
     */
    public function create_bank_transfer_for_order(WC_Order $order): object
    {
        if ($this->stripe === null) {
            throw new RuntimeException('Stripe client is not configured.');
        }

        $orderId = $order->get_id();
        $paymentIntentData = $this->build_payment_intent_data($order, $this->resolve_stripe_customer($order));

        $this->log('Creating PaymentIntent for order #'.$orderId);

        /** @var StripeClient $stripe */
        $stripe = $this->stripe;
        // One key per order and attempt: a retried request returns the same intent, a new order-pay attempt gets a new one.
        $attempt = count(array_filter((array) $order->get_meta('_btpw_previous_payment_intent_ids'))) + ((string) $order->get_meta('_stripe_payment_intent_id') !== '' ? 1 : 0) + 1;
        $paymentIntent = $stripe->paymentIntents->create($paymentIntentData, [
            'idempotency_key' => self::idempotency_key('pi-'.$orderId.'-'.$attempt, $paymentIntentData),
        ]);

        /**
         * Fires after the PaymentIntent has been created.
         *
         * @param  object  $paymentIntent
         * @param  WC_Order  $order
         * @param  self  $gateway
         */
        do_action('btpw_payment_intent_created', $paymentIntent, $order, $this);

        // Order-pay creates a new intent each time and leaves the old one open. Remember the old
        // ones, so the webhook still completes the order when the customer paid one of them.
        $previousId = (string) $order->get_meta('_stripe_payment_intent_id');

        if ($previousId !== '' && $previousId !== $paymentIntent->id) {
            $order->update_meta_data('_btpw_previous_payment_intent_ids', [...array_filter((array) $order->get_meta('_btpw_previous_payment_intent_ids')), $previousId]);
        }

        $order->update_meta_data('_stripe_payment_intent_id', $paymentIntent->id);
        $order->update_meta_data('_stripe_payment_intent_status', $paymentIntent->status);

        if (isset($paymentIntent->next_action->display_bank_transfer_instructions)) {
            $order->update_meta_data(
                '_stripe_bank_transfer_details',
                wp_json_encode($paymentIntent->next_action->display_bank_transfer_instructions)
            );
            $this->log('Bank transfer details stored for order #'.$orderId);
        }

        $order->save();

        /**
         * Filter the order status set after PaymentIntent creation.
         *
         * @param  string  $status  Status slug including the `wc-` prefix.
         * @param  WC_Order  $order
         * @param  object  $paymentIntent
         */
        $orderStatus = apply_filters('btpw_order_status', 'wc-'.$this->order_status_awaiting, $order, $paymentIntent);

        $order->update_status($orderStatus, __('Awaiting bank transfer payment.', 'zirkel-iban-for-woocommerce'));

        return $paymentIntent;
    }

    /**
     * Process an order payment.
     *
     * @return array<string, string>
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof WC_Order) {
            wc_add_notice(__('Order could not be loaded. Please try again.', 'zirkel-iban-for-woocommerce'), 'error');

            return ['result' => 'fail'];
        }

        if ($this->stripe === null) {
            wc_add_notice(__('Payment gateway configuration error. Please contact support.', 'zirkel-iban-for-woocommerce'), 'error');

            return ['result' => 'fail'];
        }

        try {
            $paymentIntent = $this->create_bank_transfer_for_order($order);

            wc_reduce_stock_levels($order_id);

            if (WC()->cart !== null) {
                WC()->cart->empty_cart();
            }

            $this->log('Payment initiated successfully for order #'.$order_id);

            /**
             * Fires after the payment has been initiated successfully.
             *
             * @param  int  $order_id
             * @param  WC_Order  $order
             * @param  object  $paymentIntent
             */
            do_action('btpw_payment_processed', $order_id, $order, $paymentIntent);

            return [
                'result' => 'success',
                'redirect' => $this->get_return_url($order),
            ];
        } catch (ApiErrorException $e) {
            $this->log('Stripe API Error: '.$e->getMessage(), 'error');
            wc_add_notice(__('Payment failed. Please try again or contact us.', 'zirkel-iban-for-woocommerce'), 'error');

            return ['result' => 'fail'];
        } catch (Throwable $e) {
            $this->log('Error processing payment: '.$e->getMessage(), 'error');
            wc_add_notice(__('An error occurred while processing your payment. Please try again.', 'zirkel-iban-for-woocommerce'), 'error');

            return ['result' => 'fail'];
        }
    }

    /**
     * Refund a bank-transfer payment through Stripe.
     *
     * Stripe returns the funds to the customer's bank account (or their cash
     * balance when no account details are known). Supports partial amounts.
     *
     * @param  int  $order_id
     * @param  float|null  $amount
     * @param  string  $reason
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof WC_Order) {
            return new WP_Error('btpw_refund_error', __('Order could not be loaded.', 'zirkel-iban-for-woocommerce'));
        }

        if ($this->stripe === null) {
            return new WP_Error('btpw_refund_error', __('Stripe is not configured.', 'zirkel-iban-for-woocommerce'));
        }

        $paymentIntentId = (string) $order->get_meta('_stripe_payment_intent_id');

        if ($paymentIntentId === '') {
            return new WP_Error('btpw_refund_error', __('No Stripe payment found for this order.', 'zirkel-iban-for-woocommerce'));
        }

        try {
            $payload = ['payment_intent' => $paymentIntentId];

            if ($amount !== null) {
                $payload['amount'] = Amount::toMinor((float) $amount, $order->get_currency());
            }

            if ($reason !== '') {
                $payload['metadata'] = ['reason' => $reason];
            }

            /** @var StripeClient $stripe */
            $stripe = $this->stripe;
            $pending = $this->pending_refund;
            $options = $pending !== null && $pending->get_id() > 0 && $pending->get_parent_id() === $order->get_id()
                ? ['idempotency_key' => self::idempotency_key('re-'.$pending->get_id(), $payload)]
                : [];
            $refund = $stripe->refunds->create($payload, $options);

            $order->add_order_note(sprintf(
                /* translators: 1: Refunded amount, 2: Stripe refund ID */
                __('Refunded %1$s via Stripe bank transfer. Refund ID: %2$s', 'zirkel-iban-for-woocommerce'),
                $amount !== null ? (string) $amount : __('full amount', 'zirkel-iban-for-woocommerce'),
                (string) ($refund->id ?? '')
            ));

            $this->log('Refund created for order #'.$order->get_id());

            return true;
        } catch (Throwable $e) {
            $this->log('Refund failed for order #'.$order->get_id().': '.$e->getMessage(), 'error');

            return new WP_Error('btpw_refund_error', $e->getMessage());
        }
    }

    /**
     * Remember the refund WooCommerce is creating; it is saved, and has its ID, before process_refund() runs.
     */
    public function remember_refund(WC_Order_Refund $refund): void
    {
        $this->pending_refund = $refund;
    }

    /**
     * A Stripe idempotency key. The payload hash keeps keys apart for shops sharing one Stripe account,
     * and avoids Stripe's error for a key reused with different parameters.
     *
     * @param  array<string, mixed>  $params
     */
    private static function idempotency_key(string $scope, array $params): string
    {
        return 'btpw-'.$scope.'-'.hash('sha256', (string) wp_json_encode($params));
    }

    public function thankyou_page(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof WC_Order) {
            return;
        }

        $bankDetailsJson = $order->get_meta('_stripe_bank_transfer_details');

        if (! empty($bankDetailsJson)) {
            $bankDetails = json_decode($bankDetailsJson, true);
            if (is_array($bankDetails)) {
                $this->display_bank_transfer_instructions($bankDetails, $order);
            }
        }
    }

    /**
     * Shows the transfer details on the order in My Account while the transfer is outstanding.
     *
     * The thank-you page and the email are the only other places that carry them, so a customer
     * who comes back later, or after a partial payment, would otherwise not know where to pay.
     */
    public function view_order_instructions(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof WC_Order || $order->get_payment_method() !== $this->id || ! $order->has_status($this->order_status_awaiting)) {
            return;
        }

        $this->thankyou_page($order_id);
    }

    /**
     * Render bank-transfer instructions for the customer.
     *
     * @param  array<string, mixed>  $bankDetails
     */
    private function display_bank_transfer_instructions(array $bankDetails, WC_Order $order, bool $forEmail = false): void
    {
        if (! isset($bankDetails['financial_addresses']) || ! is_array($bankDetails['financial_addresses'])) {
            return;
        }

        echo '<section class="btpw-bank-transfer-details">';
        echo '<h2>'.esc_html__('Bank Transfer Instructions', 'zirkel-iban-for-woocommerce').'</h2>';
        echo '<p>'.esc_html__('Please transfer the funds to the following bank account:', 'zirkel-iban-for-woocommerce').'</p>';

        $sepaAddress = null;

        foreach ($bankDetails['financial_addresses'] as $address) {
            $type = (string) ($address['type'] ?? '');
            $rows = self::financialAddressRows($address);

            if ($rows === []) {
                continue;
            }

            if ($type === 'iban' && is_array($address['iban'] ?? null)) {
                $sepaAddress = $address['iban'];
            }

            echo '<div class="btpw-bank-details-box">';
            echo '<h3>'.esc_html(self::financialAddressLabel($type)).'</h3>';

            foreach ($rows as $label => $value) {
                // The value is monospaced so the customer can transcribe an
                // IBAN into their banking app without misreading characters,
                // which is the most error-prone step of paying this way.
                echo '<p class="btpw-detail"><span class="btpw-detail__label">'.esc_html($label).'</span> '
                    .'<span class="btpw-detail__value">'.esc_html($value).'</span></p>';
            }

            echo '</div>';
        }

        // GiroCode (EPC069-12) for SEPA/EUR on the thank-you page. JS-rendered,
        // so it is skipped in emails, where no script runs.
        // WC_Order::get_total() returns a numeric string, not a float.
        $total = (float) $order->get_total();
        $received = Amount::fromMinor((int) $order->get_meta('_btpw_amount_received'), $order->get_currency());
        $outstanding = $received > 0 && $received < $total ? $total - $received : $total;

        if (! $forEmail && $sepaAddress !== null) {
            $this->render_girocode($sepaAddress, $order, $outstanding, self::paymentReference($bankDetails));
        }

        echo '<div class="btpw-payment-details">';
        $price = static fn (float $amount): string => wc_price($amount, ['currency' => $order->get_currency()]);

        if ($received > 0 && $received < $total) {
            echo '<p><strong>'.esc_html__('Order total:', 'zirkel-iban-for-woocommerce').'</strong> '.wp_kses_post($price($total)).'</p>';
            echo '<p><strong>'.esc_html__('Already received:', 'zirkel-iban-for-woocommerce').'</strong> '.wp_kses_post($price($received)).'</p>';
            echo '<p><strong>'.esc_html__('Still outstanding:', 'zirkel-iban-for-woocommerce').'</strong> '.wp_kses_post($price($outstanding)).'</p>';
        } else {
            echo '<p><strong>'.esc_html__('Amount:', 'zirkel-iban-for-woocommerce').'</strong> '.wp_kses_post($price($total)).'</p>';
        }
        echo '<p><strong>'.esc_html__('Order Number:', 'zirkel-iban-for-woocommerce').'</strong> '.esc_html($order->get_order_number()).'</p>';

        $reference = self::paymentReference($bankDetails);

        if ($reference !== '') {
            echo '<p><strong>'.esc_html__('Payment reference:', 'zirkel-iban-for-woocommerce').'</strong> <span class="btpw-detail__value">'.esc_html($reference).'</span></p>';
        }

        if (isset($bankDetails['hosted_instructions_url'])) {
            echo '<p><a href="'.esc_url($bankDetails['hosted_instructions_url']).'" class="button" target="_blank" rel="noopener">'.esc_html__('View Full Instructions', 'zirkel-iban-for-woocommerce').'</a></p>';
        }
        echo '</div>';

        echo '<p class="btpw-important-notice">'.esc_html(self::referenceNotice($bankDetails)).'</p>';

        if ($sepaAddress !== null) {
            echo '<p class="btpw-vop-notice">'.esc_html(self::vopNotice()).'</p>';
        }

        echo '</section>';
    }

    /**
     * The reference Stripe matches an incoming transfer against.
     *
     * Each customer has their own virtual account, and Stripe reconciles by this reference or by
     * amount. The order number means nothing to Stripe, so it is the wrong thing to ask for.
     *
     * @param  array<string, mixed>  $bankDetails
     */
    public static function paymentReference(array $bankDetails): string
    {
        return is_string($bankDetails['reference'] ?? null) ? trim($bankDetails['reference']) : '';
    }

    /** @param  array<string, mixed>  $bankDetails */
    public static function referenceNotice(array $bankDetails): string
    {
        return self::paymentReference($bankDetails) !== ''
            ? __('Important: Please enter the payment reference exactly as shown, so your transfer is matched to this order automatically.', 'zirkel-iban-for-woocommerce')
            : __('Important: Please include your order number as the payment reference.', 'zirkel-iban-for-woocommerce');
    }

    /**
     * The Verification of Payee note shown alongside SEPA transfer details.
     *
     * Since 9 October 2025 the payer's bank checks the beneficiary name against
     * the IBAN before releasing a SEPA credit transfer. The payee of record here
     * is Stripe's business name rather than the shop name, so without this note
     * the customer reads their bank's mismatch warning as a sign of fraud and
     * abandons the transfer.
     */
    public static function vopNotice(): string
    {
        return (string) apply_filters(
            'btpw_vop_notice',
            __('Your bank checks the recipient name against the IBAN before releasing the transfer. Please enter the account holder name exactly as shown above. The payment is handled by our payment provider, so this name can differ from our shop name - that is normal.', 'zirkel-iban-for-woocommerce')
        );
    }

    /**
     * Human label for a Stripe financial-address type.
     */
    public static function financialAddressLabel(string $type): string
    {
        return match ($type) {
            'iban' => __('EU Bank Account (SEPA)', 'zirkel-iban-for-woocommerce'),
            'aba' => __('US Bank Account (ACH)', 'zirkel-iban-for-woocommerce'),
            'sort_code' => __('UK Bank Account (Bacs)', 'zirkel-iban-for-woocommerce'),
            'spei' => __('Mexican Bank Account (SPEI)', 'zirkel-iban-for-woocommerce'),
            'zengin' => __('Japanese Bank Account', 'zirkel-iban-for-woocommerce'),
            default => __('Bank Account', 'zirkel-iban-for-woocommerce'),
        };
    }

    /**
     * The label/value pairs to show for one Stripe financial address.
     *
     * The keys are Stripe's own: iban, aba, sort_code, spei, zengin. Earlier
     * versions looked for "sepa" and "ach", which Stripe never sends, so the
     * customer saw a heading and no bank details at all.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    public static function financialAddressRows(array $address): array
    {
        $type = (string) ($address['type'] ?? '');
        $data = is_array($address[$type] ?? null) ? $address[$type] : [];

        if ($data === []) {
            return [];
        }

        $rows = match ($type) {
            'iban' => [
                __('Account Holder Name:', 'zirkel-iban-for-woocommerce') => (string) ($data['account_holder_name'] ?? ''),
                __('IBAN:', 'zirkel-iban-for-woocommerce') => (string) ($data['iban'] ?? ''),
                __('BIC:', 'zirkel-iban-for-woocommerce') => (string) ($data['bic'] ?? ''),
            ],
            'aba' => [
                __('Account Number:', 'zirkel-iban-for-woocommerce') => (string) ($data['account_number'] ?? ''),
                __('Routing Number:', 'zirkel-iban-for-woocommerce') => (string) ($data['routing_number'] ?? ''),
                __('Bank Name:', 'zirkel-iban-for-woocommerce') => (string) ($data['bank_name'] ?? ''),
            ],
            'sort_code' => [
                __('Account Holder Name:', 'zirkel-iban-for-woocommerce') => (string) ($data['account_holder_name'] ?? ''),
                __('Account Number:', 'zirkel-iban-for-woocommerce') => (string) ($data['account_number'] ?? ''),
                __('Sort Code:', 'zirkel-iban-for-woocommerce') => (string) ($data['sort_code'] ?? ''),
            ],
            'spei' => [
                __('CLABE:', 'zirkel-iban-for-woocommerce') => (string) ($data['clabe'] ?? ''),
                __('Bank Name:', 'zirkel-iban-for-woocommerce') => (string) ($data['bank_name'] ?? ''),
            ],
            'zengin' => [
                __('Account Number:', 'zirkel-iban-for-woocommerce') => (string) ($data['account_number'] ?? ''),
                __('Bank Code:', 'zirkel-iban-for-woocommerce') => (string) ($data['bank_code'] ?? ''),
                __('Branch Code:', 'zirkel-iban-for-woocommerce') => (string) ($data['branch_code'] ?? ''),
            ],
            default => [],
        };

        return array_filter($rows, static fn (string $v): bool => $v !== '');
    }

    /**
     * Render a scannable GiroCode (EPC069-12) for a SEPA/EUR transfer.
     *
     * The amount is what is still outstanding and the remittance is Stripe's
     * payment reference, because Stripe reconciles by that reference and not by
     * the order number. Without a reference the order number stays as before.
     *
     * @param  array<string, mixed>  $sepa  The SEPA financial address.
     */
    private function render_girocode(array $sepa, WC_Order $order, float $amount, string $reference): void
    {
        if (strtoupper($order->get_currency()) !== 'EUR') {
            return;
        }

        // The beneficiary name must be the one the IBAN is registered under, or
        // the payer's bank reports a Verification of Payee mismatch on a payment
        // we generated ourselves. Falling back to the shop name guarantees that,
        // so drop the QR code instead and let the customer use the table above.
        $accountHolderName = trim((string) ($sepa['account_holder_name'] ?? ''));

        if ($accountHolderName === '') {
            return;
        }

        $payload = GiroCode::payload(
            $accountHolderName,
            (string) ($sepa['iban'] ?? ''),
            (string) ($sepa['bic'] ?? ''),
            $amount,
            $reference !== '' ? $reference : (string) $order->get_order_number()
        );

        if ($payload === null) {
            return;
        }

        wp_enqueue_script('btpw-qrcode', \BTPW_URL.'assets/js/vendor/qrcode.js', [], \BTPW_VERSION, true);
        wp_enqueue_script('btpw-girocode', \BTPW_URL.'assets/js/frontend-girocode.js', ['btpw-qrcode'], \BTPW_VERSION, true);

        // Base64 so newline separators survive HTML attribute normalisation.
        echo '<div class="btpw-girocode" data-girocode="'.esc_attr(base64_encode($payload)).'"></div>';
        echo '<span class="btpw-girocode__hint">'.esc_html__('Scan this GiroCode with your banking app to pre-fill the transfer.', 'zirkel-iban-for-woocommerce').'</span>';
    }

    /**
     * Append instructions to WooCommerce customer emails.
     */
    public function email_instructions(WC_Order $order, bool $sent_to_admin, bool $plain_text = false): void
    {
        if ($this->id !== $order->get_payment_method() || $sent_to_admin) {
            return;
        }

        $bankDetailsJson = $order->get_meta('_stripe_bank_transfer_details');

        if (empty($bankDetailsJson)) {
            return;
        }

        $bankDetails = json_decode($bankDetailsJson, true);

        if (! is_array($bankDetails)) {
            return;
        }

        if ($plain_text) {
            // A plain-text recipient still has to be able to pay; earlier this
            // returned early and sent them an email with no bank details.
            $this->display_bank_transfer_instructions_plain($bankDetails, $order);

            return;
        }

        $this->display_bank_transfer_instructions($bankDetails, $order, true);
    }

    /**
     * Plain-text rendering of the bank details for text-only emails.
     *
     * @param  array<string, mixed>  $bankDetails
     */
    private function display_bank_transfer_instructions_plain(array $bankDetails, WC_Order $order): void
    {
        if (! isset($bankDetails['financial_addresses']) || ! is_array($bankDetails['financial_addresses'])) {
            return;
        }

        echo "\n".esc_html__('Bank Transfer Instructions', 'zirkel-iban-for-woocommerce')."\n";
        echo esc_html__('Please transfer the funds to the following bank account:', 'zirkel-iban-for-woocommerce')."\n\n";

        $hasSepa = false;

        foreach ($bankDetails['financial_addresses'] as $address) {
            $rows = self::financialAddressRows($address);

            if ($rows === []) {
                continue;
            }

            $type = (string) ($address['type'] ?? '');

            if ($type === 'iban') {
                $hasSepa = true;
            }

            echo esc_html(self::financialAddressLabel($type))."\n";

            foreach ($rows as $label => $value) {
                echo esc_html($label.' '.$value)."\n";
            }

            echo "\n";
        }

        $reference = self::paymentReference($bankDetails);

        if ($reference !== '') {
            echo esc_html(__('Payment reference:', 'zirkel-iban-for-woocommerce').' '.$reference)."\n";
        }

        echo esc_html(self::referenceNotice($bankDetails))."\n";

        if ($hasSepa) {
            echo esc_html(self::vopNotice())."\n";
        }
    }

    /**
     * The order total in Stripe's smallest unit of the order currency (whole yen for JPY).
     * Also used by the webhook to check a paid amount against the order.
     */
    public static function get_order_total_in_cents(WC_Order $order): int
    {
        return Amount::toMinor($order->get_total(), $order->get_currency());
    }

    private function log(string $message, string $level = 'info'): void
    {
        if ($this->debug_mode && function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, ['source' => 'bank-transfer-payments']);
        }
    }
}
