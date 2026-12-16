<?php

declare(strict_types=1);

/**
 * The "Awaiting Bank Transfer" status against a real WordPress and WooCommerce.
 */
describe('the awaiting-transfer order status', function (): void {
    it('is registered like WooCommerce\'s own statuses: not public, but listed in the admin', function (): void {
        $status = get_post_status_object('wc-awaiting-transfer');

        expect($status)->not->toBeNull()
            ->and($status->public)->toBeFalse()
            ->and($status->show_in_admin_all_list)->toBeTrue()
            ->and($status->show_in_admin_status_list)->toBeTrue()
            ->and(wc_get_order_statuses())->toHaveKey('wc-awaiting-transfer');
    });

    it('is found by order queries and can still be paid on the order-pay page', function (): void {
        $order = wc_create_order();
        $order->set_total('10.00');
        $order->set_status('awaiting-transfer');
        $order->save();

        try {
            $found = wc_get_orders(['status' => 'awaiting-transfer', 'limit' => -1, 'return' => 'ids']);

            expect($found)->toContain($order->get_id())
                ->and(wc_get_order($order->get_id())->needs_payment())->toBeTrue();
        } finally {
            $order->delete(true);
        }
    });
});
