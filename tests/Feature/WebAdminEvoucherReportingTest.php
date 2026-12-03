<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\WebAdmin\WebAdminEvoucherReportingController;
use App\Models\User;
use App\Models\WebCustomerCredential;
use App\Providers\WebAdminReportingServiceProvider;
use App\Services\MomoSettlementService;
use App\Services\VoucherCollectionService;
use App\Services\VoucherRedemptionService;
use App\Services\WebAdminReporting\StagingEvoucherReportingAdapter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stage 36.1 Staging-native eVoucher dashboard and activity.
 *
 * The eVoucher tables use the Staging columns (legacy migrations plus the
 * Staging-only fee, current_state, top-up and ext_tracking_id columns) and none
 * of the Development-only columns. Fixture status values are the ones observed
 * in the Staging value audit.
 */
class WebAdminEvoucherReportingTest extends TestCase
{
    private const STAGING_FIELDS = [
        'customer_vouchers' => [
            'id', 'voucher_id', 'voucher_code', 'amount', 'initial_amount', 'topup_total_amount', 'status',
            'current_state', 'transaction_status', 'created_at', 'sender_msisdn', 'receiver_msisdn', 'merchant_id',
            'merchant_name', 'agent_msisdn', 'agent_name', 'payment_method', 'payment_provider', 'external_txn_id',
            'total_fees', 'commission_fees', 'wallet_collection_fees', 'wallet_payout_fees',
        ],
        'voucher_redemptions' => [
            'id', 'voucher_id', 'voucher_code', 'amount', 'merchant_id', 'merchant_name', 'agent_name', 'agent_msisdn',
            'txn_id', 'ext_id', 'ext_tracking_id', 'status', 'created_at',
        ],
        'voucher_refunds' => [
            'id', 'voucher_id', 'voucher_code', 'amount', 'merchant_id', 'merchant_name', 'sender_msisdn', 'txn_id',
            'ext_id', 'status', 'created_at',
        ],
    ];

    private const DEVELOPMENT_ONLY_FIELDS = [
        'parent_voucher_id', 'collection_status', 'collection_amount', 'customer_voucher_id', 'outlet_id', 'agent_id',
        'refund_reason', 'financial_transaction_id', 'collection_financial_transaction_id', 'payout_financial_transaction_id',
    ];

    private const SENDER = '242060000001';

    private const RECEIVER = '242060000002';

    private const AGENT = '242060000003';

    private int $voucherSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useStagingSqlite();
        Carbon::setTestNow(Carbon::parse('2026-10-04 12:00:00', 'Africa/Brazzaville'));
        config(['web_admin_reporting.storage_timezone' => 'UTC']);

        // Development already owns these paths, so the test opts in to the
        // override that stays disabled by default.
        $this->assertTrue(WebAdminReportingServiceProvider::registerRoutes($this->app['router'], true));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feature_is_disabled_by_default_and_guard_fails_closed(): void
    {
        // Isolate the guard test from staging's runtime feature-flag settings.
        config(['web_admin_reporting.enabled' => false]);
        config(['web_admin_reporting.allow_route_override' => false]);

        $this->assertFalse(config('web_admin_reporting.enabled'));
        $this->assertFalse(config('web_admin_reporting.allow_route_override'));

        $router = new Router($this->app['events'], $this->app);
        $router->get('api/v1/admin/evoucher/dashboard', fn () => 'existing');
        $this->assertFalse(WebAdminReportingServiceProvider::registerRoutes($router, false));
        $this->assertCount(1, $router->getRoutes()->getRoutes());
        $this->assertSame('existing', $router->getRoutes()->match(Request::create('/api/v1/admin/evoucher/dashboard', 'GET'))->run());
    }

    public function test_guard_registers_exactly_the_two_get_routes_on_a_free_router(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        $this->assertTrue(WebAdminReportingServiceProvider::registerRoutes($router, false));

        $registered = collect($router->getRoutes()->getRoutes())
            ->flatMap(fn ($route) => collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->map(fn ($m) => [$m, $route->uri()]))
            ->values()
            ->all();
        $this->assertEqualsCanonicalizing(WebAdminReportingServiceProvider::ROUTES, $registered);
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $this->assertContains('auth:sanctum', $route->gatherMiddleware());
        }
    }

    public function test_overridden_routes_resolve_to_the_reporting_controller(): void
    {
        $routes = $this->app['router']->getRoutes();

        $this->assertSame(WebAdminEvoucherReportingController::class.'@dashboard', $routes->match(Request::create('/api/v1/admin/evoucher/dashboard', 'GET'))->getActionName());
        $this->assertSame(WebAdminEvoucherReportingController::class.'@activity', $routes->match(Request::create('/api/v1/admin/evoucher/activity', 'GET'))->getActionName());
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/admin/evoucher/dashboard')->assertStatus(401);
        $this->getJson('/api/v1/admin/evoucher/activity')->assertStatus(401);
        $this->withToken('1|not-a-real-token')->getJson('/api/v1/admin/evoucher/dashboard')->assertStatus(401);
    }

    public function test_web_customer_token_is_rejected(): void
    {
        $credential = new WebCustomerCredential();
        $credential->forceFill([
            'customer_id' => 1,
            'web_identifier' => '+242061234567',
            'web_pin_hash' => Hash::make('1234'),
            'status' => 'active',
            'failed_login_attempts' => 0,
        ])->save();
        $token = $credential->createToken('web-customer')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/evoucher/dashboard')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_staff_authorization_policy(): void
    {
        $inactive = $this->tokenFor($this->makeUser('admin', status: 0));
        $this->withToken($inactive)->getJson('/api/v1/admin/evoucher/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

        $this->forgetGuards();
        $noRole = $this->tokenFor($this->makeUser('user'));
        $this->withToken($noRole)->getJson('/api/v1/admin/evoucher/dashboard')
            ->assertStatus(403)
            ->assertExactJson(['success' => false, 'message' => 'Forbidden', 'code' => 'FORBIDDEN']);
        $this->forgetGuards();
        $this->withToken($noRole)->getJson('/api/v1/admin/evoucher/activity')->assertStatus(403);

        $this->forgetGuards();
        $customerUser = $this->tokenFor($this->makeUser('customer'));
        $this->withToken($customerUser)->getJson('/api/v1/admin/evoucher/activity')->assertStatus(403);

        $this->forgetGuards();
        $voucherViewer = $this->tokenFor($this->makeUser('user', roleId: $this->makeRole('Voucher Desk', ['vouchers.view'])));
        $this->withToken($voucherViewer)->getJson('/api/v1/admin/evoucher/activity')->assertOk();
        $this->forgetGuards();
        $this->withToken($voucherViewer)->getJson('/api/v1/admin/evoucher/dashboard')->assertStatus(403);

        $this->forgetGuards();
        $legacyNames = $this->tokenFor($this->makeUser('user', roleId: $this->makeRole('Legacy', ['customer_vouchers.index', 'reports.index'])));
        $this->withToken($legacyNames)->getJson('/api/v1/admin/evoucher/activity')->assertStatus(403);

        $this->forgetGuards();
        $analyst = $this->tokenFor($this->makeUser('user', roleId: $this->makeRole('Analyst', ['vouchers.view', 'reports.view'])));
        $this->withToken($analyst)->getJson('/api/v1/admin/evoucher/dashboard')->assertOk();

        foreach (['admin', 'super_admin'] as $type) {
            $this->forgetGuards();
            $token = $this->tokenFor($this->makeUser($type));
            $this->withToken($token)->getJson('/api/v1/admin/evoucher/dashboard')->assertOk();
            $this->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/admin/evoucher/activity')->assertOk();
        }
    }

    public function test_schema_matches_staging_and_adapter_reads_only_staging_columns(): void
    {
        foreach (self::STAGING_FIELDS as $table => $fields) {
            $columns = Schema::getColumnListing($table);
            foreach ($fields as $field) {
                $this->assertContains($field, $columns, "{$table}.{$field}");
            }
            foreach (self::DEVELOPMENT_ONLY_FIELDS as $field) {
                $this->assertNotContains($field, $columns, "{$table}.{$field} must not exist");
            }
        }

        foreach (StagingEvoucherReportingAdapter::STAGING_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertContains($column, self::STAGING_FIELDS[$table], "{$table}.{$column}");
            }
        }
    }

    public function test_dashboard_structure_and_staging_lifecycle_fixtures(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');

        $response = $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01', 'granularity' => 'day'])
            ->assertOk()
            ->assertJsonStructure([
                'success', 'message',
                'data' => [
                    'period' => ['from', 'to', 'timezone', 'granularity'],
                    'supported_filters',
                    'summary' => ['total_vouchers', 'purchased', 'active', 'pending', 'partially_redeemed', 'fully_redeemed', 'redeemed', 'cancelled', 'expired', 'failed'],
                    'financial' => ['voucher_value', 'purchase_fees', 'total_collected', 'redeemed_value', 'payout_value', 'refunded_value', 'verified_channel_collections' => ['individual_vouchers' => ['count', 'collected_amount', 'face_value'], 'group_vouchers' => ['count', 'collected_amount', 'face_value'], 'corporate_bulk' => ['count', 'collected_amount', 'face_value'], 'topups' => ['count', 'collected_amount', 'face_value']], 'cancellation_fees', 'remaining_value', 'fees'],
                    'lifecycle' => ['purchase', 'collection', 'active', 'partial_redemption', 'full_redemption', 'payout', 'cancellation', 'expiry', 'refund'],
                    'trends' => ['collection', 'redemptions'],
                    'attention',
                    'breakdowns' => ['voucher_status', 'voucher_current_state', 'collection_outcome', 'redemption_status', 'redemption_outcome', 'refund_status', 'stored_fees'],
                ],
                'meta' => ['source', 'unavailable_metrics', 'provisional_metrics'],
            ])
            ->assertJsonPath('data.period.timezone', 'Africa/Brazzaville')
            ->assertJsonPath('data.period.from', '2026-10-01T00:00:00+01:00')
            ->assertJsonPath('data.period.to', '2026-10-01T23:59:59+01:00');

        $this->assertSame([
            'total_vouchers' => 11,
            'purchased' => null,
            'active' => 2,
            'pending' => 2,
            'partially_redeemed' => 1,
            'fully_redeemed' => 1,
            'redeemed' => 2,
            'cancelled' => 1,
            'expired' => null,
            'failed' => 1,
            'retired' => 1,
            'inactive' => 1,
            'unclassified' => 1,
        ], $response->json('data.summary'));

        $this->assertSame([
            'voucher_value' => null,
            'purchase_fees' => null,
            'total_collected' => null,
            'redeemed_value' => 1505,
            'payout_value' => null,
            'refunded_value' => 0,
            'verified_channel_collections' => [
                'individual_vouchers' => ['count' => 5, 'collected_amount' => null, 'face_value' => null],
                'group_vouchers' => ['count' => 0, 'collected_amount' => null, 'face_value' => null],
                'corporate_bulk' => ['count' => 0, 'collected_amount' => null, 'face_value' => null],
                'topups' => ['count' => 0, 'collected_amount' => null, 'face_value' => null],
            ],
            'cancellation_fees' => null,
            'remaining_value' => null,
            'fees' => null,
        ], $response->json('data.financial'));

        $response
            ->assertJsonPath('data.lifecycle.purchase', ['count' => null, 'value' => null])
            ->assertJsonPath('data.lifecycle.collection', ['count' => null, 'value' => null])
            ->assertJsonPath('data.lifecycle.full_redemption', ['count' => 1, 'value' => null])
            ->assertJsonPath('data.lifecycle.payout', ['count' => 2, 'value' => null])
            ->assertJsonPath('data.lifecycle.expiry', ['count' => null, 'value' => null])
            ->assertJsonPath('data.lifecycle.refund', ['count' => 0, 'value' => 0])
            ->assertJsonPath('data.trends.collection', null)
            ->assertJsonPath('data.trends.redemptions', [['date' => '2026-10-01', 'value' => 1505]]);

        $this->assertSame([
            ['outcome' => 'successful', 'count' => 3],
            ['outcome' => 'failed', 'count' => 1],
            ['outcome' => 'pending', 'count' => 2],
            ['outcome' => 'overwritten_by_redemption', 'count' => 3],
            ['outcome' => 'unknown', 'count' => 1],
            ['outcome' => 'unclassified', 'count' => 1],
        ], $response->json('data.breakdowns.collection_outcome'));

        $this->assertEqualsCanonicalizing([
            ['outcome' => 'successful', 'count' => 2, 'amount' => 1505],
            ['outcome' => 'failed', 'count' => 2, 'amount' => 320],
            ['outcome' => 'pending', 'count' => 1, 'amount' => 10],
            ['outcome' => 'unverified', 'count' => 1, 'amount' => 50],
            ['outcome' => 'unclassified', 'count' => 0, 'amount' => 0],
        ], $response->json('data.breakdowns.redemption_outcome'));

        $this->assertSame(
            ['vouchers_pending_collection' => 2, 'payouts_pending' => 1, 'payouts_failed' => 2, 'redemptions_unverified' => 1],
            collect($response->json('data.attention'))->pluck('count', 'code')->all()
        );

        $this->assertArrayHasKey('summary.purchased', $response->json('meta.unavailable_metrics'));
        $this->assertArrayHasKey('lifecycle.purchase', $response->json('meta.unavailable_metrics'));
        $this->assertArrayHasKey('financial.remaining_value', $response->json('meta.unavailable_metrics'));
        $this->assertArrayHasKey('financial.redeemed_value', $response->json('meta.provisional_metrics'));
    }

    public function test_retired_is_not_counted_as_fully_redeemed(): void
    {
        $this->voucher('retired', null, 'redeemed 10', '2026-10-01 10:00:00');
        $this->voucher('retired', 'fully_redeemed', 'redeemed 5.00', '2026-10-01 10:00:00');

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.summary.retired', 2)
            ->assertJsonPath('data.summary.fully_redeemed', 0)
            ->assertJsonPath('data.summary.redeemed', 0);
    }

    public function test_null_fee_fields_are_reported_as_unavailable_not_zero(): void
    {
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 10:00:00');
        $this->voucher('FAILED', 'FAILED', 'FAILED', '2026-10-01 11:00:00');

        $fees = $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.financial.purchase_fees', null)
            ->assertJsonPath('data.breakdowns.stored_fees.certified', false)
            ->json('data.breakdowns.stored_fees.columns');

        foreach (StagingEvoucherReportingAdapter::FEE_COLUMNS as $column) {
            $this->assertSame(['sum' => null, 'rows_with_value' => 0, 'rows_null' => 2], $fees[$column]);
        }

        $this->forgetGuards();
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 12:00:00', fees: ['total_fees' => 25.5, 'commission_fees' => 0]);
        $fees = $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])->json('data.breakdowns.stored_fees.columns');
        $this->assertSame(['sum' => 25.5, 'rows_with_value' => 1, 'rows_null' => 2], $fees['total_fees']);
        $this->assertSame(['sum' => 0, 'rows_with_value' => 1, 'rows_null' => 2], $fees['commission_fees']);
        $this->assertSame(['sum' => null, 'rows_with_value' => 0, 'rows_null' => 3], $fees['wallet_payout_fees']);
    }

    public function test_successful_pending_and_failed_financial_outcomes_in_activity(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');

        $rows = collect($this->activity(['from' => '2026-10-01', 'to' => '2026-10-01', 'per_page' => 100])->assertOk()->json('data'));

        $redemptions = $rows->where('event', 'REDEMPTION')->pluck('outcome', 'status')->all();
        $this->assertSame('successful', $redemptions['PAYOUT SUCCESSFUL']);
        $this->assertSame('failed', $redemptions['PAYOUT FAILED']);
        $this->assertSame('failed', $redemptions['FAILED - LOW BALANCE OR LIMIT']);
        $this->assertSame('pending', $redemptions['PENDING_PAYOUT']);
        $this->assertSame('unverified', $redemptions['completed']);

        $purchases = $rows->where('event', 'PURCHASE')->keyBy('status');
        $this->assertSame('successful', $purchases['active']['outcome']);
        $this->assertSame('failed', $purchases['FAILED']['outcome']);
        $this->assertSame('pending', $purchases['PENDING']['outcome']);
        $this->assertSame('overwritten_by_redemption', $purchases['fully_redeemed']['outcome']);
        $this->assertSame('retired', $purchases['retired']['lifecycle']);
        $this->assertSame('unclassified', $purchases['mystery']['lifecycle']);

        $refund = $rows->firstWhere('event', 'REFUND');
        $this->assertSame('unverified', $refund['outcome']);
        $this->assertSame('refund', $refund['lifecycle']);
    }

    public function test_activity_filters_by_event_status_search_and_merchant(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');
        $window = ['from' => '2026-10-01', 'to' => '2026-10-01'];

        $this->activity($window + ['event' => 'REFUND'])->assertOk()->assertJsonPath('meta.total', 2);
        $this->forgetGuards();
        $this->activity($window + ['event' => 'REDEMPTION', 'status' => 'PAYOUT SUCCESSFUL'])->assertJsonPath('meta.total', 2);
        $this->forgetGuards();
        $this->activity($window + ['search' => 'RDM-1'])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event', 'REDEMPTION')
            ->assertJsonPath('data.0.application_reference', 'TXN-RDM-1');
        $this->forgetGuards();
        $this->activity($window + ['merchant_id' => 7])->assertJsonPath('meta.total', 1);
    }

    public function test_date_boundaries_follow_africa_brazzaville_with_utc_storage(): void
    {
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-09-30 22:59:59');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-09-30 23:00:00');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 22:59:59');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 23:00:00');
        $this->redemption('PAYOUT SUCCESSFUL', 100, '2026-09-30 23:30:00');
        $this->redemption('PAYOUT SUCCESSFUL', 40, '2026-09-30 22:30:00');

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.summary.total_vouchers', 2)
            ->assertJsonPath('data.trends.redemptions', [['date' => '2026-10-01', 'value' => 100]]);

        $this->forgetGuards();
        $this->dashboard(['from' => '2026-09-30', 'to' => '2026-10-01'])
            ->assertJsonPath('data.trends.redemptions', [
                ['date' => '2026-09-30', 'value' => 40],
                ['date' => '2026-10-01', 'value' => 100],
            ]);

        $this->forgetGuards();
        $this->activity(['from' => '2026-10-01', 'to' => '2026-10-01', 'event' => 'REDEMPTION'])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.occurred_at', '2026-10-01T00:30:00+01:00');
    }

    public function test_date_boundaries_with_brazzaville_storage(): void
    {
        config(['web_admin_reporting.storage_timezone' => null, 'app.timezone' => 'Africa/Brazzaville']);
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-09-30 23:59:59');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 00:00:00');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 23:59:59');
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-02 00:00:00');

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])->assertJsonPath('data.summary.total_vouchers', 2);
    }

    public function test_default_window_is_the_last_30_days_in_brazzaville(): void
    {
        $this->dashboard()
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-09-05T00:00:00+01:00')
            ->assertJsonPath('data.period.to', '2026-10-04T23:59:59+01:00');
    }

    public function test_activity_pagination_is_stable_and_bounded(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 0'.($i % 3).':00:00');
        }
        for ($i = 0; $i < 8; $i++) {
            $this->redemption('PAYOUT SUCCESSFUL', 10, '2026-10-01 01:00:00');
        }
        for ($i = 0; $i < 5; $i++) {
            $this->refund('completed', 5, '2026-10-01 02:00:00');
        }
        $window = ['from' => '2026-10-01', 'to' => '2026-10-01', 'per_page' => 10];

        $seen = [];
        $ordered = [];
        foreach ([1, 2, 3] as $page) {
            $this->forgetGuards();
            $response = $this->activity($window + ['page' => $page])->assertOk()
                ->assertJsonPath('meta.total', 25)
                ->assertJsonPath('meta.last_page', 3)
                ->assertJsonPath('meta.current_page', $page);
            foreach ($response->json('data') as $row) {
                $seen[] = $row['event'].'#'.$row['source_id'];
                $ordered[] = $row['occurred_at'];
            }
            if ($page === 3) {
                $response->assertJsonCount(5, 'data')->assertJsonPath('meta.from', 21)->assertJsonPath('meta.to', 25);
            }
        }
        $this->assertCount(25, array_unique($seen));
        $sorted = $ordered;
        rsort($sorted);
        $this->assertSame($sorted, $ordered);

        $this->forgetGuards();
        $this->activity($window + ['page' => 4])->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 25);
    }

    public function test_empty_datasets(): void
    {
        $this->activity(['from' => '2026-10-01', 'to' => '2026-10-02'])
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [],
                'message' => 'OK',
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 10,
                    'total' => 0,
                    'from' => null,
                    'to' => null,
                    'period' => [
                        'from' => '2026-10-01T00:00:00+01:00',
                        'to' => '2026-10-02T23:59:59+01:00',
                        'timezone' => 'Africa/Brazzaville',
                        'granularity' => 'day',
                    ],
                    'supported_filters' => WebAdminEvoucherReportingController::ACTIVITY_FILTERS,
                    'source' => 'staging_native',
                ],
            ]);

        $this->forgetGuards();
        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-02'])
            ->assertOk()
            ->assertJsonPath('data.summary.total_vouchers', 0)
            ->assertJsonPath('data.summary.active', 0)
            ->assertJsonPath('data.summary.purchased', null)
            ->assertJsonPath('data.financial.redeemed_value', 0)
            ->assertJsonPath('data.financial.remaining_value', null)
            ->assertJsonPath('data.attention', [])
            ->assertJsonPath('data.trends.redemptions', [
                ['date' => '2026-10-01', 'value' => 0],
                ['date' => '2026-10-02', 'value' => 0],
            ]);
    }

    public function test_unsupported_and_invalid_filters_are_rejected(): void
    {
        foreach (['outlet_id' => 3, 'agent_id' => 4, 'category_id' => 5, 'lifecycle' => 'expiry', 'status' => 'active', 'foo' => 'bar'] as $key => $value) {
            $this->forgetGuards();
            $this->dashboard([$key => $value])
                ->assertStatus(422)
                ->assertJsonPath('code', 'UNSUPPORTED_FILTER')
                ->assertJsonStructure(['errors' => [$key]]);
        }

        foreach (['outlet_id' => 3, 'agent_id' => 4, 'category_id' => 5, 'lifecycle' => 'refund'] as $key => $value) {
            $this->forgetGuards();
            $this->activity([$key => $value])->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILTER');
        }

        $invalid = [
            [['event' => 'COLLECTION'], 'event'],
            [['event' => 'EXPIRY'], 'event'],
            [['per_page' => 101], 'per_page'],
            [['page' => 0], 'page'],
            [['page' => 1001], 'page'],
            [['from' => '01/10/2026'], 'from'],
            [['from' => '2026-10-02', 'to' => '2026-10-01'], 'to'],
            [['from' => '2025-01-01', 'to' => '2026-10-01'], 'from'],
            [['merchant_id' => 'abc'], 'merchant_id'],
        ];
        foreach ($invalid as [$query, $field]) {
            $this->forgetGuards();
            $this->activity($query)
                ->assertStatus(422)
                ->assertJsonPath('code', 'VALIDATION_ERROR')
                ->assertJsonStructure(['errors' => [$field]]);
        }

        $this->forgetGuards();
        $this->dashboard(['granularity' => 'week'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_reporting_is_read_only(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');
        foreach ([VoucherCollectionService::class, VoucherRedemptionService::class, MomoSettlementService::class] as $service) {
            $this->app->bind($service, fn () => throw new \LogicException("{$service} must not be resolved by reporting."));
        }
        $token = $this->tokenFor($this->makeUser('super_admin'));
        $before = $this->tableFingerprint();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower(trim($query->sql));
        });

        $this->withToken($token)->getJson('/api/v1/admin/evoucher/dashboard?from=2026-10-01&to=2026-10-01')->assertOk();
        $this->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/evoucher/activity?from=2026-10-01&to=2026-10-01&search=RDM-1')->assertOk();

        $reporting = array_filter($queries, fn ($sql) => preg_match('/customer_vouchers|voucher_redemptions|voucher_refunds|customer_payment_attempts|customer_voucher_batches|bulk_order_payments|bulk_orders|customer_voucher_topups|customer_voucher_batch_items|bulk_order_items/', $sql) === 1);
        $this->assertNotEmpty($reporting);
        foreach ($reporting as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|replace|alter|drop|truncate|create)\b/', $sql);
        }
        foreach ($queries as $sql) {
            if (! str_starts_with($sql, 'select')) {
                $this->assertMatchesRegularExpression('/^update "personal_access_tokens" set "last_used_at"/', $sql);
            }
        }
        $this->assertSame($before, $this->tableFingerprint());
    }

    public function test_responses_do_not_expose_personal_data_or_secrets(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');
        $token = $this->tokenFor($this->makeUser('admin'));

        $bodies = [
            $this->withToken($token)->getJson('/api/v1/admin/evoucher/dashboard?from=2026-10-01&to=2026-10-01')->assertOk()->getContent(),
        ];
        $this->forgetGuards();
        $bodies[] = $this->withToken($token)->getJson('/api/v1/admin/evoucher/activity?from=2026-10-01&to=2026-10-01&per_page=100')->assertOk()->getContent();

        $plainToken = explode('|', $token, 2)[1];
        foreach ($bodies as $body) {
            foreach ([self::SENDER, self::RECEIVER, self::AGENT, $plainToken, 'passcode', 'pin', 'msisdn', 'password'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }

    public function test_verified_collection_channels_are_separate_and_count_payments_once(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');
        $voucherId = DB::table('customer_vouchers')->where('voucher_code', 'CV-1')->value('id');

        $attemptId = DB::table('customer_payment_attempts')->insertGetId([
            'direction' => 'COLLECTION', 'status' => 'SUCCEEDED', 'amount' => 206, 'completed_at' => '2026-10-01 10:05:00',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('customer_voucher_batches')->insert([
            'payment_attempt_id' => $attemptId, 'state' => 'issued', 'merchant_id' => null,
            'aggregate_amount' => 206, 'voucher_amount' => 100, 'recipient_count' => 2, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        // A successful attempt without an issued batch must not count.
        $pendingBatchAttempt = DB::table('customer_payment_attempts')->insertGetId([
            'direction' => 'COLLECTION', 'status' => 'SUCCEEDED', 'amount' => 999, 'completed_at' => '2026-10-01 10:05:00',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('customer_voucher_batches')->insert([
            'payment_attempt_id' => $pendingBatchAttempt, 'state' => 'pending', 'merchant_id' => null,
            'aggregate_amount' => 999, 'voucher_amount' => 100, 'recipient_count' => 10, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);

        $orderId = DB::table('bulk_orders')->insertGetId([
            'merchant_id' => null, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('bulk_order_payments')->insert([
            'bulk_order_id' => $orderId, 'state' => 'confirmed', 'provider_amount' => 515,
            'face_total' => 500, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('bulk_order_payments')->insert([
            'bulk_order_id' => $orderId + 1, 'state' => 'pending', 'provider_amount' => 1000,
            'face_total' => 1000, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('customer_voucher_topups')->insert([
            'customer_voucher_id' => $voucherId, 'amount' => 50, 'status' => 'SUCCEEDED',
            'completed_at' => '2026-10-01 11:00:00', 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 11:00:00',
        ]);
        DB::table('customer_voucher_topups')->insert([
            'customer_voucher_id' => $voucherId, 'amount' => 75, 'status' => 'PENDING',
            'completed_at' => null, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.financial.total_collected', null)
            ->assertJsonPath('data.financial.verified_channel_collections.group_vouchers.count', 1)
            ->assertJsonPath('data.financial.verified_channel_collections.group_vouchers.collected_amount', 206)
            ->assertJsonPath('data.financial.verified_channel_collections.corporate_bulk.count', 1)
            ->assertJsonPath('data.financial.verified_channel_collections.corporate_bulk.collected_amount', 515)
            ->assertJsonPath('data.financial.verified_channel_collections.corporate_bulk.face_value', 500)
            ->assertJsonPath('data.financial.verified_channel_collections.topups.count', 1)
            ->assertJsonPath('data.financial.verified_channel_collections.topups.collected_amount', 50);
    }

    public function test_individual_voucher_channel_is_unavailable_without_authoritative_purchase_payment_link(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');

        // Even apparently successful transaction_status values cannot establish
        // individual collections: redemption overwrites the field and payment references
        // are not reliably linked to an individual voucher.
        $groupVoucherId = DB::table('customer_vouchers')->where('voucher_code', 'CV-2')->value('id');
        $bulkVoucherId = DB::table('customer_vouchers')->where('voucher_code', 'CV-5')->value('id');
        DB::table('customer_voucher_batch_items')->insert([
            'customer_voucher_id' => $groupVoucherId,
            'created_at' => '2026-10-01 10:00:00',
            'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('bulk_order_items')->insert([
            'customer_voucher_id' => $bulkVoucherId,
            'created_at' => '2026-10-01 10:00:00',
            'updated_at' => '2026-10-01 10:00:00',
        ]);

        // Airtel's individual success marker is SUCCESS; MTN uses SUCCESSFUL.
        // Neither marker is sufficient evidence of an attributable collection.
        $this->voucher('active', 'active', 'SUCCESS', '2026-10-01 12:00:00', 75);
        $this->voucher('active', 'active', 'SUCCESSFUL', '2026-10-01 13:00:00', 125);

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.financial.verified_channel_collections.individual_vouchers.count', 5)
            ->assertJsonPath('data.financial.verified_channel_collections.individual_vouchers.collected_amount', null)
            ->assertJsonPath('data.financial.verified_channel_collections.individual_vouchers.face_value', null)
            ->assertJsonPath('data.financial.total_collected', null)
            ->assertJsonFragment([
                'financial.verified_channel_collections.individual_vouchers' => 'Unavailable: individual purchase rows have no authoritative purchase-to-payment link. transaction_status is overwritten by redemption, voucher amount is a mutable balance, and external transaction references can be shared across multiple vouchers.',
            ]);
    }

    public function test_refund_reporting_uses_writer_outcomes_and_does_not_promote_legacy_completed(): void
    {
        $this->seedStagingFixture('2026-10-01 10:00:00');
        DB::table('voucher_refunds')->insert([
            'voucher_code' => 'RF-OK', 'amount' => 40, 'status' => 'PAYOUT SUCCESSFUL',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('voucher_refunds')->insert([
            'voucher_code' => 'RF-FAIL', 'amount' => 20, 'status' => 'PAYOUT FAILED',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        DB::table('voucher_refunds')->insert([
            'voucher_code' => 'RF-OLD', 'amount' => 10, 'status' => 'completed',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);

        $this->dashboard(['from' => '2026-10-01', 'to' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('data.financial.refunded_value', 40)
            ->assertJsonPath('data.lifecycle.refund.count', 1);
    }

    private function dashboard(array $query = []): TestResponse
    {
        return $this->withToken($this->adminToken())->getJson('/api/v1/admin/evoucher/dashboard'.$this->qs($query));
    }

    private function activity(array $query = []): TestResponse
    {
        return $this->withToken($this->adminToken())->getJson('/api/v1/admin/evoucher/activity'.$this->qs($query));
    }

    private function qs(array $query): string
    {
        return $query === [] ? '' : '?'.http_build_query($query);
    }

    private ?string $adminToken = null;

    private function adminToken(): string
    {
        return $this->adminToken ??= $this->tokenFor($this->makeUser('admin'));
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('flutter-web', ['admin'])->plainTextToken;
    }

    private function forgetGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function makeUser(string $userType, int $status = 1, ?int $roleId = null): User
    {
        static $seq = 0;
        $seq++;
        $id = DB::table('users')->insertGetId([
            'name' => "Staff {$seq}",
            'email' => "staff{$seq}@example.com",
            'user_type' => $userType,
            'role_id' => $roleId,
            'status' => $status,
            'password' => Hash::make('Secret-Pass-1'),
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
        $roleId = DB::table('roles')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($permissions as $permission) {
            DB::table('permissions')->insert(['role_id' => $roleId, 'permission' => $permission, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $roleId;
    }

    private function seedStagingFixture(string $at): void
    {
        $this->voucher('FAILED', 'FAILED', 'FAILED', $at, 1000);
        $this->voucher('cancelled', 'expired', 'SUCCESSFUL', $at, 1000, fees: ['total_fees' => 25.5]);
        $this->voucher('partially_redeemed', 'partially_redeemed', 'paritally redeemed 5', $at, 15);
        $this->voucher('retired', null, 'redeemed 10', $at, 10);
        $this->voucher('active', 'active', 'SUCCESSFUL', $at, 500);
        $this->voucher('fully_redeemed', 'fully_redeemed', 'redeemed 1500.00', $at, 1500, merchantId: 7, fees: [
            'total_fees' => 50, 'commission_fees' => 10, 'wallet_collection_fees' => 20, 'wallet_payout_fees' => 20,
        ]);
        $this->voucher('CREATED', 'CREATED', 'CREATED', $at, 200);
        $this->voucher('PENDING', null, 'PENDING', $at, 300);
        $this->voucher('inactive', 'INACTIVE', null, $at, 100);
        $this->voucher('active', 'scheduled', 'SUCCESSFUL', $at, 250);
        $this->voucher('mystery', null, 'ODD', $at, 5);

        $this->redemption('PAYOUT SUCCESSFUL', 1500, $at, 'RDM-1');
        $this->redemption('PAYOUT SUCCESSFUL', 5.00, $at);
        $this->redemption('FAILED - LOW BALANCE OR LIMIT', 300, $at);
        $this->redemption('completed', 50, $at);
        $this->redemption('PAYOUT FAILED', 20, $at);
        $this->redemption('PENDING_PAYOUT', 10, $at);

        $this->refund('completed', 1000, $at);
        $this->refund('completed', 250.50, $at);
    }

    private function voucher(string $status, ?string $currentState, ?string $transactionStatus, string $createdAt, float $amount = 100, ?int $merchantId = 3, array $fees = []): int
    {
        $this->voucherSeq++;

        return DB::table('customer_vouchers')->insertGetId(array_merge([
            'customer_name' => 'Customer',
            'receiver_msisdn' => self::RECEIVER,
            'voucher_name' => 'Groceries',
            'voucher_id' => 1,
            'voucher_type' => 'SINGLE',
            'voucher_code' => 'CV-'.$this->voucherSeq,
            'amount' => $amount,
            'initial_amount' => $amount,
            'topup_total_amount' => 0,
            'status' => $status,
            'current_state' => $currentState,
            'transaction_status' => $transactionStatus,
            'sender_msisdn' => self::SENDER,
            'payment_method' => 'MOMO',
            'payment_provider' => 'MTN',
            'external_txn_id' => 'EXT-CV-'.$this->voucherSeq,
            'merchant_name' => 'Shop',
            'merchant_id' => $merchantId,
            'agent_msisdn' => self::AGENT,
            'agent_name' => 'Agent A',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $fees));
    }

    private function redemption(string $status, float $amount, string $createdAt, ?string $code = null): void
    {
        static $seq = 0;
        $seq++;
        DB::table('voucher_redemptions')->insert([
            'voucher_name' => 'Groceries',
            'voucher_id' => 1,
            'voucher_code' => $code ?? 'RV-'.$seq.'-'.uniqid(),
            'amount' => $amount,
            'merchant_name' => 'Shop',
            'merchant_id' => 3,
            'agent_name' => 'Agent A',
            'agent_msisdn' => self::AGENT,
            'txn_id' => 'TXN-'.($code ?? 'R'.$seq.'-'.uniqid()),
            'ext_id' => 'EXT-R-'.$seq.'-'.uniqid(),
            'ext_tracking_id' => null,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function refund(string $status, float $amount, string $createdAt): void
    {
        DB::table('voucher_refunds')->insert([
            'voucher_name' => 'Groceries',
            'voucher_id' => 1,
            'voucher_code' => 'CV-REF-'.uniqid(),
            'amount' => $amount,
            'merchant_name' => 'Shop',
            'merchant_id' => 3,
            'sender_name' => 'Customer',
            'sender_msisdn' => self::SENDER,
            'txn_id' => 'TXN-REF-'.uniqid(),
            'ext_id' => null,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function tableFingerprint(): array
    {
        $fingerprint = [];
        foreach (array_keys(self::STAGING_FIELDS) as $table) {
            $fingerprint[$table] = md5(json_encode(DB::table($table)->orderBy('id')->get()));
        }

        return $fingerprint;
    }

    private function useStagingSqlite(): void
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
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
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
            $table->string('status');
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        // Staging customer_vouchers: legacy 2024-2025 migrations plus the
        // Staging-only fee, current_state and top-up columns.
        Schema::create('customer_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name');
            $table->string('receiver_msisdn');
            $table->string('voucher_name');
            $table->unsignedBigInteger('voucher_id');
            $table->string('voucher_type', 16)->default('SINGLE');
            $table->string('voucher_code')->unique();
            $table->decimal('amount', 10, 2);
            $table->decimal('initial_amount', 10, 2)->nullable();
            $table->decimal('topup_total_amount', 10, 2)->default(0);
            $table->unsignedInteger('topup_count')->default(0);
            $table->date('voucher_expiry_date')->nullable();
            $table->timestamp('last_reminder_sent_at')->nullable();
            $table->string('status');
            $table->string('current_state')->nullable();
            $table->string('session_identifier')->nullable();
            $table->string('journey_identifier')->nullable();
            $table->string('sender_msisdn')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_provider')->nullable();
            $table->string('external_txn_id')->nullable();
            $table->string('transaction_status')->nullable();
            $table->string('merchant_msisdn')->nullable();
            $table->string('merchant_name')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('merchant_locked')->nullable();
            $table->string('agent_msisdn')->nullable();
            $table->string('agent_name')->nullable();
            $table->unsignedBigInteger('locked_merchant_id')->nullable();
            $table->string('status_message')->nullable();
            $table->decimal('total_fees', 20, 2)->nullable();
            $table->decimal('commission_fees', 20, 2)->nullable();
            $table->decimal('wallet_collection_fees', 20, 2)->nullable();
            $table->decimal('wallet_payout_fees', 20, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('voucher_redemptions', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_name');
            $table->unsignedBigInteger('voucher_id');
            $table->string('voucher_code')->unique();
            $table->decimal('amount', 10, 2);
            $table->string('merchant_name');
            $table->unsignedBigInteger('merchant_id');
            $table->string('agent_name');
            $table->string('agent_msisdn');
            $table->string('txn_id');
            $table->string('ext_id')->unique()->nullable();
            $table->string('ext_tracking_id')->nullable();
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('voucher_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_name')->nullable();
            $table->unsignedBigInteger('voucher_id')->nullable();
            $table->string('voucher_code')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('merchant_name')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('sender_name')->nullable();
            $table->string('sender_msisdn')->nullable();
            $table->string('txn_id')->nullable();
            $table->string('ext_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
        Schema::create('customer_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('direction')->default('COLLECTION');
            $table->string('status');
            $table->decimal('amount', 15, 2);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('customer_voucher_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_attempt_id')->nullable();
            $table->string('state');
            $table->string('merchant_id')->nullable();
            $table->decimal('aggregate_amount', 14, 2);
            $table->unsignedInteger('voucher_amount')->default(0);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamps();
        });
        Schema::create('bulk_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->timestamps();
        });
        Schema::create('bulk_order_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bulk_order_id');
            $table->string('state');
            $table->unsignedInteger('provider_amount')->nullable();
            $table->unsignedInteger('face_total');
            $table->timestamps();
        });
        Schema::create('customer_voucher_topups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_voucher_id');
            $table->decimal('amount', 10, 2);
            $table->string('status');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('customer_voucher_batch_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_voucher_id')->nullable();
            $table->timestamps();
        });
        Schema::create('bulk_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_voucher_id')->nullable();
            $table->timestamps();
        });
    }
}
