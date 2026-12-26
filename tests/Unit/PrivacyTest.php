<?php

declare(strict_types=1);

use ZirkelDesign\BankTransfersForWooCommerce\Privacy;

function btpw_privacy_order(string $method = 'stripe_bank_transfer'): WC_Order
{
    $order = new WC_Order(7, paymentMethod: $method);
    $order->update_meta_data('_stripe_customer_id', 'cus_123');
    $order->update_meta_data('_stripe_payment_intent_id', 'pi_123');
    $order->update_meta_data('_stripe_bank_transfer_details', json_encode(['financial_addresses' => [
        ['type' => 'iban', 'iban' => ['account_holder_name' => 'Shop', 'iban' => 'DE00123', 'bic' => 'STRIDEX']],
    ]]));

    return $order;
}

it('adds the customer ID and the virtual account to the order export', function (): void {
    $data = (new Privacy)->exportOrder([['name' => 'Order', 'value' => '7']], btpw_privacy_order());

    expect($data)->toBe([
        ['name' => 'Order', 'value' => '7'],
        ['name' => 'Stripe customer ID', 'value' => 'cus_123'],
        ['name' => 'Account Holder Name', 'value' => 'Shop'],
        ['name' => 'IBAN', 'value' => 'DE00123'],
        ['name' => 'BIC', 'value' => 'STRIDEX'],
    ]);
});

it('leaves orders of other gateways alone', function (): void {
    $order = btpw_privacy_order('stripe');
    $order->update_meta_data('_stripe_bank_transfer_details', '');
    (new Privacy)->eraseOrder($order);

    expect((new Privacy)->exportOrder([], $order))->toBe([])
        ->and($order->get_meta('_stripe_customer_id'))->toBe('cus_123');
});

it('removes the customer ID and bank details but keeps the payment intent when an order is anonymized', function (): void {
    $order = btpw_privacy_order();

    (new Privacy)->eraseOrder($order);

    expect($order->get_meta('_stripe_customer_id'))->toBe('')
        ->and($order->get_meta('_stripe_bank_transfer_details'))->toBe('')
        ->and($order->get_meta('_stripe_payment_intent_id'))->toBe('pi_123')
        ->and($order->saved)->toBeTrue();
});

it('exports and erases the customer ID of a user and names it for Stripe', function (): void {
    btpw_test_set_option('users', ['ada@example.test' => 5]);
    update_user_meta(5, '_stripe_customer_id', 'cus_555');
    $privacy = new Privacy;

    expect($privacy->exportUser('ada@example.test')['data'][0]['data'])->toBe([['name' => 'Stripe customer ID', 'value' => 'cus_555']]);

    $result = $privacy->eraseUser('ada@example.test');

    expect($result['items_removed'])->toBeTrue()
        ->and($result['messages'][0])->toContain('cus_555')
        ->and(get_user_meta(5, '_stripe_customer_id', true))->toBe('')
        ->and($privacy->exportUser('ada@example.test')['data'])->toBe([]);
});

it('keeps the customer ID of a user while one of their orders still carries it', function (): void {
    btpw_test_set_option('users', ['ada@example.test' => 5]);
    update_user_meta(5, '_stripe_customer_id', 'cus_555');
    $order = btpw_privacy_order();
    $order->customerId = 5;
    $GLOBALS['btpw_test_orders'][7] = $order;

    $result = (new Privacy)->eraseUser('ada@example.test');

    expect($result['items_removed'])->toBeFalse()
        ->and($result['items_retained'])->toBeTrue()
        ->and($result['messages'][0])->toContain('cus_555')
        ->and(get_user_meta(5, '_stripe_customer_id', true))->toBe('cus_555');

    (new Privacy)->eraseOrder($order);

    expect((new Privacy)->eraseUser('ada@example.test')['items_removed'])->toBeTrue();
});

it('covers an order that carries our bank details after a switch to another gateway', function (): void {
    $order = btpw_privacy_order('stripe');

    expect((new Privacy)->exportOrder([], $order))->toHaveCount(4);

    (new Privacy)->eraseOrder($order);

    expect($order->get_meta('_stripe_bank_transfer_details'))->toBe('');
});

it('reports nothing for an unknown email or a user without a customer ID', function (): void {
    btpw_test_set_option('users', ['bob@example.test' => 6]);
    $privacy = new Privacy;

    foreach (['nobody@example.test', 'bob@example.test'] as $email) {
        expect($privacy->exportUser($email))->toBe(['data' => [], 'done' => true])
            ->and($privacy->eraseUser($email))->toBe(['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true]);
    }
});

it('registers the exporter and eraser', function (): void {
    $privacy = new Privacy;

    expect($privacy->registerExporter([]))->toHaveKey('zirkel-iban-for-woocommerce')
        ->and($privacy->registerEraser([]))->toHaveKey('zirkel-iban-for-woocommerce');
});
