<?php

declare(strict_types=1);

namespace ZirkelDesign\BankTransfersForWooCommerce\Payment;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Converts between a WooCommerce amount and Stripe's smallest currency unit.
 *
 * Stripe counts most currencies in cents, but zero-decimal ones such as JPY in
 * whole units. Multiplying a yen total by 100 asked the customer for a hundred
 * times the order amount.
 */
final class Amount
{
    /**
     * Zero-decimal currencies among the ones the transfer types accept.
     * shortcut: only JPY, the one such currency a bank transfer type here uses; extend when a type is added.
     */
    private const ZERO_DECIMAL = ['JPY'];

    public static function toMinor(float|string $amount, string $currency): int
    {
        return (int) round((float) $amount * self::factor($currency));
    }

    public static function fromMinor(int $minor, string $currency): float
    {
        return $minor / self::factor($currency);
    }

    private static function factor(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 1 : 100;
    }
}
