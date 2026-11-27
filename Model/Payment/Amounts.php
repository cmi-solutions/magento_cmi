<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Payment;

/**
 * Amounts charged by CMI and refund maths.
 *
 * CMI charges in MAD. When the order is in another currency, the charged amount and the rate
 * are recorded at payment time, and every refund is calculated from those recorded values, so
 * it always matches what CMI charged.
 *
 * A rate is "charged currency per 1 unit of the other currency" (e.g. 10.8 MAD for 1 EUR).
 * No Magento call in here.
 */
class Amounts
{
    const MAD = 'MAD';
    const MAD_NUMERIC = '504';

    /** Amounts below this count as zero (rounding tolerance). */
    const EPSILON = 0.005;

    /**
     * @param float $orderAmount
     * @param float $rate
     * @return float
     */
    public static function toCharged($orderAmount, $rate)
    {
        return round($orderAmount * $rate, 2);
    }

    /**
     * @param float $chargedAmount
     * @param float $rate
     * @return float
     */
    public static function fromCharged($chargedAmount, $rate)
    {
        return $rate > 0 ? round($chargedAmount / $rate, 2) : 0.0;
    }

    /**
     * Rate between two currencies, from Magento's rates of both relative to the base currency:
     * charged units per 1 order unit.
     *
     * A rate of exactly 1 between two different currencies means the rates were never set up;
     * using it would undercharge, so it is refused.
     *
     * @return float the rate, or 0.0 when no usable rate exists
     * @param float $orderCurrencyRate
     * @param float $chargedCurrencyRate
     * @param bool $sameCurrency
     */
    public static function rateBetween($orderCurrencyRate, $chargedCurrencyRate, $sameCurrency)
    {
        if ($sameCurrency) {
            return 1.0;
        }
        if ($orderCurrencyRate <= 0 || $chargedCurrencyRate <= 0 || !is_finite($orderCurrencyRate) || !is_finite($chargedCurrencyRate)) {
            return 0.0;
        }
        $rate = $chargedCurrencyRate / $orderCurrencyRate;
        if (abs($rate - 1.0) < 0.0000001) {
            return 0.0;
        }

        return $rate;
    }

    /**
     * Refund balance of a payment, in the charged currency.
     *
     * @return array{total: float, refunded: float, remaining: float}
     * @param float $chargedTotal
     * @param float $refunded
     */
    public static function balance($chargedTotal, $refunded)
    {
        $refunded = min($chargedTotal, max(0.0, $refunded));

        return [
            'total' => round($chargedTotal, 2),
            'refunded' => round($refunded, 2),
            'remaining' => round(max(0.0, $chargedTotal - $refunded), 2),
        ];
    }

    /**
     * Split a refund entered in the charged currency into the amount sent to CMI and the
     * order-currency amount it stands for. A refund reaching the remaining balance uses the exact
     * remaining amounts on both sides, so no rounding leftover (e.g. 0.01) remains.
     *
     * @return array{charged: float, order: float, full: bool}
     * @param float $refundCharged
     * @param float $remainingCharged
     * @param float $remainingOrder
     * @param float $rate
     */
    public static function splitRefund($refundCharged, $remainingCharged, $remainingOrder, $rate)
    {
        if ($refundCharged >= $remainingCharged - self::EPSILON) {
            return ['charged' => round($remainingCharged, 2), 'order' => round($remainingOrder, 2), 'full' => true];
        }

        return [
            'charged' => round($refundCharged, 2),
            'order' => min(round($remainingOrder, 2), self::fromCharged($refundCharged, $rate)),
            'full' => false,
        ];
    }

    /**
     * Split a refund given in the base currency (a Magento credit memo) into the amount sent to
     * CMI. A refund reaching the remaining balance sends the exact remaining charged amount, so
     * no rounding leftover (e.g. 0.01) remains on CMI.
     *
     * @param float $rateBase charged currency per 1 unit of the base currency, frozen at payment
     *
     * @return array{charged: float, base: float, full: bool}
     * @param float $refundBase
     * @param float $remainingBase
     * @param float $remainingCharged
     */
    public static function refundFromBase($refundBase, $remainingBase, $remainingCharged, $rateBase)
    {
        if ($refundBase >= $remainingBase - self::EPSILON) {
            return ['charged' => round($remainingCharged, 2), 'base' => round($remainingBase, 2), 'full' => true];
        }

        return [
            'charged' => min(round($remainingCharged, 2), self::toCharged($refundBase, $rateBase)),
            'base' => round($refundBase, 2),
            'full' => false,
        ];
    }

    /**
     * Parse an amount typed by the merchant ("10,50", "10.50", " 10.5 "); 0.0 when invalid.
     *
     * @return float
     */
    public static function parse($raw)
    {
        $value = str_replace([',', ' '], ['.', ''], trim((string) $raw));
        if ($value === '' || !is_numeric($value)) {
            return 0.0;
        }
        $amount = (float) $value;

        return ($amount > 0 && is_finite($amount)) ? $amount : 0.0;
    }
}
