<?php

declare(strict_types=1);

namespace ZirkelDesign\BankTransfersForWooCommerce;

use WC_Order;
use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Hooks the plugin's data into the WordPress and WooCommerce privacy tools.
 *
 * The Stripe customer ID and the virtual bank account sit on the order and on
 * the user. WooCommerce exports and anonymizes orders on its own; this adds
 * our fields to that, plus a user exporter and eraser for the customer ID.
 * The payment intent IDs stay on the order because refunds need them; the
 * intents at Stripe carry the customer's name and email in their metadata.
 */
final class Privacy
{
    public const CUSTOMER_META = '_stripe_customer_id';

    public const DETAILS_META = '_stripe_bank_transfer_details';

    private const ID = 'zirkel-iban-for-woocommerce';

    public function register(): void
    {
        add_action('admin_init', [$this, 'policyContent']);
        add_filter('woocommerce_privacy_export_order_personal_data', [$this, 'exportOrder'], 10, 2);
        add_action('woocommerce_privacy_remove_order_personal_data', [$this, 'eraseOrder']);
        add_filter('wp_privacy_personal_data_exporters', [$this, 'registerExporter']);
        // After WooCommerce's order eraser, so orders anonymized in the same request no longer hold the ID.
        add_filter('wp_privacy_personal_data_erasers', [$this, 'registerEraser'], 20);
    }

    public function policyContent(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            'Zirkel Virtual IBAN for WooCommerce',
            '<p>'.esc_html__('When you pay by bank transfer, we send your name, your email address, the order number and the order total to Stripe (Stripe Payments Europe, Ltd.). Stripe creates a customer record for you and a virtual bank account (IBAN) that you transfer the money to.', 'zirkel-iban-for-woocommerce').'</p>'
            .'<p>'.esc_html__('We store the Stripe customer ID with your account and your orders, and the bank details of the virtual account with the order, so that we can match your transfer to the order and refund it if needed. Stripe tells us when the money arrives.', 'zirkel-iban-for-woocommerce').'</p>'
            .'<p>'.sprintf(
                /* translators: %s: link to the Stripe privacy policy */
                esc_html__('Stripe processes this data under its own privacy policy: %s', 'zirkel-iban-for-woocommerce'),
                '<a href="https://stripe.com/privacy">https://stripe.com/privacy</a>'
            ).'</p>'
        );
    }

    /**
     * Adds the Stripe customer ID and the virtual bank account to WooCommerce's
     * export of an order paid with this gateway.
     *
     * @param  array<int, array{name: string, value: string}>  $data
     * @return array<int, array{name: string, value: string}>
     */
    public function exportOrder(array $data, WC_Order $order): array
    {
        if (! self::isOurs($order)) {
            return $data;
        }

        $customerId = (string) $order->get_meta(self::CUSTOMER_META);

        if ($customerId !== '') {
            $data[] = ['name' => __('Stripe customer ID', 'zirkel-iban-for-woocommerce'), 'value' => $customerId];
        }

        $details = json_decode((string) $order->get_meta(self::DETAILS_META), true);

        foreach ((is_array($details) ? (array) ($details['financial_addresses'] ?? []) : []) as $address) {
            if (! is_array($address)) {
                continue;
            }

            foreach (BankTransferGateway::financialAddressRows($address) as $label => $value) {
                $data[] = ['name' => rtrim($label, ':'), 'value' => $value];
            }
        }

        return $data;
    }

    /**
     * Runs when WooCommerce anonymizes an order: the virtual bank account and
     * the Stripe customer ID go with the rest of the customer's data.
     */
    public function eraseOrder(WC_Order $order): void
    {
        if (! self::isOurs($order)) {
            return;
        }

        $order->delete_meta_data(self::CUSTOMER_META);
        $order->delete_meta_data(self::DETAILS_META);
        // WooCommerce fires this after it saved the anonymized order.
        $order->save();
    }

    /**
     * @param  array<string, array<string, mixed>>  $exporters
     * @return array<string, array<string, mixed>>
     */
    public function registerExporter(array $exporters): array
    {
        $exporters[self::ID] = [
            'exporter_friendly_name' => __('Stripe customer (Virtual IBAN)', 'zirkel-iban-for-woocommerce'),
            'callback' => [$this, 'exportUser'],
        ];

        return $exporters;
    }

    /**
     * @param  array<string, array<string, mixed>>  $erasers
     * @return array<string, array<string, mixed>>
     */
    public function registerEraser(array $erasers): array
    {
        $erasers[self::ID] = [
            'eraser_friendly_name' => __('Stripe customer (Virtual IBAN)', 'zirkel-iban-for-woocommerce'),
            'callback' => [$this, 'eraseUser'],
        ];

        return $erasers;
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public function exportUser(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        $customerId = $user === false ? '' : (string) get_user_meta((int) $user->ID, self::CUSTOMER_META, true);

        if ($customerId === '') {
            return ['data' => [], 'done' => true];
        }

        return [
            'data' => [[
                'group_id' => 'user',
                'group_label' => __('User', 'zirkel-iban-for-woocommerce'),
                'item_id' => 'user',
                'data' => [['name' => __('Stripe customer ID', 'zirkel-iban-for-woocommerce'), 'value' => $customerId]],
            ]],
            'done' => true,
        ];
    }

    /**
     * Removes the customer ID from the user, unless an order of the user still
     * carries it: the gateway would copy it back from there, so it stays until
     * WooCommerce anonymizes those orders. The record at Stripe stays either
     * way, so the message names it.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
     */
    public function eraseUser(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        $customerId = $user === false ? '' : (string) get_user_meta((int) $user->ID, self::CUSTOMER_META, true);

        if ($user === false || $customerId === '') {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Limit 1, one customer's orders, only on an erasure request.
        $onOrders = wc_get_orders([
            'customer_id' => (int) $user->ID,
            'limit' => 1,
            'return' => 'ids',
            'meta_query' => [['key' => self::CUSTOMER_META, 'compare' => 'EXISTS']],
        ]);
        // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

        if ($onOrders !== []) {
            return [
                'items_removed' => false,
                'items_retained' => true,
                'messages' => [sprintf(
                    /* translators: %s: Stripe customer ID, e.g. cus_123 */
                    __('The Stripe customer ID %s was kept because orders of this user still carry it. It goes when WooCommerce removes the personal data from those orders.', 'zirkel-iban-for-woocommerce'),
                    $customerId
                )],
                'done' => true,
            ];
        }

        delete_user_meta((int) $user->ID, self::CUSTOMER_META);

        return [
            'items_removed' => true,
            'items_retained' => false,
            'messages' => [sprintf(
                /* translators: %s: Stripe customer ID, e.g. cus_123 */
                __('The Stripe customer %s still exists at Stripe, with any balance it holds. Delete it in the Stripe Dashboard as well.', 'zirkel-iban-for-woocommerce'),
                $customerId
            )],
            'done' => true,
        ];
    }

    /**
     * Paid with this gateway, or carrying its bank details from an earlier
     * attempt before the customer switched to another payment method.
     */
    private static function isOurs(WC_Order $order): bool
    {
        return $order->get_payment_method() === BankTransferGateway::GATEWAY_ID || $order->get_meta(self::DETAILS_META) !== '';
    }
}
