<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Shared;

/**
 * The MONEI API amount: an integer in the minor unit of the currency.
 */
class MoneiAmount
{
    /**
     * Convert a base-currency amount to the MONEI amount
     *
     * Rounds: an (int) cast truncates, and 19.99 * 100 is 1998.9999..., so it gives 1998.
     * monei.js gets the same value from Math.round(base_grand_total * 100).
     *
     * @param float $amount
     * @return int
     */
    public static function toMinorUnits(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * Fit a capture or refund amount to what the MONEI payment can still take
     *
     * Payments created before the rounding fix hold the truncated amount (1998 for a 19.99 order). Magento
     * still asks for the full order amount, one unit more than MONEI holds. Only that one unit is dropped:
     * any other difference is a real request, and MONEI decides on it.
     *
     * @param int $amount Converted amount Magento asks for
     * @param int $payable What the MONEI payment can still capture or refund
     * @return int
     */
    public static function fitToPayable(int $amount, int $payable): int
    {
        return $amount === $payable + 1 ? $payable : $amount;
    }
}
