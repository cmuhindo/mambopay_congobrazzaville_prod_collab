<?php

use App\Http\Controllers\Api\WebAdmin\WebAdminAuthController;
use Illuminate\Support\Facades\Route;

/*
| Stage 36 Web Admin API authentication.
|
| Loaded by WebAdminAuthServiceProvider under the `api` middleware group and
| `api` prefix. GET /api/user is not declared here; the existing auth:sanctum
| route is reused.
*/

Route::post('v1/auth/login', [WebAdminAuthController::class, 'login'])
    ->middleware('throttle:web-admin-login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('logout', [WebAdminAuthController::class, 'logout']);
    Route::get('v1/me/capabilities', [WebAdminAuthController::class, 'capabilities']);
});
