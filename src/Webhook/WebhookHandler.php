<?php

declare(strict_types=1);

namespace ZirkelDesign\BankTransfersForWooCommerce\Webhook;

use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Throwable;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;
use ZirkelDesign\BankTransfersForWooCommerce\Gateway\BankTransferGateway;
use ZirkelDesign\BankTransfersForWooCommerce\Payment\Amount;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Receives Stripe webhooks and reconciles bank-transfer payment events back to
 * the corresponding WooCommerce order.
 */
final class WebhookHandler
{
    public const ROUTE_NAMESPACE = 'zirkel-iban-for-woocommerce/v1';

    public function register_routes(): void
    {
        register_rest_route(self::ROUTE_NAMESPACE, '/webhook', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_webhook'],
            // Security is enforced by verifying the Stripe signature below, not
            // by a WordPress capability — this is a machine-to-machine endpoint.
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Handle an incoming webhook request.
     */
    public function handle_webhook(WP_REST_Request $request): WP_REST_Response
    {
        $payload = $request->get_body();
        $sigHeader = $request->get_header('stripe-signature');

        $gateway = $this->get_gateway_instance();

        if ($gateway === null) {
            $this->log('Gateway not configured', 'error');

            return new WP_REST_Response(['error' => 'Gateway not configured'], 500);
        }

        $webhookSecret = $gateway->secret_option('webhook_secret');

        // Hard requirement: without a configured secret and a signature we
        // refuse to process. Never trust an unverified payload.
        if ($webhookSecret === '' || empty($sigHeader)) {
            $this->log('Webhook rejected: missing signing secret or signature header', 'error');

            return new WP_REST_Response(['error' => 'Webhook signature verification is required'], 400);
        }

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $webhookSecret);
            $eventArray = $event->toArray();

            $this->log('Webhook received: '.($eventArray['type'] ?? 'unknown'));

            $this->dispatch($eventArray);

            return new WP_REST_Response(['received' => true], 200);
        } catch (SignatureVerificationException $e) {
            $this->log('Webhook signature verification failed: '.$e->getMessage(), 'error');

            return new WP_REST_Response(['error' => 'Invalid signature'], 400);
        } catch (Throwable $e) {
            $this->log('Webhook error: '.$e->getMessage(), 'error');

            return new WP_REST_Response(['error' => 'Webhook processing error'], 500);
        }
    }

    /**
     * Route a decoded event to the appropriate handler.
     *
     * Pure of any Stripe I/O so it can be unit-tested directly.
     *
     * @param  array<string, mixed>  $event
     */
    public function dispatch(array $event): void
    {
        $type = $event['type'] ?? '';
        $object = $event['data']['object'] ?? [];

        if (! is_array($object)) {
            return;
        }

        // The endpoint receives every PaymentIntent of the account, and card or SEPA intents of
        // other gateways carry the same order_id metadata. Only bank-transfer orders are ours.
        $order = $this->get_order_from_payment_intent($object);

        if ($order !== null && $order->get_payment_method() !== BankTransferGateway::GATEWAY_ID) {
            $this->log(sprintf('Ignoring %s for order #%d, paid with %s', $type, $order->get_id(), $order->get_payment_method()));

            return;
        }

        if ($order !== null && str_starts_with($type, 'payment_intent.') && ! $this->is_intent_of_order($order, $object, $type)) {
            $this->log(sprintf('Ignoring %s for order #%d: %s is not the order\'s PaymentIntent', $type, $order->get_id(), (string) ($object['id'] ?? '')));

            return;
        }

        match ($type) {
            'payment_intent.succeeded' => $this->handle_payment_succeeded($object),
            'payment_intent.payment_failed' => $this->handle_payment_failed($object),
            'payment_intent.canceled' => $this->handle_payment_canceled($object),
            'payment_intent.processing' => $this->handle_payment_processing($object),
            'payment_intent.requires_action' => $this->handle_requires_action($object),
            'payment_intent.partially_funded' => $this->handle_partially_funded($object),
            'customer_cash_balance_transaction.created' => $this->handle_cash_balance_transaction($object),
            default => $this->log('Unhandled webhook event type: '.$type),
        };
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_payment_succeeded(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        if ($order->has_status('processing') || $order->has_status('completed')) {
            $this->log('Order #'.$order->get_id().' already processed');

            return;
        }

        $amount = (int) ($paymentIntent['amount'] ?? 0);
        $currency = (string) ($paymentIntent['currency'] ?? '');

        if ($amount !== BankTransferGateway::get_order_total_in_cents($order) || strtolower($currency) !== strtolower($order->get_currency())) {
            $order->add_order_note(sprintf(
                /* translators: 1: Amount paid in Stripe, 2: Payment Intent ID */
                __('Stripe reports a completed bank transfer of %1$s, which does not match the order total. The order was not marked as paid. Please check the payment in Stripe. Payment Intent ID: %2$s', 'zirkel-iban-for-woocommerce'),
                $this->format_amount($amount, $currency),
                $paymentIntent['id'] ?? ''
            ));
            $order->save();
            $this->log('Amount or currency mismatch for order #'.$order->get_id(), 'error');

            return;
        }

        $order->payment_complete($paymentIntent['id'] ?? '');
        $order->add_order_note(sprintf(
            /* translators: %s: Payment Intent ID */
            __('Stripe bank transfer payment completed. Payment Intent ID: %s', 'zirkel-iban-for-woocommerce'),
            $paymentIntent['id'] ?? ''
        ));
        $order->update_meta_data('_stripe_payment_intent_status', 'succeeded');
        $order->save();

        $this->log('Payment succeeded for order #'.$order->get_id());
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_payment_failed(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        // An intent the order no longer uses can fail or be cancelled after the order was paid.
        if ($order->is_paid()) {
            $this->log('Ignoring failed payment for paid order #'.$order->get_id());

            return;
        }

        $order->update_status('failed', __('Bank transfer payment failed.', 'zirkel-iban-for-woocommerce'));

        $failureMessage = $paymentIntent['last_payment_error']['message']
            ?? __('Unknown error', 'zirkel-iban-for-woocommerce');

        $order->add_order_note(sprintf(
            /* translators: 1: Failure reason, 2: Payment Intent ID */
            __('Stripe bank transfer payment failed. Reason: %1$s. Payment Intent ID: %2$s', 'zirkel-iban-for-woocommerce'),
            $failureMessage,
            $paymentIntent['id'] ?? ''
        ));
        $order->update_meta_data('_stripe_payment_intent_status', 'payment_failed');
        $order->save();

        $this->log('Payment failed for order #'.$order->get_id().': '.$failureMessage);
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_payment_canceled(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        // An intent the order no longer uses can fail or be cancelled after the order was paid.
        if ($order->is_paid()) {
            $this->log('Ignoring canceled payment for paid order #'.$order->get_id());

            return;
        }

        $order->update_status('cancelled', __('Bank transfer payment was cancelled.', 'zirkel-iban-for-woocommerce'));
        $order->add_order_note(sprintf(
            /* translators: %s: Payment Intent ID */
            __('Stripe bank transfer payment cancelled. Payment Intent ID: %s', 'zirkel-iban-for-woocommerce'),
            $paymentIntent['id'] ?? ''
        ));
        $order->update_meta_data('_stripe_payment_intent_status', 'canceled');
        $order->save();

        $this->log('Payment canceled for order #'.$order->get_id());
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_payment_processing(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        $order->add_order_note(sprintf(
            /* translators: %s: Payment Intent ID */
            __('Bank transfer payment is being processed by Stripe. Payment Intent ID: %s', 'zirkel-iban-for-woocommerce'),
            $paymentIntent['id'] ?? ''
        ));
        $order->update_meta_data('_stripe_payment_intent_status', 'processing');
        $order->save();

        $this->log('Payment processing for order #'.$order->get_id());
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_requires_action(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        if (isset($paymentIntent['next_action']['display_bank_transfer_instructions'])) {
            $order->update_meta_data(
                '_stripe_bank_transfer_details',
                wp_json_encode($paymentIntent['next_action']['display_bank_transfer_instructions'])
            );
            $order->add_order_note(__('Bank transfer instructions have been updated.', 'zirkel-iban-for-woocommerce'));
            $order->save();

            $this->log('Bank transfer instructions updated for order #'.$order->get_id());
        }
    }

    /**
     * The customer transferred less than the order total.
     *
     * Stripe holds the part-payment in the customer balance and waits for the
     * remainder. Surface it on the order so the shop can act, and expose a hook
     * the Pro dunning module uses to chase the difference.
     *
     * @param  array<string, mixed>  $paymentIntent
     */
    private function handle_partially_funded(array $paymentIntent): void
    {
        $order = $this->get_order_from_payment_intent($paymentIntent);

        if ($order === null) {
            $this->log('Order not found for payment_intent: '.($paymentIntent['id'] ?? ''), 'error');

            return;
        }

        $expected = (int) ($paymentIntent['amount'] ?? 0);
        // amount_received stays 0 until a customer_balance intent succeeds; the shortfall is in next_action.
        $remaining = $paymentIntent['next_action']['display_bank_transfer_instructions']['amount_remaining'] ?? null;
        $received = is_numeric($remaining)
            ? max(0, $expected - (int) $remaining)
            : (int) ($paymentIntent['amount_received'] ?? 0);
        $currency = (string) ($paymentIntent['currency'] ?? 'eur');

        $order->add_order_note(sprintf(
            /* translators: 1: Amount received, 2: Order amount, 3: Amount still outstanding. */
            __('Partial bank transfer received: %1$s of %2$s. Still outstanding: %3$s.', 'zirkel-iban-for-woocommerce'),
            $this->format_amount($received, $currency),
            $this->format_amount($expected, $currency),
            $this->format_amount($expected - $received, $currency)
        ));

        $order->update_meta_data('_stripe_payment_intent_status', 'partially_funded');
        $order->update_meta_data('_btpw_amount_received', (string) $received);
        $order->save();

        /**
         * Fires when a bank transfer only partially covers the order total.
         *
         * @param  WC_Order  $order
         * @param  int|float  $received  Amount received, in minor units.
         * @param  int|float  $expected  Amount expected, in minor units.
         */
        do_action('btpw_payment_partially_funded', $order, $received, $expected);

        $this->log('Partially funded order #'.$order->get_id());
    }

    /**
     * Notes an overpayment on the order it paid.
     *
     * Stripe applies only the order amount and keeps the rest as the customer's cash balance,
     * which nothing in WooCommerce shows. The transaction that applies the money carries the
     * balance left afterwards.
     *
     * @param  array<string, mixed>  $transaction
     */
    private function handle_cash_balance_transaction(array $transaction): void
    {
        $left = (int) ($transaction['ending_balance'] ?? 0);

        if (($transaction['type'] ?? '') !== 'applied_to_payment' || $left <= 0) {
            return;
        }

        $intent = $transaction['applied_to_payment']['payment_intent'] ?? '';
        $intentId = is_array($intent) ? (string) ($intent['id'] ?? '') : (string) $intent;
        $order = $intentId !== '' ? $this->get_order_from_payment_intent(['id' => $intentId]) : null;

        if ($order === null || $order->get_payment_method() !== BankTransferGateway::GATEWAY_ID) {
            return;
        }

        $order->add_order_note(sprintf(
            /* translators: %s: Amount left on the customer's Stripe cash balance. */
            __('The bank transfer exceeded the order amount. The customer\'s cash balance in Stripe now holds %s.', 'zirkel-iban-for-woocommerce'),
            $this->format_amount($left, (string) ($transaction['currency'] ?? 'eur'))
        ));
        $order->update_meta_data('_btpw_cash_balance_left', (string) $left);
        $order->save();

        /**
         * Fires when a bank transfer paid more than the order amount.
         *
         * @param  WC_Order  $order
         * @param  int  $left  Customer cash balance left in Stripe, in minor units.
         */
        do_action('btpw_payment_overfunded', $order, $left);

        $this->log('Overfunded order #'.$order->get_id());
    }

    private function format_amount(int $minor, string $currency): string
    {
        $amount = Amount::fromMinor($minor, $currency);

        return function_exists('wc_price')
            ? wp_strip_all_tags(wc_price($amount, ['currency' => strtoupper($currency)]))
            : number_format($amount, 2).' '.strtoupper($currency);
    }

    /**
     * Whether a PaymentIntent event belongs to this order.
     *
     * The order_id metadata alone is not proof: another shop on the same Stripe account has orders
     * with the same numbers. An earlier intent of the order, replaced on the order-pay page, may
     * still complete it, but never change its status otherwise.
     *
     * @param  array<string, mixed>  $paymentIntent
     */
    private function is_intent_of_order(WC_Order $order, array $paymentIntent, string $type): bool
    {
        $stored = (string) $order->get_meta('_stripe_payment_intent_id');
        $id = (string) ($paymentIntent['id'] ?? '');

        if ($stored === '' || $id === $stored) {
            return true;
        }

        return $type === 'payment_intent.succeeded'
            && $id !== ''
            && in_array($id, (array) $order->get_meta('_btpw_previous_payment_intent_ids'), true);
    }

    /**
     * Resolve the order for a PaymentIntent, by metadata then by stored meta.
     *
     * @param  array<string, mixed>  $paymentIntent
     */
    private function get_order_from_payment_intent(array $paymentIntent): ?WC_Order
    {
        if (! empty($paymentIntent['metadata']['order_id'])) {
            $order = wc_get_order($paymentIntent['metadata']['order_id']);
            if ($order instanceof WC_Order) {
                return $order;
            }
        }

        if (empty($paymentIntent['id'])) {
            return null;
        }

        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded (limit 1) fallback lookup, only reached when the PaymentIntent has no order_id metadata; there is no non-meta WooCommerce API for this.
        $orders = wc_get_orders([
            'limit' => 1,
            'meta_key' => '_stripe_payment_intent_id',
            'meta_value' => $paymentIntent['id'],
            'meta_compare' => '=',
        ]);
        // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value

        return ! empty($orders) && $orders[0] instanceof WC_Order ? $orders[0] : null;
    }

    /**
     * @return BankTransferGateway|null The gateway instance, if registered.
     */
    private function get_gateway_instance(): ?BankTransferGateway
    {
        if (! function_exists('WC')) {
            return null;
        }

        $gateway = WC()->payment_gateways()->payment_gateways()[BankTransferGateway::GATEWAY_ID] ?? null;

        return $gateway instanceof BankTransferGateway ? $gateway : null;
    }

    private function log(string $message, string $level = 'info'): void
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway !== null && $gateway->get_option('debug_mode') === 'yes' && function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, ['source' => 'bank-transfer-payments-webhook']);
        }
    }
}
