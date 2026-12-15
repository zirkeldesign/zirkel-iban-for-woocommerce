<?php

declare(strict_types=1);

use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;

// Test-only constants: real ones would stay defined for every later test in the process.
define('BTPW_PEST_LIVE_SECRET_KEY', 'sk_live_from_config');
define('BTPW_PEST_WEBHOOK_SECRET', 'whsec_from_config');

describe('BankTransferGateway secret settings', function (): void {
    it('never renders a stored secret into the settings page', function (): void {
        $gateway = new BankTransferGateway;
        $gateway->settings['live_secret_key'] = 'sk_live_stored';

        $html = $gateway->generate_password_html('live_secret_key', []);

        expect($html)->not->toContain('sk_live_stored')
            ->and($html)->toContain('Leave empty to keep it')
            ->and($gateway->settings['live_secret_key'])->toBe('sk_live_stored');
    });

    it('keeps the stored secret when the field is submitted empty', function (): void {
        $gateway = new BankTransferGateway;
        $gateway->settings['webhook_secret'] = 'whsec_stored';

        expect($gateway->validate_password_field('webhook_secret', ''))->toBe('whsec_stored')
            ->and($gateway->validate_password_field('webhook_secret', ' whsec_new '))->toBe('whsec_new');
    });

    it('lets a wp-config.php constant win over the stored setting', function (): void {
        BankTransferGateway::$secretConstants['live_secret_key'] = 'BTPW_PEST_LIVE_SECRET_KEY';
        BankTransferGateway::$secretConstants['webhook_secret'] = 'BTPW_PEST_WEBHOOK_SECRET';
        btpw_test_set_gateway_setting('testmode', 'no');
        btpw_test_set_gateway_setting('live_secret_key', 'sk_live_stored');
        btpw_test_set_gateway_setting('webhook_secret', 'whsec_stored');

        $gateway = new BankTransferGateway;

        expect($gateway->live_secret_key)->toBe('sk_live_from_config')
            ->and($gateway->secret_key)->toBe('sk_live_from_config')
            ->and($gateway->secret_option('webhook_secret'))->toBe('whsec_from_config')
            ->and($gateway->secret_option('test_secret_key'))->toBe('');
    });

    it('renders a constant-backed field disabled, without the value', function (): void {
        BankTransferGateway::$secretConstants['live_secret_key'] = 'BTPW_PEST_LIVE_SECRET_KEY';

        $html = (new BankTransferGateway)->generate_password_html('live_secret_key', []);

        expect($html)->toContain(' disabled')
            ->and($html)->toContain('BTPW_PEST_LIVE_SECRET_KEY')
            ->and($html)->not->toContain('sk_live_from_config');
    });

    it('does not wipe the stored option when a constant-backed field is saved', function (): void {
        BankTransferGateway::$secretConstants['live_secret_key'] = 'BTPW_PEST_LIVE_SECRET_KEY';
        $gateway = new BankTransferGateway;
        $gateway->settings['live_secret_key'] = 'sk_live_stored';

        // A disabled input is not submitted, so WooCommerce passes null.
        expect($gateway->validate_password_field('live_secret_key', null))->toBe('sk_live_stored');
    });

    it('leaves other password fields alone', function (): void {
        expect((new BankTransferGateway)->validate_password_field('other', ''))->toBe('');
    });
});
