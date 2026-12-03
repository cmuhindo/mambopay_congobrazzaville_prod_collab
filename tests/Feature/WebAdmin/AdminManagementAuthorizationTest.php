<?php

namespace Tests\Feature\WebAdmin;

use App\Models\User;
use App\Support\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Exercise controller behavior independently of the provider feature flag.
        // Provider collision/feature-flag behavior is reviewed separately in its integration instructions.
        $routes = app('router')->getRoutes()->getRoutesByMethod();
        if (! isset($routes['GET']['api/v1/users'])) {
            app('router')->middleware('api')->prefix('api')->group(base_path('routes/web_admin_management.php'));
        }
    }

    private function makeUser(string $type, array $overrides = []): User
    {
        $roleId = $overrides['role_id'] ?? null;
        unset($overrides['role_id']);

        $user = User::query()->create(array_merge([
            'name' => ucfirst($type),
            'email' => $type.'-'.uniqid().'@example.test',
            'password' => bcrypt('test-password'),
            'user_type' => $type,
            'status' => 1,
        ], $overrides));

        if ($roleId !== null) {
            $user->forceFill(['role_id' => $roleId])->save();
        }

        return $user;
    }

    public function test_admin_can_read_users_roles_catalog_and_settings(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson('/api/v1/users')->assertOk()->assertJsonStructure(['data', 'meta']);
        $this->getJson('/api/v1/roles')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/v1/roles/catalog')->assertOk()
            ->assertJsonStructure(['data' => ['groups', 'super_admin_only', 'role_definitions']]);
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonStructure(['data']);
    }

    public function test_admin_cannot_write_users_roles_or_settings(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson('/api/v1/users', [
            'name' => 'Staff', 'email' => 'staff@example.test',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertForbidden();
        $this->postJson('/api/v1/roles', ['name' => 'Test'])->assertForbidden();
        $this->putJson('/api/v1/settings', ['company_name' => 'Changed'])->assertForbidden();
    }

    public function test_super_admin_can_read_and_update_settings(): void
    {
        Sanctum::actingAs($this->makeUser('super_admin'));

        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonStructure(['data']);

        $this->putJson('/api/v1/settings', [
            'company_name' => 'Authorization Test Company',
        ])->assertOk()
            ->assertJsonPath('data.company_name', 'Authorization Test Company');

        $this->assertSame(
            'Authorization Test Company',
            DB::table('settings')->where('name', 'company_name')->value('value')
        );
    }

    public function test_inactive_admin_cannot_read_management_data(): void
    {
        Sanctum::actingAs($this->makeUser('admin', ['status' => 0]));
        $this->getJson('/api/v1/users')->assertForbidden();
        $this->getJson('/api/v1/settings')->assertForbidden();
    }

    public function test_non_admin_staff_cannot_enter_management_api(): void
    {
        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson('/api/v1/users')->assertForbidden();
    }

    public function test_super_admin_can_create_staff_but_cannot_escalate_user_type(): void
    {
        Sanctum::actingAs($this->makeUser('super_admin'));

        $this->postJson('/api/v1/users', [
            'name' => 'Escalation', 'email' => 'escalation@example.test',
            'user_type' => 'super_admin',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/users', [
            'name' => 'Staff', 'email' => 'staff@example.test',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertCreated()->assertJsonPath('data.user_type', 'user');
    }

    public function test_legacy_role_metadata_is_non_assignable_and_protected(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Legacy SACCO Role', 'description' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId, 'slug' => 'legacy-sacco-role-'.$roleId,
            'scope_type' => 'self', 'is_system' => false, 'is_protected' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->makeUser('super_admin'));
        $this->postJson('/api/v1/users', [
            'name' => 'Legacy Assignment', 'email' => 'legacy-assignment@example.test',
            'role_id' => $roleId,
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertUnprocessable();

        $this->deleteJson('/api/v1/roles/'.$roleId)->assertForbidden();
    }


    public function test_super_admin_can_edit_other_protected_role_metadata_and_capabilities(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Protected Operations',
            'description' => 'Original description',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId,
            'slug' => 'protected-operations',
            'scope_type' => 'system',
            'is_system' => false,
            'is_protected' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->makeUser('super_admin'));

        $this->putJson('/api/v1/roles/'.$roleId, [
            'name' => 'Protected Operations Updated',
            'description' => 'Updated by Super Admin',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Protected Operations Updated')
            ->assertJsonPath('data.description', 'Updated by Super Admin');

        $this->putJson('/api/v1/roles/'.$roleId.'/capabilities', [
            'capabilities' => ['reports.view'],
        ])->assertOk()
            ->assertJsonPath('data.capabilities', ['reports.view']);

        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'name' => 'Protected Operations Updated',
        ]);

        $this->assertDatabaseHas('web_admin_role_capabilities', [
            'role_id' => $roleId,
            'capability' => 'reports.view',
        ]);
    }

    public function test_super_admin_cannot_edit_super_admin_role_metadata_or_capabilities(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Super Administrator',
            'description' => 'Protected account role',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId,
            'slug' => 'super_admin',
            'scope_type' => 'system',
            'is_system' => true,
            'is_protected' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->makeUser('super_admin'));

        $this->putJson('/api/v1/roles/'.$roleId, [
            'name' => 'Compromised Role',
        ])->assertForbidden();

        $this->putJson('/api/v1/roles/'.$roleId.'/capabilities', [
            'capabilities' => ['reports.view'],
        ])->assertForbidden();

        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'name' => 'Super Administrator',
        ]);
    }

    public function test_non_super_admin_cannot_edit_protected_role_metadata_or_capabilities(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Protected Finance',
            'description' => 'Finance role',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId,
            'slug' => 'protected-finance',
            'scope_type' => 'system',
            'is_system' => false,
            'is_protected' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->makeUser('admin'));

        $this->putJson('/api/v1/roles/'.$roleId, [
            'name' => 'Unauthorized Change',
        ])->assertForbidden();

        $this->putJson('/api/v1/roles/'.$roleId.'/capabilities', [
            'capabilities' => ['reports.view'],
        ])->assertForbidden();

        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'name' => 'Protected Finance',
        ]);
    }

    public function test_metadata_capabilities_are_canonical_and_legacy_sacco_strings_are_inert(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Custom Reporting', 'description' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId, 'slug' => 'custom-reporting-'.$roleId,
            'scope_type' => 'system', 'is_system' => false, 'is_protected' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('web_admin_role_capabilities')->insert([
            'role_id' => $roleId, 'capability' => 'reports.view',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            ['role_id' => $roleId, 'permission' => 'members.index', 'created_at' => now(), 'updated_at' => now()],
            ['role_id' => $roleId, 'permission' => 'vouchers.view', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $staff = $this->makeUser('user', ['role_id' => $roleId]);
        $capabilities = PermissionRegistry::capabilitiesFor($staff);

        $this->assertContains('reports.view', $capabilities);
        $this->assertContains('vouchers.view', $capabilities); // Existing explicit capability strings remain compatible.
        $this->assertNotContains('members.index', $capabilities);
        $this->assertSame('system', PermissionRegistry::scopeFor($staff)->type);
    }

    public function test_settings_write_rejects_unknown_and_secret_keys(): void
    {
        Sanctum::actingAs($this->makeUser('super_admin'));
        $this->putJson('/api/v1/settings', ['smtp_password' => 'secret'])->assertUnprocessable();
    }

    public function test_role_response_matches_flutter_contract(): void
    {
        Sanctum::actingAs($this->makeUser('super_admin'));
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Web Support', 'description' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('web_admin_role_metadata')->insert([
            'role_id' => $roleId, 'slug' => 'web-support-'.$roleId,
            'scope_type' => 'system', 'is_system' => false, 'is_protected' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/roles/catalog')->assertOk()
            ->assertJsonStructure(['data' => ['groups' => ['users'], 'role_definitions']]);
        $this->getJson('/api/v1/roles/'.$roleId)->assertOk()
            ->assertJsonPath('data.assigned_users', [])
            ->assertJsonStructure(['data' => ['catalog_defaults', 'extra_capabilities', 'assigned_users']]);
    }
}
