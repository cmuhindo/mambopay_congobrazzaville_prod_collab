<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\WebAdmin\WebAdminAuthController;
use App\Models\User;
use App\Models\WebCustomerCredential;
use App\Providers\WebAdminAuthServiceProvider;
use App\Support\Capabilities;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Stage 36 Web Admin API authentication.
 *
 * users, roles and permissions use the legacy Staging columns: roles has no
 * slug/scope_type and users has no merchant_id/outlet_id.
 */
class WebAdminAuthTest extends TestCase
{
    private const PASSWORD = 'Correct-Horse-91';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useLegacySqlite();

        // Development already owns these paths, so the test opts in to the
        // override that stays disabled by default.
        $this->assertTrue(WebAdminAuthServiceProvider::registerRoutes($this->app['router'], true));
    }

    public function test_feature_is_disabled_by_default_and_does_not_register_get_user(): void
    {
        $this->assertFalse(config('web_admin_auth.enabled'));
        $this->assertFalse(config('web_admin_auth.allow_route_override'));
        $this->assertNotContains(['GET', 'api/user'], WebAdminAuthServiceProvider::ROUTES);
    }

    public function test_route_guard_refuses_registration_when_a_path_is_already_owned(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $router->post('api/logout', fn () => 'legacy');

        $this->assertFalse(WebAdminAuthServiceProvider::registerRoutes($router, false));
        $this->assertCount(1, $router->getRoutes()->getRoutes());
        $this->assertSame('legacy', $router->getRoutes()->match(Request::create('/api/logout', 'POST'))->run());
    }

    public function test_route_guard_registers_only_the_three_stage36_routes_on_a_free_router(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        $this->assertTrue(WebAdminAuthServiceProvider::registerRoutes($router, false));

        $registered = collect($router->getRoutes()->getRoutes())
            ->flatMap(fn ($route) => collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->map(fn ($m) => [$m, $route->uri()]))
            ->values()
            ->all();
        $this->assertEqualsCanonicalizing(WebAdminAuthServiceProvider::ROUTES, $registered);
    }

    public function test_overridden_routes_resolve_to_the_stage36_controller(): void
    {
        $routes = $this->app['router']->getRoutes();

        $this->assertSame(WebAdminAuthController::class.'@login', $routes->match(Request::create('/api/v1/auth/login', 'POST'))->getActionName());
        $this->assertSame(WebAdminAuthController::class.'@logout', $routes->match(Request::create('/api/logout', 'POST'))->getActionName());
        $this->assertSame(WebAdminAuthController::class.'@capabilities', $routes->match(Request::create('/api/v1/me/capabilities', 'GET'))->getActionName());
        $this->assertNotSame(WebAdminAuthController::class, $routes->match(Request::create('/api/user', 'GET'))->getControllerClass());
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['email', 'password']);

        $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email', 'password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => self::PASSWORD, 'remember' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['remember']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'staff2@example.com',
            'password' => self::PASSWORD,
            'user_type' => 'super_admin',
            'abilities' => ['*'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_type', 'abilities']);

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_invalid_credentials_return_401(): void
    {
        $this->makeUser('admin@example.com', 'admin');

        $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong-password'])
            ->assertStatus(401)
            ->assertExactJson(['success' => false, 'message' => 'Invalid credentials.', 'code' => 'INVALID_CREDENTIALS']);

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => self::PASSWORD])
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_inactive_user_returns_403_without_a_token(): void
    {
        $this->makeUser('inactive@example.com', 'admin', status: 0);

        $this->postJson('/api/v1/auth/login', ['email' => 'inactive@example.com', 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertExactJson(['success' => false, 'message' => 'Account inactive', 'code' => 'ACCOUNT_INACTIVE']);

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_successful_login_returns_a_sanctum_token(): void
    {
        Carbon::setTestNow('2026-10-03 10:00:00');
        $user = $this->makeUser('Admin@Example.com', 'admin');
        $hashBefore = $user->getRawOriginal('password');

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'ADMIN@example.COM', 'password' => self::PASSWORD])
            ->assertOk();

        $token = (string) $response->json('data.token');
        $this->assertNotSame('', $token);
        $response->assertExactJson([
            'success' => true,
            'message' => 'Authenticated',
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'expires_at' => Carbon::now()->addMinutes(10080)->toIso8601String(),
                'abilities' => ['admin', 'evoucher', 'momo', 'profile:read'],
                'user' => [
                    'id' => $user->id,
                    'name' => 'Stage Admin',
                    'email' => 'Admin@Example.com',
                    'user_type' => 'admin',
                    'status' => 1,
                ],
            ],
        ]);

        $stored = PersonalAccessToken::findToken($token);
        $this->assertNotNull($stored);
        $this->assertSame('flutter-web', $stored->name);
        $this->assertTrue($stored->tokenable->is($user));
        $this->assertSame($hashBefore, $user->fresh()->getRawOriginal('password'));
        Carbon::setTestNow();
    }

    public function test_remember_and_non_admin_abilities(): void
    {
        Carbon::setTestNow('2026-10-03 10:00:00');
        $this->makeUser('staff@example.com', 'user', roleId: $this->makeRole('Cashier', ['vouchers.view']));

        $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => self::PASSWORD, 'remember' => true])
            ->assertOk()
            ->assertJsonPath('data.abilities', ['profile:read'])
            ->assertJsonPath('data.expires_at', Carbon::now()->addMinutes(43200)->toIso8601String());
        Carbon::setTestNow();
    }

    public function test_returned_token_authenticates_through_auth_sanctum_and_api_user(): void
    {
        $user = $this->makeUser('admin@example.com', 'admin');
        $token = $this->loginToken('admin@example.com');

        $this->withToken($token)->getJson('/api/v1/me/capabilities')
            ->assertOk()
            ->assertJsonPath('data.user_id', $user->id);

        $this->forgetGuards();
        $this->withToken($token)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', 'admin@example.com');

        $this->forgetGuards();
        $this->withToken('1|not-a-real-token')->getJson('/api/v1/me/capabilities')->assertStatus(401);
        $this->forgetGuards();
        $this->getJson('/api/v1/me/capabilities')->assertStatus(401);
    }

    public function test_capabilities_structure_for_super_admin_and_admin(): void
    {
        $this->makeUser('super@example.com', 'super_admin');
        $this->makeUser('admin@example.com', 'admin');
        $all = config('web_admin_auth.capabilities');
        $superOnly = config('web_admin_auth.super_admin_only');

        $super = $this->withToken($this->loginToken('super@example.com'))->getJson('/api/v1/me/capabilities')
            ->assertOk()
            ->assertJsonStructure(['success', 'message', 'data' => [
                'user_id', 'user_type', 'role_slug', 'role_label', 'capabilities',
                'scope' => ['type', 'merchant_id', 'outlet_id'],
            ]])
            ->assertJsonPath('data.user_type', 'super_admin')
            ->assertJsonPath('data.scope', ['type' => 'system', 'merchant_id' => null, 'outlet_id' => null]);
        $this->assertSame($all, $super->json('data.capabilities'));

        $this->forgetGuards();
        $admin = $this->withToken($this->loginToken('admin@example.com'))->getJson('/api/v1/me/capabilities')->assertOk();
        $this->assertSame(array_values(array_diff($all, $superOnly)), $admin->json('data.capabilities'));
        foreach ($superOnly as $capability) {
            $this->assertNotContains($capability, $admin->json('data.capabilities'));
        }
    }

    public function test_legacy_role_permissions_pass_through_only_known_capabilities(): void
    {
        $roleId = $this->makeRole('Voucher Desk', ['reports.view', 'members.index', 'vouchers.view', 'users.create', 'loans.approve']);
        $this->makeUser('staff@example.com', 'user', roleId: $roleId);

        $this->withToken($this->loginToken('staff@example.com'))->getJson('/api/v1/me/capabilities')
            ->assertOk()
            ->assertJsonPath('data.user_type', 'user')
            ->assertJsonPath('data.role_slug', null)
            ->assertJsonPath('data.role_label', 'Voucher Desk')
            ->assertJsonPath('data.capabilities', ['vouchers.view', 'users.create', 'reports.view'])
            ->assertJsonPath('data.scope.type', 'system');
    }

    public function test_explicit_legacy_mapping_is_applied_and_unmapped_names_stay_inert(): void
    {
        config(['web_admin_auth.legacy_permission_map' => [
            'members.index' => 'customers.view',
            'voucher_reports' => ['reports.view', 'redemptions.view'],
        ]]);
        $roleId = $this->makeRole('Legacy Clerk', ['members.index', 'voucher_reports', 'loans.approve']);
        $this->makeUser('clerk@example.com', 'user', roleId: $roleId);

        $this->withToken($this->loginToken('clerk@example.com'))->getJson('/api/v1/me/capabilities')
            ->assertOk()
            ->assertJsonPath('data.capabilities', ['customers.view', 'redemptions.view', 'reports.view']);
    }

    public function test_user_without_role_gets_no_capabilities(): void
    {
        $this->makeUser('norole@example.com', 'user');

        $this->withToken($this->loginToken('norole@example.com'))->getJson('/api/v1/me/capabilities')
            ->assertOk()
            ->assertJsonPath('data.role_label', null)
            ->assertJsonPath('data.capabilities', [])
            ->assertJsonPath('data.scope', ['type' => 'none', 'merchant_id' => null, 'outlet_id' => null]);
    }

    public function test_capabilities_reject_a_user_deactivated_after_login(): void
    {
        $user = $this->makeUser('admin@example.com', 'admin');
        $token = $this->loginToken('admin@example.com');
        DB::table('users')->where('id', $user->id)->update(['status' => 0]);

        $this->withToken($token)->getJson('/api/v1/me/capabilities')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_logout_deletes_only_the_current_token_and_the_second_token_stays_valid(): void
    {
        $user = $this->makeUser('admin@example.com', 'admin');
        $first = $this->loginToken('admin@example.com');
        $second = $this->loginToken('admin@example.com');
        $other = $user->createToken('admin-api', ['admin'])->plainTextToken;
        $firstId = PersonalAccessToken::findToken($first)->id;

        $this->withToken($first)->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => null, 'message' => 'Token revoked']);

        $this->assertNull(PersonalAccessToken::query()->find($firstId));
        $this->assertNotNull(PersonalAccessToken::findToken($second));
        $this->assertNotNull(PersonalAccessToken::findToken($other));
        $this->assertSame(2, PersonalAccessToken::query()->count());

        $this->forgetGuards();
        $this->withToken($first)->getJson('/api/v1/me/capabilities')->assertStatus(401);

        $this->forgetGuards();
        $this->withToken($second)->getJson('/api/v1/me/capabilities')->assertOk();
        $this->forgetGuards();
        $this->withToken($second)->getJson('/api/user')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_web_customer_token_cannot_use_admin_capabilities_or_logout(): void
    {
        $credential = new WebCustomerCredential();
        $credential->forceFill([
            'customer_id' => 1,
            'web_identifier' => '+242061234567',
            'web_pin_hash' => Hash::make('1234'),
            'status' => 'active',
            'failed_login_attempts' => 0,
            'enrolled_at' => now(),
        ])->save();
        $customerToken = $credential->createToken('web-customer')->plainTextToken;

        $this->withToken($customerToken)->getJson('/api/v1/me/capabilities')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->forgetGuards();
        $this->withToken($customerToken)->postJson('/api/logout')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        $this->assertNotNull(PersonalAccessToken::findToken($customerToken));
    }

    public function test_password_is_never_exposed(): void
    {
        $user = $this->makeUser('admin@example.com', 'admin');
        $hash = $user->getRawOriginal('password');

        $responses = [];
        $responses[] = $login = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => self::PASSWORD]);
        $token = (string) $login->json('data.token');
        $responses[] = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong-password']);
        $this->forgetGuards();
        $responses[] = $this->withToken($token)->getJson('/api/user');
        $this->forgetGuards();
        $responses[] = $this->withToken($token)->getJson('/api/v1/me/capabilities');
        $this->forgetGuards();
        $responses[] = $this->withToken($token)->postJson('/api/logout');

        foreach ($responses as $response) {
            $body = $response->getContent();
            $this->assertStringNotContainsString(self::PASSWORD, $body);
            $this->assertStringNotContainsString('wrong-password', $body);
            $this->assertStringNotContainsString($hash, $body);
            $this->assertStringNotContainsString('"password"', $body);
            $this->assertStringNotContainsString('remember_token', $body);
        }
    }

    public function test_capability_vocabulary_matches_the_flutter_contract_reference(): void
    {
        if (! class_exists(Capabilities::class)) {
            $this->markTestSkipped('Development capability reference is not present.');
        }

        $this->assertSame(Capabilities::all(), config('web_admin_auth.capabilities'));
        $this->assertEqualsCanonicalizing(Capabilities::SUPER_ADMIN_ONLY, config('web_admin_auth.super_admin_only'));
    }

    private function loginToken(string $email): string
    {
        $this->forgetGuards();
        $token = (string) $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => self::PASSWORD])
            ->assertOk()
            ->json('data.token');
        $this->forgetGuards();

        return $token;
    }

    private function forgetGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function makeUser(string $email, string $userType, int $status = 1, ?int $roleId = null): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => $userType === 'admin' ? 'Stage Admin' : 'Stage User',
            'email' => $email,
            'user_type' => $userType,
            'role_id' => $roleId,
            'status' => $status,
            'password' => Hash::make(self::PASSWORD),
            'remember_token' => 'legacy-remember-token',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeRole(string $name, array $permissions): int
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => $name,
            'description' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ($permissions as $permission) {
            DB::table('permissions')->insert([
                'role_id' => $roleId,
                'permission' => $permission,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $roleId;
    }

    private function useLegacySqlite(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.prefix' => '',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('user_type', 20);
            $table->bigInteger('role_id')->nullable();
            $table->integer('status');
            $table->string('profile_picture')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->string('provider')->nullable();
            $table->string('provider_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->bigInteger('branch_id')->nullable();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('role_id');
            $table->string('permission');
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('web_customer_credentials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->unique();
            $table->string('web_identifier')->unique();
            $table->string('web_pin_hash');
            $table->string('status')->index();
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
    }
}
