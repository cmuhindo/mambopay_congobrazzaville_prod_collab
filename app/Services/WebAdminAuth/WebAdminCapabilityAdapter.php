<?php

namespace App\Services\WebAdminAuth;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Support\RoleCatalog;
use App\Support\Capabilities;

/**
 * Maps the legacy users.role_id -> roles -> permissions model onto the
 * capability vocabulary of the Flutter Web Admin client.
 *
 * Only users.user_type, users.status, $user->role and $user->role->permissions
 * are read, so no User model helper beyond the role() relationship is needed.
 * The result is a UI hint: backend endpoints keep enforcing their own rules.
 */
final class WebAdminCapabilityAdapter
{
    public static function isActive(?User $user): bool
    {
        return $user !== null && (int) $user->getAttribute('status') === (int) config('web_admin_auth.active_status', 1);
    }

    public static function isAdministrator(User $user): bool
    {
        return in_array((string) $user->getAttribute('user_type'), self::administratorTypes(), true);
    }

    /**
     * @return list<string>
     */
    public static function abilitiesFor(User $user): array
    {
        $abilities = config('web_admin_auth.abilities', []);

        return array_values(self::isAdministrator($user) ? $abilities['administrator'] : $abilities['default']);
    }

    /**
     * @return list<string>
     */
    public static function capabilitiesFor(User $user): array
    {
        if (! self::isActive($user)) {
            return [];
        }

        $all = Capabilities::all();
        $type = (string) $user->getAttribute('user_type');

        if ($type === (string) config('web_admin_auth.super_admin_user_type', 'super_admin')) {
            return $all;
        }

        if (self::isAdministrator($user)) {
            return Capabilities::allExceptSuperAdminOnly();
        }

        $map = (array) config('web_admin_auth.legacy_permission_map', []);
        $legacyGranted = [];

        foreach (self::legacyPermissions($user) as $permission) {
            if (in_array($permission, $all, true)) {
                $legacyGranted[] = $permission;
            }

            foreach ((array) ($map[$permission] ?? []) as $capability) {
                $legacyGranted[] = $capability;
            }
        }

        $roleId = $user->getAttribute('role_id');

        if (
            $roleId !== null
            && Schema::hasTable('web_admin_role_metadata')
        ) {
            $metadata = DB::table('web_admin_role_metadata')
                ->where('role_id', (int) $roleId)
                ->first(['slug']);

            if ($metadata !== null) {
                $defaults = RoleCatalog::defaultCapabilities((string) $metadata->slug);
                $custom = [];

                if (Schema::hasTable('web_admin_role_capabilities')) {
                    $custom = DB::table('web_admin_role_capabilities')
                        ->where('role_id', (int) $roleId)
                        ->pluck('capability')
                        ->all();
                }

                return Capabilities::filterKnown(
                    array_merge($defaults, $custom, $legacyGranted)
                );
            }
        }

        return Capabilities::filterKnown($legacyGranted);
    }

    /**
     * @return array{type: string, merchant_id: int|null, outlet_id: int|null}
     */
    public static function scopeFor(User $user, array $capabilities): array
    {
        if (! self::isActive($user)) {
            return ['type' => 'none', 'merchant_id' => null, 'outlet_id' => null];
        }

        if (self::isAdministrator($user)) {
            return ['type' => 'system', 'merchant_id' => null, 'outlet_id' => null];
        }

        $roleId = $user->getAttribute('role_id');

        if (
            $roleId !== null
            && Schema::hasTable('web_admin_role_metadata')
        ) {
            $scopeType = DB::table('web_admin_role_metadata')
                ->where('role_id', (int) $roleId)
                ->value('scope_type');

            if ((string) $scopeType === RoleCatalog::SCOPE_SYSTEM) {
                return ['type' => 'system', 'merchant_id' => null, 'outlet_id' => null];
            }
        }

        return ['type' => 'none', 'merchant_id' => null, 'outlet_id' => null];
    }

    public static function roleSlug(User $user): ?string
    {
        $role = self::role($user);
        $slug = $role?->getAttribute('slug');

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    public static function roleLabel(User $user): ?string
    {
        $name = self::role($user)?->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * @return list<string>
     */
    private static function legacyPermissions(User $user): array
    {
        $role = self::role($user);
        if ($role === null) {
            return [];
        }

        return $role->permissions
            ->pluck('permission')
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->values()
            ->all();
    }

    private static function role(User $user): ?Model
    {
        if ($user->getAttribute('role_id') === null) {
            return null;
        }

        $role = $user->role;

        return $role instanceof Model && $role->exists ? $role : null;
    }

    /**
     * @return list<string>
     */
    private static function vocabulary(): array
    {
        return array_values(array_unique((array) config('web_admin_auth.capabilities', [])));
    }

    /**
     * @return list<string>
     */
    private static function administratorTypes(): array
    {
        return array_values((array) config('web_admin_auth.administrator_user_types', []));
    }

    private static function optionalInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
