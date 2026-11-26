<?php

namespace App\Support;

use App\Models\User;
use App\Services\WebAdminAuth\WebAdminCapabilityAdapter;

/**
 * Resolves the effective capabilities and data scope of an authenticated user.
 *
 * This is the single place that turns identity into permission. Call sites ask
 * "does this user hold outlets.create?" instead of comparing user_type strings.
 *
 * Compatibility guarantees, so the certified admin surface is not weakened and
 * no existing row silently gains access:
 *
 *  - user_type 'super_admin' holds every capability.
 *  - user_type 'admin' keeps full reach on the new API except the Super Admin
 *    reservations in Capabilities::SUPER_ADMIN_ONLY.
 *  - legacy staff (user_type 'user') resolves to no capabilities, because the
 *    strings stored against their legacy roles are SACCO route names and are
 *    filtered out by Capabilities::filterKnown().
 *  - an inactive user holds nothing, whatever their type or role.
 */
final class PermissionRegistry
{
    /**
     * @return list<string>
     */
    public static function capabilitiesFor(?User $user): array
    {
        if (! AdminApiAuthorizer::isActive($user)) {
            return [];
        }

        return WebAdminCapabilityAdapter::capabilitiesFor($user);
    }

    public static function has(?User $user, string $capability): bool
    {
        if (! Capabilities::isKnown($capability)) {
            return false;
        }

        return in_array($capability, self::capabilitiesFor($user), true);
    }

    /**
     * @param  list<string>  $capabilities
     */
    public static function hasAny(?User $user, array $capabilities): bool
    {
        $held = self::capabilitiesFor($user);

        foreach ($capabilities as $capability) {
            if (in_array($capability, $held, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $capabilities
     */
    public static function hasAll(?User $user, array $capabilities): bool
    {
        $held = self::capabilitiesFor($user);

        foreach ($capabilities as $capability) {
            if (! in_array($capability, $held, true)) {
                return false;
            }
        }

        return $capabilities !== [];
    }

    /**
     * The data boundary the user operates within.
     *
     * Derived from the role's declared scope plus the merchant/outlet assignment
     * on the user row. A scoped role with no assignment gets PermissionScope::none(),
     * which resolves to zero rows rather than every row.
     */
    public static function scopeFor(?User $user): PermissionScope
    {
        if (! AdminApiAuthorizer::isActive($user)) {
            return PermissionScope::none();
        }

        $capabilities = self::capabilitiesFor($user);
        $scope = WebAdminCapabilityAdapter::scopeFor($user, $capabilities);

        return match ($scope['type'] ?? 'none') {
            RoleCatalog::SCOPE_SYSTEM => PermissionScope::system(),
            RoleCatalog::SCOPE_MERCHANT => isset($scope['merchant_id'])
                ? PermissionScope::merchant((int) $scope['merchant_id'])
                : PermissionScope::none(),
            RoleCatalog::SCOPE_OUTLET => (
                isset($scope['merchant_id'], $scope['outlet_id'])
            )
                ? PermissionScope::outlet(
                    (int) $scope['merchant_id'],
                    (int) $scope['outlet_id']
                )
                : PermissionScope::none(),
            default => PermissionScope::none(),
        };
    }
}
