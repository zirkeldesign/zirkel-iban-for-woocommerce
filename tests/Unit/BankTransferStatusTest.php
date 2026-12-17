<?php

declare(strict_types=1);

use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;
use ZirkelDesign\BankTransfersForWooCommerce\Stripe\BankTransferStatus;
use ZirkelDesign\BankTransfersForWooCommerce\Stripe\ClientFactory;

/**
 * Answer every key with a payment method configuration list, or throw.
 *
 * @param  array<string, array<int, object>|Throwable>  $byKey  Configurations per secret key.
 */
function btpw_fake_configurations(array $byKey): void
{
    ClientFactory::override(fn (string $key): object => (object) [
        'accounts' => new class('acct_'.preg_replace('/[^A-Za-z0-9]/', '', $key))
        {
            public function __construct(private string $id) {}

            public function retrieve(): object
            {
                return (object) ['id' => $this->id];
            }
        },
        'paymentMethodConfigurations' => new class($byKey[$key] ?? [])
        {
            /** @param array<int, object>|Throwable $data */
            public function __construct(private array|Throwable $data) {}

            /** @param array<string, mixed> $params */
            public function all(array $params = []): object
            {
                if ($this->data instanceof Throwable) {
                    throw $this->data;
                }

                return (object) ['data' => $this->data];
            }
        },
    ]);
}

function btpw_configuration(bool $available, string $value, bool $default = true, ?string $application = null): object
{
    return (object) [
        'is_default' => $default,
        'application' => $application,
        'customer_balance' => (object) [
            'available' => $available,
            'display_preference' => (object) ['value' => $value],
        ],
    ];
}

describe('BankTransferStatus::forKey', function (): void {
    it('reads the default configuration', function (object $configuration, string $expected): void {
        btpw_fake_configurations(['sk' => [btpw_configuration(false, 'off', default: false), $configuration]]);

        expect(BankTransferStatus::forKey('sk'))->toBe($expected);
    })->with([
        'available' => [btpw_configuration(true, 'on'), BankTransferStatus::ACTIVE],
        'on, not yet activated' => [btpw_configuration(false, 'on'), BankTransferStatus::PENDING],
        'off' => [btpw_configuration(false, 'off'), BankTransferStatus::OFF],
    ]);

    it('ignores a Connect application default', function (): void {
        btpw_fake_configurations(['sk' => [btpw_configuration(true, 'on', application: 'ca_other')]]);

        expect(BankTransferStatus::forKey('sk'))->toBe(BankTransferStatus::UNKNOWN);
    });

    it('is unknown when Stripe refuses the request', function (): void {
        btpw_fake_configurations(['sk' => new RuntimeException('restricted key')]);

        expect(BankTransferStatus::forKey('sk'))->toBe(BankTransferStatus::UNKNOWN);
    });

    it('is unknown without a key', function (): void {
        expect(BankTransferStatus::forKey(''))->toBe(BankTransferStatus::UNKNOWN);
    });
});

describe('Bank transfer status notice', function (): void {
    it('reports each mode with its own key and links to Stripe where it is not active', function (): void {
        btpw_test_set_gateway_setting('live_secret_key', 'sk_live_x');
        btpw_test_set_gateway_setting('test_secret_key', 'sk_test_x');
        btpw_fake_configurations([
            'sk_live_x' => [btpw_configuration(false, 'off')],
            'sk_test_x' => [btpw_configuration(true, 'on')],
        ]);

        $notice = (new BankTransferGateway)->bank_transfer_status_notice();

        expect($notice)->toContain('notice-warning')
            ->toContain('Live mode:</strong> switched off.')
            ->toContain('Test mode:</strong> active.')
            ->toContain('https://dashboard.stripe.com/acct_sklivex/settings/payment_methods')
            ->not->toContain('/test/');
    });

    it('links to the test mode of the key\'s own account', function (): void {
        btpw_fake_configurations([]);

        expect(BankTransferStatus::dashboardUrl('sk_test_x', true))
            ->toBe('https://dashboard.stripe.com/acct_sktestx/test/settings/payment_methods');
    });

    it('falls back to the selected account when the account cannot be read', function (): void {
        expect(BankTransferStatus::dashboardUrl('', false))
            ->toBe('https://dashboard.stripe.com/settings/payment_methods');
    });

    it('is a success notice when every mode is active', function (): void {
        btpw_test_set_gateway_setting('test_secret_key', 'sk_test_x');
        btpw_fake_configurations(['sk_test_x' => [btpw_configuration(true, 'on')]]);

        $notice = (new BankTransferGateway)->bank_transfer_status_notice();

        expect($notice)->toContain('notice-success')->not->toContain('Live mode');
    });

    it('is empty without any key', function (): void {
        expect((new BankTransferGateway)->bank_transfer_status_notice())->toBe('');
    });
});
