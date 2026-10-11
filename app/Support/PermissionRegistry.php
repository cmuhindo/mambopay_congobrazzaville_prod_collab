<?php

namespace App\Support;

use App\Models\User;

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

        /** @var User $user */
        $type = (string) $user->user_type;

        if ($type === RoleCatalog::SUPER_ADMIN) {
            return Capabilities::all();
        }

        if ($type === RoleCatalog::ADMINISTRATOR) {
            return Capabilities::allExceptSuperAdminOnly();
        }

        $granted = RoleCatalog::defaultCapabilities($type);

        $role = $user->role_id !== null ? $user->role : null;

        if ($role !== null && $role->exists) {
            $granted = array_merge($granted, RoleCatalog::defaultCapabilities($role->slug));
            $granted = array_merge($granted, $role->permissions->pluck('permission')->all());
        }

        return Capabilities::filterKnown($granted);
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

        /** @var User $user */
        $type = (string) $user->user_type;

        if (in_array($type, [RoleCatalog::SUPER_ADMIN, RoleCatalog::ADMINISTRATOR], true)) {
            return PermissionScope::system();
        }

        $slug = RoleCatalog::isKnown($type)
            ? $type
            : ($user->role_id !== null ? (string) $user->role?->slug : null);

        $merchantId = $user->merchant_id !== null ? (int) $user->merchant_id : null;
        $outletId = $user->outlet_id !== null ? (int) $user->outlet_id : null;

        return match (RoleCatalog::scopeOf($slug)) {
            RoleCatalog::SCOPE_SYSTEM => PermissionScope::system(),
            RoleCatalog::SCOPE_MERCHANT => $merchantId !== null
                ? PermissionScope::merchant($merchantId)
                : PermissionScope::none(),
            RoleCatalog::SCOPE_OUTLET => ($merchantId !== null && $outletId !== null)
                ? PermissionScope::outlet($merchantId, $outletId)
                : PermissionScope::none(),
            default => PermissionScope::none(),
        };
    }
}
