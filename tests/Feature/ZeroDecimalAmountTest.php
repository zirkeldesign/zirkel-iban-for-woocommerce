<?php

declare(strict_types=1);

use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;
use ZirkelDesign\BankTransfersForWooCommerce\Payment\Amount;
use ZirkelDesign\BankTransfersForWooCommerce\Webhook\WebhookHandler;

describe('Amount', function (): void {
    it('converts to and from the smallest unit', function (float $amount, string $currency, int $minor): void {
        expect(Amount::toMinor($amount, $currency))->toBe($minor)
            ->and(Amount::fromMinor($minor, $currency))->toBe($amount);
    })->with([
        'EUR in cents' => [12.34, 'EUR', 1234],
        'lower-case eur as Stripe sends it' => [89.0, 'eur', 8900],
        'JPY in whole yen' => [1000.0, 'JPY', 1000],
        'lower-case jpy as Stripe sends it' => [1500.0, 'jpy', 1500],
    ]);

    it('accepts the numeric string WooCommerce returns as order total', function (): void {
        expect(Amount::toMinor('19.99', 'EUR'))->toBe(1999)
            ->and(Amount::toMinor('1000', 'JPY'))->toBe(1000);
    });
});

describe('Payment amounts in zero-decimal currencies', function (): void {
    it('sends the order total in the smallest unit of its currency', function (string $currency, float $total, int $amount): void {
        $order = new WC_Order(id: 1300, currency: $currency, total: $total);

        $data = (new BankTransferGateway)->build_payment_intent_data($order, 'cus_test');

        expect($data['amount'])->toBe($amount)
            ->and($data['currency'])->toBe(strtolower($currency));
    })->with([
        'JPY 1000' => ['JPY', 1000.0, 1000],
        'EUR 100' => ['EUR', 100.0, 10000],
    ]);

    it('refunds in the smallest unit of the order currency', function (string $currency, float $refund, int $amount): void {
        $gateway = btpw_configured_gateway();
        $order = new WC_Order(id: 1301, currency: $currency, total: 2000.0);
        $order->update_meta_data('_stripe_payment_intent_id', 'pi_refund_minor');
        $GLOBALS['btpw_test_orders'][1301] = $order;

        $gateway->process_refund(1301, $refund);

        expect($GLOBALS['btpw_test_last_refund']['amount'])->toBe($amount);
    })->with([
        'JPY 500' => ['JPY', 500.0, 500],
        'EUR 12.34' => ['EUR', 12.34, 1234],
    ]);

    it('marks the order paid only when Stripe reports the order total', function (string $currency, float $total, int $amount, bool $paid): void {
        $order = new WC_Order(id: 1302, currency: $currency, total: $total);
        $order->update_meta_data('_stripe_payment_intent_id', 'pi_minor');
        $GLOBALS['btpw_test_orders'][1302] = $order;

        (new WebhookHandler)->dispatch(['type' => 'payment_intent.succeeded', 'data' => ['object' => [
            'id' => 'pi_minor',
            'metadata' => ['order_id' => 1302],
            'amount' => $amount,
            'currency' => strtolower($currency),
        ]]]);

        expect($order->completed_with !== null)->toBe($paid);
    })->with([
        'JPY 1000 paid as 1000' => ['JPY', 1000.0, 1000, true],
        'JPY 1000 paid as 100000' => ['JPY', 1000.0, 100000, false],
        'EUR 100 paid as 10000' => ['EUR', 100.0, 10000, true],
        'EUR 100 paid as 100' => ['EUR', 100.0, 100, false],
    ]);

    it('writes partial payments in the order currency into the note', function (): void {
        $order = new WC_Order(id: 1303, currency: 'JPY', total: 1000.0);
        $GLOBALS['btpw_test_orders'][1303] = $order;

        (new WebhookHandler)->dispatch(['type' => 'payment_intent.partially_funded', 'data' => ['object' => [
            'id' => 'pi_jpy_partial',
            'metadata' => ['order_id' => 1303],
            'amount' => 1000,
            'currency' => 'jpy',
            'next_action' => ['display_bank_transfer_instructions' => ['amount_remaining' => 600]],
        ]]]);

        expect($order->get_meta('_btpw_amount_received'))->toBe('400')
            ->and(implode(' ', $order->notes))->toContain('400.00 JPY of 1000.00 JPY')
            ->and(implode(' ', $order->notes))->toContain('outstanding: 600.00 JPY');
    });

    it('shows received and outstanding amounts in the order currency', function (string $currency, float $total, string $received, array $shown): void {
        $order = new WC_Order(id: 1304, currency: $currency, total: $total);
        $order->status = 'awaiting-transfer';
        $order->update_meta_data('_btpw_amount_received', $received);
        $order->update_meta_data('_stripe_bank_transfer_details', (string) wp_json_encode([
            'financial_addresses' => [['type' => 'zengin', 'zengin' => ['account_number' => '1234567', 'bank_code' => '0001', 'branch_code' => '001']]],
        ]));
        $GLOBALS['btpw_test_orders'][1304] = $order;

        ob_start();
        (new BankTransferGateway)->view_order_instructions(1304);
        $html = (string) ob_get_clean();

        foreach ($shown as $text) {
            expect($html)->toContain($text);
        }
    })->with([
        'JPY' => ['JPY', 1000.0, '400', ['1000.00 JPY', '400.00 JPY', '600.00 JPY']],
        'EUR' => ['EUR', 89.0, '5000', ['89.00 EUR', '50.00 EUR', '39.00 EUR']],
    ]);
});
