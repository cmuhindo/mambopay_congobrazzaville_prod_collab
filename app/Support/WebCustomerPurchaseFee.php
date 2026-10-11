<?php

namespace App\Support;

/**
 * Read-only customer-facing purchase fee.
 *
 * Reuses XafAmount, the existing production helper: 35/1000, round half up.
 * For 1500 XAF that is a purchase fee of 53 and a collection amount of 1553.
 *
 * createVoucherViaApp() starts from the same 3.5 percent (ceil(0.035 * amount)
 * is 53 for 1500) and then passes the sum through roundToNearestFiveOrZero(),
 * which turns 53 into 55. That extra rounding stays inside the protected
 * method. This helper does not repeat it, and it does not create a voucher
 * or dispatch MoMo or SMS.
 */
final class WebCustomerPurchaseFee
{
    public static function totalFees(int $voucherAmount): int
    {
        return XafAmount::purchaseFee($voucherAmount);
    }

    public static function collectionAmount(int $voucherAmount): int
    {
        return XafAmount::collectionAmount($voucherAmount);
    }
}
