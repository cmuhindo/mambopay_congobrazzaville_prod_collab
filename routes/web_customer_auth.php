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
