<?php

namespace App\Http\Controllers\Api\WebAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUserController extends Controller
{
    private function writeGuard(Request $request): void
    {
        abort_unless(
            $request->user()?->user_type === config('web_admin_auth.super_admin_user_type', 'super_admin'),
            403
        );
    }

    private function staffQuery()
    {
        return DB::table('users')->where('user_type', 'user');
    }

    private function resource(object $user): array
    {
        $role = null;
        $metadata = null;
        if ($user->role_id !== null) {
            $role = DB::table('roles')->where('id', $user->role_id)->first(['id', 'name']);
            $metadata = DB::table('web_admin_role_metadata')
                ->where('role_id', $user->role_id)->first(['slug', 'scope_type']);
        }

        $scopeType = $metadata?->scope_type ?? 'none';

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'user_type' => (string) $user->user_type,
            'role_id' => $user->role_id !== null ? (int) $user->role_id : null,
            'role_name' => $role?->name,
            'role_slug' => $metadata?->slug,
            'role_label' => $role?->name,
            'status' => (int) $user->status,
            'merchant_id' => null,
            'outlet_id' => null,
            'merchant_name' => null,
            'outlet_name' => null,
            'scope' => ['type' => $scopeType, 'merchant_id' => null, 'outlet_id' => null],
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];
    }

    private function validateAssignableRole(?int $roleId): void
    {
        if ($roleId === null) {
            return;
        }

        $role = DB::table('web_admin_role_metadata')
            ->where('role_id', $roleId)
            ->where('scope_type', 'self')
            ->where('is_system', false)
            ->exists();

        if (! $role) {
            throw ValidationException::withMessages([
                'role_id' => ['The selected role is legacy, protected, or not an assignable system role.'],
            ]);
        }
    }

    public function index(Request $request)
    {
        $query = $this->staffQuery();

        if ($request->filled('search')) {
            $term = trim((string) $request->query('search'));
            $query->where(function ($builder) use ($term): void {
                $builder->where('name', 'like', '%' . $term . '%')
                    ->orWhere('email', 'like', '%' . $term . '%');
            });
        }
        if ($request->query('status') !== null && $request->query('status') !== '') {
            $query->where('status', (int) $request->query('status'));
        }
        if ($request->filled('user_type') && $request->query('user_type') !== 'user') {
            return response()->json([
                'success' => true, 'data' => [], 'message' => 'No matching staff users.',
                'meta' => ['current_page' => 1, 'per_page' => 15, 'total' => 0, 'last_page' => 1],
            ]);
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $page = $query->orderBy('id')->paginate($perPage);
        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn ($user) => $this->resource($user))->values(),
            'message' => 'Staff users retrieved.',
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(int $id)
    {
        $user = $this->staffQuery()->where('id', $id)->first();
        abort_if($user === null, 404, 'Staff user not found.');
        return response()->json([
            'success' => true, 'data' => $this->resource($user),
            'message' => 'Staff user retrieved.', 'meta' => null,
        ]);
    }

    public function store(Request $request)
    {
        $this->writeGuard($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role_id' => ['required', 'integer'],
            'merchant_id' => ['prohibited'],
            'outlet_id' => ['prohibited'],
            'user_type' => ['prohibited'],
            'status' => ['sometimes', 'integer', Rule::in([0, 1])],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $roleId = isset($data['role_id']) ? (int) $data['role_id'] : null;
        $this->validateAssignableRole($roleId);

        $id = DB::table('users')->insertGetId([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'user_type' => 'user',
            'role_id' => $roleId,
            'status' => $data['status'] ?? 1,
            'password' => Hash::make($data['password']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->resource($this->staffQuery()->where('id', $id)->first()),
            'message' => 'Staff user created.', 'meta' => null,
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $this->writeGuard($request);
        $existing = $this->staffQuery()->where('id', $id)->first();
        abort_if($existing === null, 404, 'Staff user not found.');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'role_id' => ['sometimes', 'required', 'integer'],
            'merchant_id' => ['prohibited'],
            'outlet_id' => ['prohibited'],
            'user_type' => ['prohibited'],
            'status' => ['prohibited'],
            'password' => ['prohibited'],
        ]);
        if (array_key_exists('role_id', $data)) {
            $this->validateAssignableRole($data['role_id'] !== null ? (int) $data['role_id'] : null);
        }
        if ($data !== []) {
            if (isset($data['email'])) {
                $data['email'] = strtolower($data['email']);
            }
            $data['updated_at'] = now();
            DB::table('users')->where('id', $id)->update($data);
        }

        return response()->json([
            'success' => true,
            'data' => $this->resource($this->staffQuery()->where('id', $id)->first()),
            'message' => 'Staff user updated.', 'meta' => null,
        ]);
    }

    public function updateStatus(Request $request, int $id)
    {
        $this->writeGuard($request);
        $data = $request->validate(['status' => ['required', 'integer', Rule::in([0, 1])]]);
        $existing = $this->staffQuery()->where('id', $id)->first();
        abort_if($existing === null, 404, 'Staff user not found.');
        DB::table('users')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);

        return response()->json([
            'success' => true,
            'data' => $this->resource($this->staffQuery()->where('id', $id)->first()),
            'message' => 'Staff status updated.', 'meta' => null,
        ]);
    }

    public function resetPassword(Request $request, int $id)
    {
        $this->writeGuard($request);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $existing = $this->staffQuery()->where('id', $id)->first();
        abort_if($existing === null, 404, 'Staff user not found.');
        DB::table('users')->where('id', $id)->update([
            'password' => Hash::make($data['password']),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true, 'data' => ['id' => $id],
            'message' => 'Password reset.', 'meta' => null,
        ]);
    }
}
