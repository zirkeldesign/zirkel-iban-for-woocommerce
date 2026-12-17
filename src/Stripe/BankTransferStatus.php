<?php

declare(strict_types=1);

namespace ZirkelDesign\BankTransfersForWooCommerce\Stripe;

use Throwable;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads whether a Stripe account accepts bank transfers (`customer_balance`).
 *
 * The switch in the dashboard's payment method settings is the account's
 * default payment method configuration, so that is what is read here. Its
 * `available` flag is only true once the preference is on and Stripe has
 * activated the method. The account's `capabilities` hash is no help: for a
 * direct account it does not list bank transfers at all.
 *
 * Read only. The default configuration is shared with every other Stripe
 * checkout on the account, so the plugin never writes to it.
 */
final class BankTransferStatus
{
    public const ACTIVE = 'active';

    /** Switched on, but Stripe has not activated it yet. */
    public const PENDING = 'pending';

    public const OFF = 'off';

    /** No key, no default configuration, or the API refused the request. */
    public const UNKNOWN = 'unknown';

    public static function forKey(string $secretKey): string
    {
        try {
            $client = ClientFactory::make($secretKey);
            $configurations = $client?->paymentMethodConfigurations->all(['limit' => 100]);
        } catch (Throwable) {
            return self::UNKNOWN;
        }

        foreach ($configurations->data ?? [] as $configuration) {
            // Connect platforms keep their own default per application.
            if (empty($configuration->is_default) || ! empty($configuration->application)) {
                continue;
            }

            $method = $configuration->customer_balance ?? null;

            if (! empty($method->available)) {
                return self::ACTIVE;
            }

            return ($method->display_preference->value ?? 'off') === 'on' ? self::PENDING : self::OFF;
        }

        return self::UNKNOWN;
    }

    /**
     * Payment method settings in the Stripe dashboard for the key's account and mode.
     *
     * The account ID matters: without it the dashboard opens whichever account
     * is selected in the browser, which for a sandbox key is a different account.
     */
    public static function dashboardUrl(string $secretKey, bool $testmode): string
    {
        try {
            $accountId = (string) (ClientFactory::make($secretKey)?->accounts->retrieve()->id ?? '');
        } catch (Throwable) {
            $accountId = '';
        }

        $account = preg_match('/^acct_[A-Za-z0-9]+$/', $accountId) === 1 ? $accountId.'/' : '';

        return 'https://dashboard.stripe.com/'.$account.($testmode ? 'test/' : '').'settings/payment_methods';
    }
}
