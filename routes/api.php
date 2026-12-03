<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Api\V1\VoucherController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\VoucherCategoryController;
use App\Http\Controllers\Api\V1\MerchantController;
use App\Http\Controllers\Api\V1\VoucherRedemptionController;
use App\Http\Controllers\Api\V1\CustomerVoucherController;
use App\Http\Controllers\Api\V1\AgentController;
use App\Http\Controllers\Api\V1\MerchantPayoutController;
use App\Http\Controllers\Api\V1\VoucherValidityController;
use App\Models\AppAdvert;
use App\Models\AppEvent;
use App\Http\Controllers\MobileMoneyController;
use App\Http\Controllers\DashboardController;
use App\Models\ReferralMsisdn;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\V1\IntegrationVoucherTopupController;
use App\Http\Controllers\Api\V1\IntegrationVoucherBatchController;

Route::middleware(\App\Http\Middleware\AuthenticateWebCustomerToken::class)
    ->get('/v1/customer/agents/code/{agent_code}', [
        \App\Http\Controllers\Api\V1\CustomerAgentCodeController::class,
        'showByCode',
    ]);


// Customer-authenticated Group Voucher endpoints
Route::middleware(\App\Http\Middleware\AuthenticateWebCustomerToken::class)->group(function () {
    Route::post(
        '/v1/customer/voucher-batches/quote',
        [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherBatchController::class, 'quote']
    );

    Route::post(
        '/v1/customer/voucher-batches/submit',
        [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherBatchController::class, 'submit']
    );

    Route::get(
        '/v1/customer/voucher-batches/{id}',
        [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherBatchController::class, 'show']
    )->whereNumber('id');
});

Route::post('/depositfunds', [MobileMoneyController::class, 'depositMoMoFunds']);
Route::post('/collectfunds', [MobileMoneyController::class, 'collectFunds']);
Route::post('/checktxnstatus', [MobileMoneyController::class, 'checkTransactionStatus']);

Route::post('/referral/referralmsisdn', [DashboardController::class, 'referralMsisdn']);

Route::middleware('throttle:10,1')->group(function () {
    Route::post(
        '/v1/integrations/voucher-topups',
        [IntegrationVoucherTopupController::class, 'store']
    );

    Route::get(
        '/v1/integrations/voucher-topups/{reference}',
        [IntegrationVoucherTopupController::class, 'show']
    );

    // TESTBED_GROUP_VOUCHER_INTEGRATION_ROUTES
    Route::post(
        '/v1/integrations/voucher-batches',
        [IntegrationVoucherBatchController::class, 'store']
    );

    Route::get(
        '/v1/integrations/voucher-batches/{reference}',
        [IntegrationVoucherBatchController::class, 'show']
    )->whereUuid('reference');
});

/**
 * GET ALL GROUPS (basic)
 */
Route::get('/vouchergroups', function () {
    return DB::table('voucher_groups')->get();
});

/**
 * GET ALL GROUPS WITH CATEGORIES
 */
Route::get('/vouchergroups/full', function () {

    $groups = DB::table('voucher_groups')->get();

    foreach ($groups as $group) {

        $group->categories = DB::table('voucher_group_categories')
            ->join(
                'voucher_categories',
                'voucher_categories.id',
                '=',
                'voucher_group_categories.voucher_category_id'
            )
            ->where(
                'voucher_group_categories.voucher_group_id',
                $group->id
            )
            ->select(
                'voucher_categories.id',
                'voucher_categories.category_name'
            )
            ->get();
    }

    return $groups;
});

/**
 * CREATE VOUCHER GROUP (WITH CATEGORY IDS)
 */
Route::post('/vouchergroups', function (Request $request) {

    // 1. create group
    $groupId = DB::table('voucher_groups')->insertGetId([
        'name' => $request->name,
        'amount' => $request->amount,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 2. attach categories (UPDATED LOGIC)
    foreach ($request->voucher_category_ids as $categoryId) {
        DB::table('voucher_group_categories')->insert([
            'voucher_group_id' => $groupId,
            'voucher_category_id' => $categoryId,
            'created_at' => now(),
        ]);
    }

    return response()->json([
        'message' => 'Voucher group created successfully',
        'group_id' => $groupId
    ]);
});


//GET VOUCHERS IN A  GIVEN  GROUP

Route::get('/vouchergroups/{id}/full', function ($id) {

    // 1. Get group
    $group = DB::table('voucher_groups')
        ->where('id', $id)
        ->first();

    if (!$group) {
        return response()->json([
            'message' => 'Group not found'
        ], 404);
    }

    // 2. Get categories in group
    $categories = DB::table('voucher_group_categories')
        ->join(
            'voucher_categories',
            'voucher_categories.id',
            '=',
            'voucher_group_categories.voucher_category_id'
        )
        ->where('voucher_group_categories.voucher_group_id', $id)
        ->select(
            'voucher_categories.id',
            'voucher_categories.category_name'
        )
        ->get();

    // 3. Attach vouchers + merchants to each category
    foreach ($categories as $category) {

        // vouchers under category
        $vouchers = DB::table('vouchers')
            ->where('category_id', $category->id)
            ->select(
                'id',
                'amount',
                'voucher_code',
                'merchant_id'
            )
            ->get();

        // attach merchant per voucher
        foreach ($vouchers as $voucher) {

            $voucher->merchant = DB::table('merchants')
                ->where('id', $voucher->merchant_id)
                ->select(
                    'id',
                    'name',
                    'logo',
                    'category_id'
                )
                ->first();
        }

        $category->vouchers = $vouchers;
    }

    // 4. Attach categories to group
    $group->categories = $categories;

    return response()->json($group);
});


Route::get('/adverts', function () {
    return AppAdvert::where('is_active', true)->get()->map(function ($advert) {
        return [
            'id' => $advert->id,
            'title' => $advert->title,
            'description' => $advert->description,
            'image_path' => asset($advert->image_path), // Returns https://admin.mambopay.net/assets/adverts/...
            'link' => $advert->link,
            'metadata' => $advert->metadata,
        ];
    });
});


Route::get('/events', function () {
    return AppEvent::where('is_active', true)->get()->map(function ($event) {
        return [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'image_path' => asset($event->image_path),
            'link' => $event->link,
            'metadata' => $event->metadata,
        ];
    });
});

//master route
Route::middleware('optionalAuth')->post('v1/ussd/mtn/getdynamicarguments', [CustomerVoucherController::class, 'getDynamicArguments']);
//master route2
Route::middleware('optionalAuth')->post('v1/ussd/mtn/getdynamicoptions', [CustomerVoucherController::class, 'getDynamicOptions']);

Route::middleware('optionalAuth')->post('v1/app/mtn/qrpay', [CustomerVoucherController::class, 'qrPay']);

/*
// Public endpoint to check if a phone number exists, with optional auth middleware
Route::middleware('optionalAuth')->post('v1/customer/check-number', [CustomerVoucherController::class, 'checkNumber']);
Route::middleware('optionalAuth')->post('v1/customer/register-number', [CustomerVoucherController::class, 'registerNumber']);
Route::middleware('optionalAuth')->post('v1/customer/create-voucher-txn-summary', [CustomerVoucherController::class, 'createVoucherTxnSummary']);
Route::middleware('optionalAuth')->post('v1/customer/create-voucher', [CustomerVoucherController::class, 'createVoucher']);
Route::middleware('optionalAuth')->post('v1/customer/get-customer-voucher-by-id', [CustomerVoucherController::class, 'getVoucherByID']);
Route::middleware('optionalAuth')->post('v1/customer/get-customer-voucher-by-code', [CustomerVoucherController::class, 'getVoucherByCode']);
Route::middleware('optionalAuth')->post('v1/customer/redeem-voucher', [CustomerVoucherController::class, 'redeemVoucher']);
*/

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::group(['prefix' => 'v1', 'namespace' => 'App\Http\Controllers\Api\V1'], function() {
        Route::apiResource('voucher', VoucherController::class);
                Route::middleware(['auth:sanctum', 'sanctum.active', 'sanctum.admin'])->group(function () {
            Route::get('customer/{customer}/corporate-profile', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'show']);
            Route::put('customer/{customer}/corporate-profile', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'update']);
        });

        Route::get('customer/corporate', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'index']);
        Route::post('customer/corporate', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'store']);
        Route::get('customer/corporate/{customer}', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'show']);
        Route::put('customer/corporate/{customer}', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'update']);
        Route::patch('customer/corporate/{customer}', [\App\Http\Controllers\Api\V1\AdminCorporateCustomerController::class, 'update']);
Route::apiResource('customer', CustomerController::class);
        Route::apiResource('voucher-category', VoucherCategoryController::class);
        Route::apiResource('voucher-validity', VoucherValidityController::class)            ->only(['index', 'show', 'store', 'update']);
        Route::apiResource('merchant', MerchantController::class);
    Route::get('merchant-outlet', [\App\Http\Controllers\Api\V1\MerchantOutletController::class, 'index']);
        Route::get('merchant-outlet/{id}', [\App\Http\Controllers\Api\V1\MerchantOutletController::class, 'show']);
        Route::post('merchant/{id}/logo', [MerchantController::class, 'uploadLogo']);
        Route::apiResource('voucher-redemption', VoucherRedemptionController::class);
        Route::apiResource('customer-voucher', CustomerVoucherController::class);
        Route::apiResource('agent', AgentController::class);
        Route::apiResource('merchant-payouts', MerchantPayoutController::class);

        // Add new route for searching vouchers by msisdn
        Route::get('customer_vouchers/search/{msisdn}', [CustomerVoucherController::class, 'searchByMsisdn']);

        // Custom routes
        Route::get('customer-vouchers/id/{id}', [CustomerVoucherController::class, 'getCustomerVoucherById']);
        Route::get('customer-vouchers/code/{voucher_code}', [CustomerVoucherController::class, 'getCustomerVoucherByCode']);
    });
});
