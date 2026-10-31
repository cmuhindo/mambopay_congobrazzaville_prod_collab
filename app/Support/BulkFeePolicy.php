<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Bulk purchase fee policy matching the existing staging purchase rounding.
 */
final class BulkFeePolicy
{
    public static function feeForVoucher(int $faceValue): int
    {
        if ($faceValue < 0) {
            throw new InvalidArgumentException('Voucher face value cannot be negative.');
        }

        return WebCustomerPurchaseFee::totalFees($faceValue);
    }

    /** @param array<int, int> $faceValues */
    public static function totalFees(array $faceValues): int
    {
        $total = 0;
        foreach ($faceValues as $faceValue) {
            if (! is_int($faceValue) || $faceValue < 0) {
                throw new InvalidArgumentException('Each voucher face value must be a non-negative integer.');
            }
            $total += self::feeForVoucher($faceValue);
        }

        return $total;
    }

    /** @param array<int, int> $faceValues */
    public static function collectionAmount(array $faceValues): int
    {
        $faceTotal = 0;
        foreach ($faceValues as $faceValue) {
            if (! is_int($faceValue) || $faceValue < 0) {
                throw new InvalidArgumentException('Each voucher face value must be a non-negative integer.');
            }
            $faceTotal += $faceValue;
        }

        return $faceTotal + self::totalFees($faceValues);
    }

    /**
     * Legacy compatibility only. A face total alone cannot represent the
     * per-recipient fee policy; use collectionAmount($faceValues) instead.
     */
    public static function approvedCollectionAmount(int $faceTotal): ?int
    {
        if ($faceTotal < 0) {
            throw new InvalidArgumentException('Face total cannot be negative.');
        }

        return null;
    }

    private static function roundToNearestFiveOrZero(int $amount): int
    {
        $lastDigit = $amount % 10;
        if ($lastDigit < 3) {
            return $amount - $lastDigit;
        }
        if ($lastDigit < 8) {
            return $amount + (5 - $lastDigit);
        }

        return $amount + (10 - $lastDigit);
    }
}
