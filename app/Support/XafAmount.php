<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Whole XAF units. MoMo rejects fractional amounts; eVoucher money math
 * must not use floating-point arithmetic.
 */
final class XafAmount
{
    public const PURCHASE_FEE_NUMERATOR = 35;

    public const PURCHASE_FEE_DENOMINATOR = 1000;

    public const CANCELLATION_FEE_NUMERATOR = 1;

    public const CANCELLATION_FEE_DENOMINATOR = 100;

    public static function wholeUnits(mixed $amount): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        $float = (float) $amount;
        if (! is_finite($float) || $float != floor($float) || $float < 0) {
            return null;
        }

        return (int) $float;
    }

    public static function positiveWholeUnits(mixed $amount): ?int
    {
        $units = self::wholeUnits($amount);

        return ($units !== null && $units >= 1) ? $units : null;
    }

    /**
     * Round half up of (units × numerator / denominator) using only integers.
     */
    public static function percentRoundHalfUp(int $units, int $numerator, int $denominator): int
    {
        if ($units < 0 || $numerator < 0 || $denominator < 1) {
            throw new InvalidArgumentException('XAF percent rounding requires non-negative units and a positive denominator.');
        }

        $product = $units * $numerator;
        $quotient = intdiv($product, $denominator);
        $remainder = $product % $denominator;

        if ($remainder * 2 >= $denominator) {
            return $quotient + 1;
        }

        return $quotient;
    }

    public static function purchaseFee(int $faceValue): int
    {
        return self::percentRoundHalfUp(
            $faceValue,
            self::PURCHASE_FEE_NUMERATOR,
            self::PURCHASE_FEE_DENOMINATOR
        );
    }

    public static function collectionAmount(int $faceValue): int
    {
        return $faceValue + self::purchaseFee($faceValue);
    }

    public static function cancellationFee(int $remainingValue): int
    {
        return self::percentRoundHalfUp(
            $remainingValue,
            self::CANCELLATION_FEE_NUMERATOR,
            self::CANCELLATION_FEE_DENOMINATOR
        );
    }

    public static function cancellationRefund(int $remainingValue): int
    {
        $fee = self::cancellationFee($remainingValue);

        return $fee > $remainingValue ? 0 : $remainingValue - $fee;
    }
}
