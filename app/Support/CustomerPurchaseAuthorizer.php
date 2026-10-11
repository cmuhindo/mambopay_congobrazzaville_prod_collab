<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Purchaser-scoped purchase lookup.
 *
 * Authority is the authenticated Customer row. Issued vouchers are purchased
 * by sender_msisdn, matched against every stored form of that customer's
 * MSISDN. customer_id and receiver_msisdn are not used: wallet ownership
 * already uses the receiver, and customer_id is not reliably populated.
 */
final class CustomerPurchaseAuthorizer
{
    /**
     * @param  Builder<CustomerVoucher>  $query
     * @return Builder<CustomerVoucher>
     */
    public static function constrainToPurchaser(Builder $query, Customer $customer): Builder
    {
        $variants = CongoMsisdn::variants((string) $customer->msisdn);

        if ($variants === []) {
            return $query->whereRaw('0 = 1');
        }

        return $query->whereIn('sender_msisdn', $variants);
    }

    public static function purchasedBy(Customer $customer, CustomerVoucher $voucher): bool
    {
        $variants = CongoMsisdn::variants((string) $customer->msisdn);

        if ($variants === []) {
            return false;
        }

        return in_array((string) $voucher->sender_msisdn, $variants, true);
    }
}
