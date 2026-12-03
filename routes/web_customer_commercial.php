<?php

use App\Http\Controllers\Api\Customer\CustomerCatalogueController;
use App\Http\Controllers\Api\Customer\CustomerConfigController;
use App\Http\Controllers\Api\Customer\CustomerDashboardController;
use App\Http\Controllers\Api\Customer\CustomerHeroSlideController;
use App\Http\Controllers\Api\Customer\CustomerNewsletterController;
use App\Http\Controllers\Api\Customer\CustomerNotificationController;
use App\Http\Controllers\Api\Customer\CustomerOfferingController;
use App\Http\Controllers\Api\Customer\CustomerPopularMerchantController;
use App\Http\Controllers\Api\Customer\CorporateProfileController;
use App\Http\Controllers\Api\Customer\BulkOrderController;
use App\Http\Middleware\AuthenticateWebCustomerToken;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Customer\CustomerPurchaseWebController;
use App\Http\Middleware\AuthenticateCustomerPurchaseAccess;

Route::middleware(AuthenticateWebCustomerToken::class)->prefix('v1/customer')->group(function () {
    Route::get('dashboard', [CustomerDashboardController::class, 'show']);
    Route::get('config', [CustomerConfigController::class, 'show']);

    Route::get('categories', [CustomerCatalogueController::class, 'categories']);
    Route::get('categories/{id}/merchants', [CustomerCatalogueController::class, 'merchants'])
        ->whereNumber('id');
    Route::get('merchants', [CustomerCatalogueController::class, 'merchants']);
    Route::get('validities', [CustomerCatalogueController::class, 'validities']);

    Route::get('hero-slides', [CustomerHeroSlideController::class, 'index']);
    Route::get('popular-merchants', [CustomerPopularMerchantController::class, 'index']);
    Route::get('offerings', [CustomerOfferingController::class, 'index']);
    Route::get('offerings/{offering}', [CustomerOfferingController::class, 'show']);

    Route::get('notifications', [CustomerNotificationController::class, 'index']);
    Route::get('notifications/unread-count', [CustomerNotificationController::class, 'unreadCount']);
    Route::get('notifications/sync', [CustomerNotificationController::class, 'sync']);
    Route::get('notifications/{notification}', [CustomerNotificationController::class, 'show']);
    Route::post('notifications/{notification}/read', [CustomerNotificationController::class, 'read']);
    Route::post('notifications/read-all', [CustomerNotificationController::class, 'readAll']);

    Route::post('newsletter/subscribe', [CustomerNewsletterController::class, 'subscribe']);

    Route::get('corporate/profile', [CorporateProfileController::class, 'show']);
    Route::put('corporate/profile', [CorporateProfileController::class, 'update']);
    Route::get('corporate/dashboard', [CorporateProfileController::class, 'dashboard']);
    Route::get('corporate/bulk-template', [CorporateProfileController::class, 'template']);
    Route::get('corporate/merchants', [CorporateProfileController::class, 'merchants']);

    Route::get('bulk-orders', [BulkOrderController::class, 'index']);
    Route::post('bulk-orders', [BulkOrderController::class, 'store']);
    Route::post('bulk-orders/validate', [BulkOrderController::class, 'validateOrder']);
    Route::get('bulk-orders/{bulkOrder}', [BulkOrderController::class, 'show']);
    Route::post('bulk-orders/{bulkOrder}/cancel', [BulkOrderController::class, 'cancel']);
    Route::get('bulk-orders/{bulkOrder}/items', [BulkOrderController::class, 'items']);
});

/*
|--------------------------------------------------------------------------
| Individual Customer Purchase Web Adapter
|--------------------------------------------------------------------------
| These routes are isolated from the existing production eVoucher,
| MoMo, USSD, Android and Bulk Purchase routes.
|--------------------------------------------------------------------------
*/

Route::middleware(AuthenticateCustomerPurchaseAccess::class)
    ->prefix('v1/customer')
    ->group(function () {
        Route::post('purchases/quote', [
            CustomerPurchaseWebController::class,
            'quote',
        ]);

        Route::post('purchases', [
            CustomerPurchaseWebController::class,
            'store',
        ])->middleware('throttle:customer-purchase');

        Route::get('purchases', [
            CustomerPurchaseWebController::class,
            'index',
        ]);

        Route::get('purchases/{id}', [
            CustomerPurchaseWebController::class,
            'show',
        ])->whereNumber('id');

        Route::post('purchases/{id}/cancellation', [
            CustomerPurchaseWebController::class,
            'cancel',
        ])->whereNumber('id');
        Route::post('vouchers/{id}/redemptions', [
            \App\Http\Controllers\Api\Customer\CustomerRedemptionWebController::class,
            'store',
        ])->whereNumber('id')->middleware('throttle:pos-redeem');
    });

/*
|--------------------------------------------------------------------------
| Individual Customer Wallet Web Adapter
|--------------------------------------------------------------------------
| Receiver-owned wallet reads only. Voucher business logic is unchanged.
|--------------------------------------------------------------------------
*/
Route::middleware(\App\Http\Middleware\AuthenticateWebCustomerToken::class)
    ->prefix('v1/customer')
    ->group(function () {
        Route::get('vouchers', [
            \App\Http\Controllers\Api\Customer\CustomerWalletWebController::class,
            'index',
        ]);

        Route::get('vouchers/{id}', [
            \App\Http\Controllers\Api\Customer\CustomerWalletWebController::class,
            'show',
        ])->whereNumber('id');
    });

/*
|--------------------------------------------------------------------------
| Individual Customer Redemption History Web Adapter
|--------------------------------------------------------------------------
| Recipient-owned redemption history reads only.
| Existing redemption creation and settlement routes are unchanged.
|--------------------------------------------------------------------------
*/

Route::middleware(AuthenticateWebCustomerToken::class)
    ->prefix('v1/customer')
    ->group(function () {
        Route::get('redemptions', [
            \App\Http\Controllers\Api\Customer\CustomerRedemptionHistoryController::class,
            'index',
        ]);

        Route::get('redemptions/{id}', [
            \App\Http\Controllers\Api\Customer\CustomerRedemptionHistoryController::class,
            'show',
        ])->whereNumber('id');

        Route::get('vouchers/{voucherId}/redemptions', [
            \App\Http\Controllers\Api\Customer\CustomerRedemptionHistoryController::class,
            'indexForVoucher',
        ])->whereNumber('voucherId');
    });

/*
|--------------------------------------------------------------------------
| Individual Customer Voucher Top-Up Web Adapter
|--------------------------------------------------------------------------
*/

Route::middleware(\App\Http\Middleware\AuthenticateWebCustomerToken::class)
    ->prefix('v1/customer')
    ->group(function () {
        Route::get('vouchers/{voucherId}/topups', [
            \App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class,
            'index',
        ])->whereNumber('voucherId');

        Route::post('vouchers/{voucherId}/topups', [
            \App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class,
            'store',
        ])->whereNumber('voucherId');

        Route::get('vouchers/{voucherId}/topups/{reference}', [
            \App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class,
            'show',
        ])->whereNumber('voucherId');
    });

/*
|--------------------------------------------------------------------------
| Corporate Bulk Order Payment
|--------------------------------------------------------------------------
*/
\Illuminate\Support\Facades\Route::middleware(
    \App\Http\Middleware\AuthenticateWebCustomerToken::class
)->prefix('v1/customer')->group(function () {
    \Illuminate\Support\Facades\Route::get(
        'bulk-orders/{id}/payment',
        [\App\Http\Controllers\Api\Customer\BulkOrderPaymentController::class, 'show']
    )->whereNumber('id');

    \Illuminate\Support\Facades\Route::post(
        'bulk-orders/{id}/payment',
        [\App\Http\Controllers\Api\Customer\BulkOrderPaymentController::class, 'store']
    )->whereNumber('id')->middleware('throttle:10,1');
});
