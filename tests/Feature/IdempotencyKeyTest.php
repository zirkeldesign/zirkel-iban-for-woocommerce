<?php

declare(strict_types=1);

/**
 * @return array<string, mixed>
 */
function btpw_last_stripe_options(string $resource): array
{
    $calls = $GLOBALS['btpw_test_stripe_options'][$resource] ?? [];

    return end($calls) ?: [];
}

describe('Stripe idempotency keys', function (): void {
    it('sends the same PaymentIntent key when the same attempt is retried', function (): void {
        btpw_configured_gateway()->create_bank_transfer_for_order(new WC_Order(id: 700));
        $first = btpw_last_stripe_options('paymentIntents')['idempotency_key'];

        btpw_configured_gateway()->create_bank_transfer_for_order(new WC_Order(id: 700));

        expect($first)->toStartWith('btpw-pi-700-1-')
            ->and(btpw_last_stripe_options('paymentIntents')['idempotency_key'])->toBe($first);
    });

    it('sends a new PaymentIntent key for a second order-pay attempt', function (): void {
        $gateway = btpw_configured_gateway();
        $order = new WC_Order(id: 701);

        $gateway->create_bank_transfer_for_order($order);
        $first = btpw_last_stripe_options('paymentIntents')['idempotency_key'];
        $gateway->create_bank_transfer_for_order($order);
        $second = btpw_last_stripe_options('paymentIntents')['idempotency_key'];

        expect($second)->toStartWith('btpw-pi-701-2-')
            ->and($second)->not->toBe($first);
    });

    it('sends a key when it creates a Stripe customer', function (): void {
        btpw_configured_gateway()->create_bank_transfer_for_order(new WC_Order(id: 702));

        expect(btpw_last_stripe_options('customers')['idempotency_key'])->toStartWith('btpw-cus-');
    });

    it('derives the refund key from the WooCommerce refund being created', function (): void {
        $gateway = btpw_configured_gateway();
        $order = new WC_Order(id: 703);
        $order->update_meta_data('_stripe_payment_intent_id', 'pi_refund');
        $GLOBALS['btpw_test_orders'][703] = $order;

        $gateway->remember_refund(new WC_Order_Refund(55, 703));
        $gateway->process_refund(703, 5.0);
        $first = btpw_last_stripe_options('refunds')['idempotency_key'];

        // A second refund of the same amount is a separate refund, not a retry.
        $gateway->remember_refund(new WC_Order_Refund(56, 703));
        $gateway->process_refund(703, 5.0);

        expect($first)->toStartWith('btpw-re-55-')
            ->and(btpw_last_stripe_options('refunds')['idempotency_key'])->toStartWith('btpw-re-56-');
    });

    it('sends no refund key without a matching WooCommerce refund', function (): void {
        $gateway = btpw_configured_gateway();
        $order = new WC_Order(id: 704);
        $order->update_meta_data('_stripe_payment_intent_id', 'pi_refund');
        $GLOBALS['btpw_test_orders'][704] = $order;

        $gateway->process_refund(704);
        $withoutRefund = btpw_last_stripe_options('refunds');

        $gateway->remember_refund(new WC_Order_Refund(57, 999));
        $gateway->process_refund(704);

        expect($withoutRefund)->toBe([])
            ->and(btpw_last_stripe_options('refunds'))->toBe([]);
    });
});
