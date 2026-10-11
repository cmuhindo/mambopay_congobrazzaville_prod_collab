<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerEntitlement;

/**
 * Corporate classification is the entitlement row, not customers.user_type.
 *
 * Bulk eligibility is a separate decision. A suspended corporate customer
 * remains a corporate customer.
 */
final class CorporateCustomerAccess
{
    public static function isCorporate(?Customer $customer): bool
    {
        if ($customer === null || ! $customer->exists) {
            return false;
        }

        $entitlement = $customer->relationLoaded('entitlement')
            ? $customer->entitlement
            : $customer->entitlement()->first();

        return $entitlement instanceof CustomerEntitlement
            && $entitlement->account_type === CustomerEntitlement::ACCOUNT_CORPORATE;
    }
}
