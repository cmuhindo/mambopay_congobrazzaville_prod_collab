<?php

namespace App\Support;

use App\Models\User;
use App\Services\WebAdminAuth\WebAdminCapabilityAdapter;

/**
 * Sanctum /api/v1 authorization uses existing users.user_type values.
 *
 * Super Admin and Administrator are system administrators. Legacy staff
 * (`user`) and customers are not. eVoucher Customer rows are not Users
 * and have no ownership link â€” only an active system administrator may
 * read them through the certified admin surface.
 */
final class AdminApiAuthorizer
{
    public static function isActive(?User $user): bool
    {
        return $user !== null && (int) $user->status === 1;
    }

    /**
     * Super Admin and Administrator are both system administrators.
     *
     * The certified admin surface (`sanctum.admin`) is this check, not a
     * user_type string compared at every controller. Super Admin holds every
     * capability and must reach customer and catalogue administration; this
     * is not a bypass of CustomerPolicy or PermissionRegistry.
     */
    public static function isActiveAdmin(?User $user): bool
    {
        return self::isActive($user) && WebAdminCapabilityAdapter::isAdministrator($user);
    }

    public static function canPerformAdministrativeOperations(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canViewCustomerData(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canMutateCustomerData(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canViewVoucherCatalog(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canMutateVoucherCatalog(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canViewAgentOperations(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canMutateAgentOperations(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canViewIssuedVouchers(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    /**
     * Start MTN collection for a new issued voucher (PENDING / request recorded).
     * Does not mark the voucher paid.
     */
    public static function canInitiateVoucherCollection(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    /**
     * Issued customer vouchers are settled only through USSD / MoMo.
     * Direct PUT/PATCH/DELETE of financial state stays forbidden.
     */
    public static function canMutateIssuedVouchers(?User $user): bool
    {
        return false;
    }

    public static function canViewRedemptions(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canMutateRedemptions(?User $user): bool
    {
        return false;
    }

    public static function canViewPayouts(?User $user): bool
    {
        return self::isActiveAdmin($user);
    }

    public static function canMutatePayouts(?User $user): bool
    {
        return false;
    }
}
