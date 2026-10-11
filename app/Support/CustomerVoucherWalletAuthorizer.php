<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Customer "My Vouchers" ownership.
 *
 * Authority is the authenticated Customer row, not the HTTP request.
 * Issued vouchers are owned by receiver_msisdn, matched against every
 * stored form of that customer's MSISDN. customer_id is not used: it is
 * not reliably populated and must never expand or replace this rule.
 */
final class CustomerVoucherWalletAuthorizer
{
    /**
     * Database-level ownership constraint. Empty or unparseable MSISDNs
     * fail closed (no rows) rather than opening the table.
     */
    public static function constrainToOwner(Builder $query, Customer $customer): Builder
    {
        $variants = CongoMsisdn::variants((string) $customer->msisdn);

        if ($variants === []) {
            return $query->whereRaw('0 = 1');
        }

        return $query->whereIn('receiver_msisdn', $variants);
    }

    public static function owns(Customer $customer, CustomerVoucher $voucher): bool
    {
        $variants = CongoMsisdn::variants((string) $customer->msisdn);

        if ($variants === []) {
            return false;
        }

        return in_array((string) $voucher->receiver_msisdn, $variants, true);
    }
}
