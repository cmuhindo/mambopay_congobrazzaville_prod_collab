<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerEntitlement;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Writes the customer entitlement profile.
 *
 * Does not change customers.status, customers.user_type, or Sanctum tokens.
 */
class CustomerEntitlementService
{
    /**
     * @param  array{
     *     account_type: string,
     *     bulk_purchase_enabled: bool,
     *     bulk_purchase_status: string,
     *     suspension_reason?: ?string
     * }  $attributes
     */
    public function update(Customer $customer, User $actor, array $attributes): CustomerEntitlement
    {
        $accountType = (string) $attributes['account_type'];
        $bulkStatus = (string) $attributes['bulk_purchase_status'];
        $requestedEnabled = filter_var($attributes['bulk_purchase_enabled'], FILTER_VALIDATE_BOOLEAN);

        if (! in_array($accountType, CustomerEntitlement::ACCOUNT_TYPES, true)) {
            throw ValidationException::withMessages([
                'account_type' => ['Select a valid account type.'],
            ]);
        }

        if (! in_array($bulkStatus, CustomerEntitlement::BULK_STATUSES, true)) {
            throw ValidationException::withMessages([
                'bulk_purchase_status' => ['Select a valid bulk purchase status.'],
            ]);
        }

        if ($accountType !== CustomerEntitlement::ACCOUNT_CORPORATE && $requestedEnabled) {
            throw ValidationException::withMessages([
                'bulk_purchase_enabled' => ['Bulk purchase cannot be enabled for an individual customer.'],
            ]);
        }

        $enabled = $accountType === CustomerEntitlement::ACCOUNT_CORPORATE && $requestedEnabled;
        $reason = $bulkStatus === CustomerEntitlement::BULK_STATUS_SUSPENDED
            ? ($attributes['suspension_reason'] ?? null)
            : null;

        $entitlement = CustomerEntitlement::query()->updateOrCreate(
            ['customer_id' => $customer->id],
            [
                'account_type' => $accountType,
                'bulk_purchase_enabled' => $enabled,
                'bulk_purchase_status' => $bulkStatus,
                'suspension_reason' => $reason !== null && $reason !== '' ? $reason : null,
                'updated_by' => $actor->id,
            ]
        );

        Log::info('Admin changed customer entitlement', [
            'customer_id' => $customer->id,
            'actor_id' => $actor->id,
            'account_type' => $entitlement->account_type,
            'bulk_purchase_enabled' => $entitlement->bulk_purchase_enabled,
            'bulk_purchase_status' => $entitlement->bulk_purchase_status,
        ]);

        return $entitlement;
    }
}
