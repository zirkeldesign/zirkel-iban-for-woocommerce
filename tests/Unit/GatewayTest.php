<?php

declare(strict_types=1);

use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;

describe('BankTransferGateway configuration', function (): void {
    it('keeps a stable gateway id for back-compatibility', function (): void {
        expect(BankTransferGateway::GATEWAY_ID)->toBe('stripe_bank_transfer');
    });

    it('registers the expected settings fields', function (): void {
        $gateway = new BankTransferGateway;

        expect($gateway->form_fields)->toHaveKeys([
            'enabled',
            'title',
            'description',
            'testmode',
            'test_secret_key',
            'live_secret_key',
            'webhook_secret',
            'transfer_type',
            'default_currency',
            'debug_mode',
        ]);
    });
});

describe('BankTransferGateway::build_payment_intent_data', function (): void {
    it('builds a customer_balance PaymentIntent from the order', function (): void {
        $gateway = new BankTransferGateway;
        $gateway->transfer_type = 'eu_bank_transfer';

        $order = new WC_Order(id: 4711, currency: 'EUR', total: 100.0);

        $data = $gateway->build_payment_intent_data($order);

        expect($data['amount'])->toBe(10000)
            ->and($data['currency'])->toBe('eur')
            ->and($data['allowed_payment_method_types'])->toBe(['customer_balance'])
            ->and($data)->not->toHaveKey('payment_method_types')
            ->and($data['payment_method_data']['type'])->toBe('customer_balance')
            ->and($data['payment_method_options']['customer_balance']['funding_type'])->toBe('bank_transfer')
            ->and($data['payment_method_options']['customer_balance']['bank_transfer']['type'])->toBe('eu_bank_transfer')
            ->and($data['confirm'])->toBeTrue();
    });

    it('attaches the order id and buyer details as metadata', function (): void {
        $gateway = new BankTransferGateway;

        $order = new WC_Order(id: 4711, currency: 'EUR', total: 50.0, email: 'ada@example.test');

        $data = $gateway->build_payment_intent_data($order);

        expect($data['metadata']['order_id'])->toBe(4711)
            ->and($data['metadata']['customer_email'])->toBe('ada@example.test')
            ->and($data['metadata']['customer_name'])->toBe('Ada Lovelace');
    });

    it('describes the order with its number and the site name', function (): void {
        $gateway = new BankTransferGateway;

        $order = new WC_Order(id: 4711, currency: 'EUR', total: 50.0);

        $data = $gateway->build_payment_intent_data($order);

        expect($data['description'])->toBe('Order 4711 from Test Shop');
    });

    it('converts the order total to the smallest currency unit', function (): void {
        $gateway = new BankTransferGateway;

        $order = new WC_Order(id: 1, currency: 'EUR', total: 12.34);

        $data = $gateway->build_payment_intent_data($order);

        expect($data['amount'])->toBe(1234);
    });
});

describe('Stripe customer_balance payload requirements', function (): void {
    it('sends the literal bank_transfer funding type, not the scheme', function (): void {
        $gateway = new BankTransferGateway;
        $data = $gateway->build_payment_intent_data(new WC_Order(id: 1));

        // Stripe rejects a scheme name here; funding_type is always literal.
        expect($data['payment_method_options']['customer_balance']['funding_type'])->toBe('bank_transfer');
    });

    it('confirms the intent so a virtual account is actually issued', function (): void {
        $data = (new BankTransferGateway)->build_payment_intent_data(new WC_Order(id: 1));

        expect($data['confirm'])->toBeTrue();
    });

    it('includes the customer whose cash balance funds the payment', function (): void {
        $data = (new BankTransferGateway)->build_payment_intent_data(new WC_Order(id: 1), 'cus_123');

        expect($data['customer'])->toBe('cus_123');
    });

    it('omits the customer key when none is supplied', function (): void {
        $data = (new BankTransferGateway)->build_payment_intent_data(new WC_Order(id: 1));

        expect($data)->not->toHaveKey('customer');
    });

    it('sets the localised IBAN country for EU transfers', function (): void {
        $gateway = new BankTransferGateway;
        $gateway->transfer_type = 'eu_bank_transfer';

        $data = $gateway->build_payment_intent_data(new WC_Order(id: 1));

        expect($data['payment_method_options']['customer_balance']['bank_transfer']['eu_bank_transfer']['country'])->toBe('DE');
    });

    it('omits the EU country block for non-EU schemes', function (): void {
        $gateway = new BankTransferGateway;
        $gateway->transfer_type = 'us_bank_transfer';

        $data = $gateway->build_payment_intent_data(new WC_Order(id: 1));

        expect($data['payment_method_options']['customer_balance']['bank_transfer'])->not->toHaveKey('eu_bank_transfer');
    });

    it('translates legacy stored transfer types', function (): void {
        expect(BankTransferGateway::normaliseTransferType('eu_bank_account'))->toBe('eu_bank_transfer')
            ->and(BankTransferGateway::normaliseTransferType('us_bank_account'))->toBe('us_bank_transfer')
            ->and(BankTransferGateway::normaliseTransferType('eu_bank_transfer'))->toBe('eu_bank_transfer');
    });
});

describe('Stripe minimum amount', function (): void {
    it('defaults to the 0.50 floor Stripe enforces', function (): void {
        expect((new BankTransferGateway)->minimum_amount())->toBe(0.50);
    });

    it('is available outside a cart context when enabled', function (): void {
        // Admin and REST have no cart; the gateway must not hide itself there.
        btpw_test_set_gateway_setting('enabled', 'yes');

        expect((new BankTransferGateway)->is_available())->toBeTrue();
    });

    it('stays unavailable while disabled', function (): void {
        btpw_test_set_gateway_setting('enabled', 'no');

        expect((new BankTransferGateway)->is_available())->toBeFalse();
    });
});

describe('Shop currency', function (): void {
    it('is hidden when the shop currency does not fit the transfer type', function (string $type, string $currency, bool $offered): void {
        btpw_test_set_gateway_setting('enabled', 'yes');
        btpw_test_set_gateway_setting('transfer_type', $type);
        btpw_test_set_option('woocommerce_currency', $currency);

        expect((new BankTransferGateway)->is_available())->toBe($offered);
    })->with([
        'EU transfer, euro' => ['eu_bank_transfer', 'EUR', true],
        'EU transfer, dollar' => ['eu_bank_transfer', 'USD', false],
        'EU transfer, franc' => ['eu_bank_transfer', 'CHF', false],
        'UK transfer, pound' => ['gb_bank_transfer', 'GBP', true],
        'UK transfer, euro' => ['gb_bank_transfer', 'EUR', false],
        'US transfer, dollar' => ['us_bank_transfer', 'USD', true],
        'Japanese transfer, yen' => ['jp_bank_transfer', 'JPY', true],
        'Mexican transfer, peso' => ['mx_bank_transfer', 'MXN', true],
        'legacy EU setting, dollar' => ['eu_bank_account', 'USD', false],
    ]);

    it('tells the merchant which currency the transfer type needs', function (): void {
        btpw_test_set_gateway_setting('transfer_type', 'eu_bank_transfer');
        btpw_test_set_option('woocommerce_currency', 'USD');

        expect((new BankTransferGateway)->currency_notice())->toContain('EUR')->toContain('USD');
    });

    it('has no notice when the currency fits', function (): void {
        btpw_test_set_gateway_setting('transfer_type', 'gb_bank_transfer');
        btpw_test_set_option('woocommerce_currency', 'GBP');

        expect((new BankTransferGateway)->currency_notice())->toBe('');
    });
});

describe('Stripe financial address rendering', function (): void {
    it('reads the iban type Stripe actually sends, not "sepa"', function (): void {
        $rows = BankTransferGateway::financialAddressRows([
            'type' => 'iban',
            'iban' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'account_holder_name' => 'Shop'],
        ]);

        expect(implode(' ', $rows))->toContain('DE89370400440532013000')
            ->and(implode(' ', $rows))->toContain('COBADEFFXXX');
    });

    it('reads the aba type Stripe actually sends, not "ach"', function (): void {
        $rows = BankTransferGateway::financialAddressRows([
            'type' => 'aba',
            'aba' => ['account_number' => '000123456789', 'routing_number' => '110000000'],
        ]);

        expect(implode(' ', $rows))->toContain('000123456789')
            ->and(implode(' ', $rows))->toContain('110000000');
    });

    it('supports sort_code, spei and zengin', function (): void {
        expect(BankTransferGateway::financialAddressRows(['type' => 'sort_code', 'sort_code' => ['account_number' => '1', 'sort_code' => '2']]))->not->toBeEmpty()
            ->and(BankTransferGateway::financialAddressRows(['type' => 'spei', 'spei' => ['clabe' => '3']]))->not->toBeEmpty()
            ->and(BankTransferGateway::financialAddressRows(['type' => 'zengin', 'zengin' => ['account_number' => '4']]))->not->toBeEmpty();
    });

    it('returns nothing for an unknown or empty address', function (): void {
        expect(BankTransferGateway::financialAddressRows(['type' => 'sepa', 'sepa' => ['iban' => 'x']]))->toBe([])
            ->and(BankTransferGateway::financialAddressRows(['type' => 'iban']))->toBe([]);
    });

    it('omits empty values rather than printing blank rows', function (): void {
        $rows = BankTransferGateway::financialAddressRows(['type' => 'iban', 'iban' => ['iban' => 'DE1', 'bic' => '']]);

        expect($rows)->toHaveCount(1);
    });

    it('shows the account holder name first, since VoP checks it against the IBAN', function (): void {
        $rows = BankTransferGateway::financialAddressRows([
            'type' => 'iban',
            'iban' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'account_holder_name' => 'Stripe Payments Europe, Limited'],
        ]);

        expect(array_key_first($rows))->toContain('Account Holder Name')
            ->and(reset($rows))->toBe('Stripe Payments Europe, Limited');
    });

    it('shows the account holder name first for UK sort_code accounts too', function (): void {
        $rows = BankTransferGateway::financialAddressRows([
            'type' => 'sort_code',
            'sort_code' => ['account_number' => '00012345', 'sort_code' => '108800', 'account_holder_name' => 'Acme Ltd'],
        ]);

        expect(array_key_first($rows))->toContain('Account Holder Name')
            ->and(reset($rows))->toBe('Acme Ltd');
    });

    it('labels each Stripe address type', function (): void {
        expect(BankTransferGateway::financialAddressLabel('iban'))->toContain('SEPA')
            ->and(BankTransferGateway::financialAddressLabel('aba'))->toContain('ACH')
            ->and(BankTransferGateway::financialAddressLabel('zengin'))->toContain('Japanese');
    });
});

describe('Verification of Payee notice', function (): void {
    function btpw_test_thankyou_html(array $ibanData): string
    {
        $order = new WC_Order(id: 4711, currency: 'EUR', total: 100.0);
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'financial_addresses' => [['type' => 'iban', 'iban' => $ibanData]],
        ]));
        $GLOBALS['btpw_test_orders'][4711] = $order;

        ob_start();
        (new BankTransferGateway)->thankyou_page(4711);

        return (string) ob_get_clean();
    }

    it('explains the bank name-match check on SEPA instructions', function (): void {
        $html = btpw_test_thankyou_html([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
            'account_holder_name' => 'Stripe Payments Europe, Limited',
        ]);

        expect($html)->toContain('btpw-vop-notice')
            ->and($html)->toContain('checks the recipient name against the IBAN');
    });

    it('leaves the notice off non-SEPA instructions', function (): void {
        $order = new WC_Order(id: 4712, currency: 'USD', total: 100.0);
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'financial_addresses' => [['type' => 'aba', 'aba' => ['account_number' => '000123456789', 'routing_number' => '110000000']]],
        ]));
        $GLOBALS['btpw_test_orders'][4712] = $order;

        ob_start();
        (new BankTransferGateway)->thankyou_page(4712);
        $html = (string) ob_get_clean();

        expect($html)->not->toContain('btpw-vop-notice');
    });

    it('lets a shop reword the notice via btpw_vop_notice', function (): void {
        add_filter('btpw_vop_notice', fn (): string => 'Bitte den Kontoinhaber exakt uebernehmen.');

        expect(BankTransferGateway::vopNotice())->toBe('Bitte den Kontoinhaber exakt uebernehmen.');
    });
});

describe('GiroCode beneficiary', function (): void {
    it('encodes the Stripe account holder name as the beneficiary', function (): void {
        $html = btpw_test_thankyou_html([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
            'account_holder_name' => 'Stripe Payments Europe, Limited',
        ]);

        expect($html)->toContain('btpw-girocode');

        preg_match('/data-girocode="([^"]+)"/', $html, $matches);

        expect(base64_decode($matches[1]))->toContain('Stripe Payments Europe, Limited');
    });

    it('drops the QR code rather than guessing a beneficiary Stripe did not send', function (): void {
        // Encoding the shop name here would pre-fill a payee that can never
        // match the IBAN, so the customer's bank flags our own payment.
        $html = btpw_test_thankyou_html([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);

        expect($html)->not->toContain('btpw-girocode')
            ->and($html)->not->toContain('Test Shop');
    });
});

describe('Transfer details on the My Account order', function (): void {
    function btpw_test_view_order_html(WC_Order $order): string
    {
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'financial_addresses' => [['type' => 'iban', 'iban' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'account_holder_name' => 'Stripe Payments Europe, Limited']]],
        ]));
        $GLOBALS['btpw_test_orders'][$order->get_id()] = $order;

        ob_start();
        (new BankTransferGateway)->view_order_instructions($order->get_id());

        return (string) ob_get_clean();
    }

    it('shows the details while the transfer is outstanding', function (): void {
        $order = new WC_Order(id: 4801, total: 89.0);
        $order->status = 'awaiting-transfer';

        $html = btpw_test_view_order_html($order);

        expect($html)->toContain('btpw-bank-transfer-details')
            ->and($html)->toContain('DE89370400440532013000')
            ->and($html)->not->toContain('Already received');
    });

    it('shows total, received and outstanding after a partial payment', function (): void {
        $order = new WC_Order(id: 4802, total: 89.0);
        $order->status = 'awaiting-transfer';
        $order->update_meta_data('_btpw_amount_received', '5000');

        $html = btpw_test_view_order_html($order);

        expect($html)->toContain('89.00 EUR')
            ->and($html)->toContain('Already received')
            ->and($html)->toContain('50.00 EUR')
            ->and($html)->toContain('39.00 EUR');
    });

    it('pre-fills the GiroCode with the outstanding amount and the Stripe reference', function (): void {
        $order = new WC_Order(id: 4804, total: 89.0);
        $order->status = 'awaiting-transfer';
        $order->update_meta_data('_btpw_amount_received', '6100');
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'reference' => 'TPSSJUNAM5GS',
            'financial_addresses' => [['type' => 'iban', 'iban' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'account_holder_name' => 'Stripe Payments Europe, Limited']]],
        ]));
        $GLOBALS['btpw_test_orders'][$order->get_id()] = $order;

        ob_start();
        (new BankTransferGateway)->view_order_instructions($order->get_id());
        $html = (string) ob_get_clean();

        preg_match('/data-girocode="([^"]+)"/', $html, $match);
        $payload = explode("\n", base64_decode($match[1] ?? ''));

        expect($payload[7] ?? null)->toBe('EUR28.00')
            ->and($payload[10] ?? null)->toBe('TPSSJUNAM5GS');
    });

    it('shows nothing once paid or for other gateways', function (string $status, string $method): void {
        $order = new WC_Order(id: 4803, total: 89.0, paymentMethod: $method);
        $order->status = $status;

        expect(btpw_test_view_order_html($order))->toBe('');
    })->with([
        'paid' => ['processing', 'stripe_bank_transfer'],
        'other gateway' => ['awaiting-transfer', 'stripe_cc'],
    ]);
});

describe('Payment reference', function (): void {
    it('shows the Stripe reference and asks for it instead of the order number', function (): void {
        $order = new WC_Order(id: 4901, total: 89.0);
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'reference' => 'K479RDBCZ3QA',
            'financial_addresses' => [['type' => 'iban', 'iban' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'account_holder_name' => 'Stripe Payments Europe, Limited']]],
        ]));
        $GLOBALS['btpw_test_orders'][4901] = $order;

        ob_start();
        (new BankTransferGateway)->thankyou_page(4901);
        $html = (string) ob_get_clean();

        expect($html)->toContain('K479RDBCZ3QA')
            ->and($html)->toContain('payment reference exactly as shown')
            ->and($html)->not->toContain('order number as the payment reference');
    });

    it('keeps asking for the order number when Stripe sent no reference', function (): void {
        expect(BankTransferGateway::paymentReference([]))->toBe('')
            ->and(BankTransferGateway::referenceNotice([]))->toContain('order number as the payment reference');
    });
});

describe('BankTransferGateway::enqueue_frontend_assets', function (): void {
    it('loads the instruction styles where the GiroCode is shown', function (string $endpoint): void {
        $GLOBALS['btpw_test_endpoint'] = $endpoint;

        (new BankTransferGateway)->enqueue_frontend_assets();

        expect($GLOBALS['btpw_test_enqueued_styles'])->toBe(['btpw-frontend-bank-transfer']);
    })->with(['checkout', 'order-received', 'view-order']);

    it('leaves other pages alone', function (): void {
        $GLOBALS['btpw_test_endpoint'] = 'orders';

        (new BankTransferGateway)->enqueue_frontend_assets();

        expect($GLOBALS['btpw_test_enqueued_styles'])->toBe([]);
    });
});
