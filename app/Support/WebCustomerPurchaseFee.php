<?php

namespace App\Support;

/**
 * Customer-facing Web purchase fee.
 *
 * Matches createVoucherViaApp() collection total:
 * ceil(0.0 * amount) + ceil(0.035 * amount) + ceil(0.0 * amount),
 * then the same roundToNearestFiveOrZero() implementation.
 * For 1500 XAF the raw ceil is 53 and the rounded fee is 55,
 * so the collection amount is 1555.
 *
 * This helper does not create a voucher or dispatch MoMo or SMS.
 * XafAmount::purchaseFee() stays the separate half-up 35/1000 calculation.
 */
final class WebCustomerPurchaseFee
{
    public static function totalFees(int $voucherAmount): int
    {
        $commissionFees = ceil(0.0 * $voucherAmount);
        $walletCollectionFees = ceil(0.035 * $voucherAmount);
        $walletPayoutFees = ceil(0.0 * $voucherAmount);

        return (int) self::roundToNearestFiveOrZero(
            $commissionFees + $walletCollectionFees + $walletPayoutFees
        );
    }

    public static function collectionAmount(int $voucherAmount): int
    {
        return $voucherAmount + self::totalFees($voucherAmount);
    }

    /**
     * Copied from CustomerVoucherController::roundToNearestFiveOrZero().
     * Last digit 0-2 rounds down to 0, 3-7 rounds to 5, 8-9 rounds up to the next 10.
     */
    private static function roundToNearestFiveOrZero($amount)
    {
        // Extract the last digit
        $lastDigit = $amount % 10;

        // Determine how to adjust
        if ($lastDigit < 3) {
            // If the last digit is 0, 1, or 2 → round down to nearest 0
            return $amount - $lastDigit;
        } elseif ($lastDigit < 8) {
            // If the last digit is 3, 4, 5, 6, or 7 → round to 5
            return $amount + (5 - $lastDigit);
        } else {
            // If the last digit is 8 or 9 → round up to 0 of the next ten
            return $amount + (10 - $lastDigit);
        }
    }
}
