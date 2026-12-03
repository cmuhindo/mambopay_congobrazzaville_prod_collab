<?php

namespace App\Http\Controllers\Api\WebAdmin;

use App\Http\Controllers\Controller;
use App\Support\Capabilities;
use App\Support\RoleCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminRoleController extends Controller
{
    private function writeGuard(Request $request): void
    {
        abort_unless(
            $request->user()?->user_type === config('web_admin_auth.super_admin_user_type', 'super_admin'),
            403
        );
    }

    private function roleQuery()
    {
        // LEFT JOIN keeps every legacy role visible, including roles that
        // existed before Web Admin metadata was introduced.
        return DB::table('roles')
            ->leftJoin('web_admin_role_metadata as wm', 'wm.role_id', '=', 'roles.id')
            ->select(
                'roles.id', 'roles.name', 'roles.description',
                'wm.slug', 'wm.scope_type', 'wm.is_system', 'wm.is_protected'
            );
    }

    private function roleData(object $role): array
    {
        $capabilities = DB::table('web_admin_role_capabilities')
            ->where('role_id', $role->id)->pluck('capability')->all();

        $assigned = DB::table('users')->where('role_id', $role->id)
            ->orderBy('id')->get(['id', 'name', 'email'])
            ->map(fn ($user) => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => $user->email,
            ])->values()->all();

        $slug = $role->slug;
        $defaults = RoleCatalog::defaultCapabilities(is_string($slug) ? $slug : null);
        return [
            'id' => (int) $role->id,
            'name' => (string) $role->name,
            'slug' => $slug,
            'description' => $role->description,
            'scope_type' => $role->scope_type,
            'is_system' => (bool) $role->is_system,
            'is_protected' => (bool) $role->is_protected,
            'capabilities' => array_values(array_unique(array_merge($defaults, $capabilities))),
            'catalog_defaults' => $defaults,
            'extra_capabilities' => array_values(array_diff($capabilities, $defaults)),
            'capability_count' => count(array_unique(array_merge($defaults, $capabilities))),
            'users_count' => count($assigned),
            'assigned_users' => $assigned,
        ];
    }

    private function validatedCapabilities(array $requested): array
    {
        $unknown = array_diff($requested, Capabilities::all());
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'capabilities' => ['One or more unknown capabilities were supplied.'],
            ]);
        }
        if (array_intersect($requested, Capabilities::SUPER_ADMIN_ONLY) !== []) {
            throw ValidationException::withMessages([
                'capabilities' => ['Super Admin-only capabilities cannot be assigned to roles.'],
            ]);
        }
        return Capabilities::filterKnown($requested);
    }

    private function replaceCapabilities(int $roleId, array $capabilities): void
    {
        DB::table('web_admin_role_capabilities')->where('role_id', $roleId)->delete();
        $now = now();
        if ($capabilities !== []) {
            DB::table('web_admin_role_capabilities')->insert(array_map(
                fn ($capability) => [
                    'role_id' => $roleId, 'capability' => $capability,
                    'created_at' => $now, 'updated_at' => $now,
                ],
                $capabilities
            ));
        }
    }

    public function index(Request $request)
    {
        $query = $this->roleQuery();
        if ($request->filled('search')) {
            $term = trim((string) $request->query('search'));
            $query->where('roles.name', 'like', '%' . $term . '%');
        }
        $page = $query->orderBy('roles.name')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));
        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn ($role) => $this->roleData($role))->values(),
            'message' => 'Roles retrieved.',
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function catalog()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'groups' => Capabilities::groups(),
                'super_admin_only' => Capabilities::SUPER_ADMIN_ONLY,
                'role_definitions' => collect(RoleCatalog::definitions())
                    ->filter(fn ($definition, $slug) => $definition['scope'] === RoleCatalog::SCOPE_SYSTEM
                        && ! in_array($slug, [RoleCatalog::SUPER_ADMIN, RoleCatalog::ADMINISTRATOR], true))
                    ->map(fn ($definition, $slug) => [
                        'slug' => $slug,
                        'label' => $definition['label'],
                        'scope' => $definition['scope'],
                        'group' => $definition['group'],
                    ])->values()->all(),
            ],
            'message' => 'Capability catalogue retrieved.',
            'meta' => null,
        ]);
    }

    public function show(int $id)
    {
        $role = $this->roleQuery()->where('roles.id', $id)->first();
        abort_if($role === null, 404, 'Role not found.');
        return response()->json([
            'success' => true, 'data' => $this->roleData($role),
            'message' => 'Role retrieved.', 'meta' => null,
        ]);
    }

    public function store(Request $request)
    {
        $this->writeGuard($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('roles', 'name')],
            'description' => ['nullable', 'string', 'max:2000'],
            'capabilities' => ['sometimes', 'array'],
            'capabilities.*' => ['required', 'string', 'distinct'],
        ]);
        $capabilities = $this->validatedCapabilities($data['capabilities'] ?? []);

        $id = DB::transaction(function () use ($data, $capabilities): int {
            $id = DB::table('roles')->insertGetId([
                'name' => $data['name'], 'description' => $data['description'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('web_admin_role_metadata')->insert([
                'role_id' => $id, 'slug' => Str::slug($data['name']) . '-' . $id,
                'scope_type' => RoleCatalog::SCOPE_SYSTEM, 'is_system' => false, 'is_protected' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->replaceCapabilities($id, $capabilities);
            return $id;
        });

        return response()->json([
            'success' => true,
            'data' => $this->roleData($this->roleQuery()->where('roles.id', $id)->first()),
            'message' => 'Role created.', 'meta' => null,
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $this->writeGuard($request);
        $role = $this->roleQuery()->where('roles.id', $id)->first();
        abort_if($role === null, 404, 'Role not found.');
        abort_if(
            ($role->slug ?? null) === \App\Support\RoleCatalog::SUPER_ADMIN,
            403,
            'The super_admin role cannot be modified.'
        );
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('roles', 'name')->ignore($id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if ($data !== []) {
            DB::table('roles')->where('id', $id)->update($data + ['updated_at' => now()]);
        }
        return response()->json([
            'success' => true,
            'data' => $this->roleData($this->roleQuery()->where('roles.id', $id)->first()),
            'message' => 'Role updated.', 'meta' => null,
        ]);
    }

    public function updateCapabilities(Request $request, int $id)
    {
        $this->writeGuard($request);
        $role = $this->roleQuery()->where('roles.id', $id)->first();
        abort_if($role === null, 404, 'Role not found.');
        abort_if(
            ($role->slug ?? null) === \App\Support\RoleCatalog::SUPER_ADMIN,
            403,
            'The super_admin role cannot be modified.'
        );
        $data = $request->validate([
            'capabilities' => ['required', 'array'],
            'capabilities.*' => ['required', 'string', 'distinct'],
        ]);
        $this->replaceCapabilities($id, $this->validatedCapabilities($data['capabilities']));
        return response()->json([
            'success' => true,
            'data' => $this->roleData($this->roleQuery()->where('roles.id', $id)->first()),
            'message' => 'Capabilities updated.', 'meta' => null,
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->writeGuard($request);
        $role = $this->roleQuery()->where('roles.id', $id)->first();
        abort_if($role === null, 404, 'Role not found.');
        abort_if((bool) $role->is_system || (bool) $role->is_protected, 403);
        if (DB::table('users')->where('role_id', $id)->exists()) {
            throw ValidationException::withMessages([
                'role' => ['Reassign users before deleting this role.'],
            ]);
        }
        if (DB::table('permissions')->where('role_id', $id)->exists()) {
            throw ValidationException::withMessages([
                'role' => ['This role is referenced by legacy permissions and cannot be deleted.'],
            ]);
        }
        DB::transaction(function () use ($id): void {
            DB::table('web_admin_role_capabilities')->where('role_id', $id)->delete();
            DB::table('web_admin_role_metadata')->where('role_id', $id)->delete();
            DB::table('roles')->where('id', $id)->delete();
        });
        return response()->json([
            'success' => true, 'data' => ['id' => $id],
            'message' => 'Role deleted.', 'meta' => null,
        ]);
    }
}
