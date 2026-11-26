<?php

use App\Http\Controllers\Api\WebCustomer\WebCustomerAuthController;
use App\Http\Middleware\AuthenticateWebCustomerToken;
use Illuminate\Support\Facades\Route;

/*
| Stage 34 Web customer authentication.
|
| Loaded by WebCustomerAuthServiceProvider under the `api` middleware group and
| `api` prefix. Protected routes use AuthenticateWebCustomerToken, which only
| accepts WebCustomerCredential tokens; staff and other tokens are rejected.
*/

Route::prefix('v1/customer/auth')->group(function () {
    Route::post('login', [WebCustomerAuthController::class, 'login'])
        ->middleware('throttle:web-customer-login');

    Route::post('enroll/request', [WebCustomerAuthController::class, 'requestEnrollment'])
        ->middleware('throttle:web-customer-otp');
    Route::post('enroll/verify', [WebCustomerAuthController::class, 'verifyEnrollment'])
        ->middleware('throttle:web-customer-otp-verify');
    Route::post('enroll/complete', [WebCustomerAuthController::class, 'completeEnrollment'])
        ->middleware('throttle:web-customer-otp-verify');

    Route::post('pin/forgot/request', [WebCustomerAuthController::class, 'requestPinReset'])
        ->middleware('throttle:web-customer-otp');
    // Backward-compatible reset endpoint used by the Flutter Web client.
    Route::post('pin/forgot/reset', [WebCustomerAuthController::class, 'resetPin'])
        ->middleware('throttle:web-customer-otp-verify');

    // Preserve the existing reset endpoint for existing clients.
    Route::post('pin/reset', [WebCustomerAuthController::class, 'resetPin'])
        ->middleware('throttle:web-customer-otp-verify');

    Route::middleware(AuthenticateWebCustomerToken::class)->group(function () {
        Route::get('me', [WebCustomerAuthController::class, 'me']);
        Route::put('profile', [WebCustomerAuthController::class, 'updateProfile']);
        Route::post('logout', [WebCustomerAuthController::class, 'logout']);
        Route::post('pin/change', [WebCustomerAuthController::class, 'changePin'])
            ->middleware('throttle:web-customer-pin-change');
    });
});

/*
 * Additive web-customer voucher top-up API.
 * Uses the existing web-customer bearer-token authentication.
 */
Route::prefix('v1/customer')
    ->middleware(AuthenticateWebCustomerToken::class)
    ->group(function () {
        Route::get(
            'vouchers/{voucherId}/topups',
            [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class, 'index']
        );

        Route::post(
            'vouchers/{voucherId}/topups',
            [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class, 'store']
        )->middleware('throttle:60,1');

        Route::get(
            'vouchers/{voucherId}/topups/{reference}',
            [\App\Http\Controllers\Api\WebCustomer\CustomerVoucherTopupController::class, 'show']
        );
    });
