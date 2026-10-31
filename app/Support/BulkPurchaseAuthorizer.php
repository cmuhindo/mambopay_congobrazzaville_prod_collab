<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerEntitlement;

final class BulkPurchaseAuthorizer
{
    public const REASON_UNAUTHENTICATED = 'CUSTOMER_UNAUTHENTICATED';
    public const REASON_NOT_CORPORATE = 'BULK_NOT_CORPORATE';
    public const REASON_DISABLED = 'BULK_PURCHASE_DISABLED';
    public const REASON_SUSPENDED = 'BULK_PURCHASE_SUSPENDED';

    /**
     * The entitlement record is authoritative for bulk-purchase access.
     *
     * Missing entitlements and individual accounts are denied by default.
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public static function decide(?Customer $customer): array
    {
        if ($customer === null || ! $customer->exists) {
            return [
                'allowed' => false,
                'reason' => self::REASON_UNAUTHENTICATED,
            ];
        }

        $entitlement = CustomerEntitlement::query()
            ->where('customer_id', $customer->getKey())
            ->first();

        if (
            $entitlement === null
            || $entitlement->account_type !== CustomerEntitlement::ACCOUNT_CORPORATE
        ) {
            return [
                'allowed' => false,
                'reason' => self::REASON_NOT_CORPORATE,
            ];
        }

        if ($entitlement->bulk_purchase_status !== CustomerEntitlement::BULK_STATUS_ACTIVE) {
            return [
                'allowed' => false,
                'reason' => self::REASON_SUSPENDED,
            ];
        }

        if (! $entitlement->bulk_purchase_enabled) {
            return [
                'allowed' => false,
                'reason' => self::REASON_DISABLED,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
        ];
    }
}
