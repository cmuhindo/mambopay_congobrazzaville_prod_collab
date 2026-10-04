<?php

use App\Http\Controllers\Api\WebAdmin\WebAdminEvoucherReportingController;
use Illuminate\Support\Facades\Route;

/*
| Stage 36.1 Web Admin eVoucher reporting (read-only).
|
| Loaded by WebAdminReportingServiceProvider under the `api` middleware group
| and `api` prefix. Capability checks happen in the controller.
*/

Route::middleware(['auth:sanctum', 'throttle:web-admin-reporting'])->prefix('v1/admin/evoucher')->group(function () {
    Route::get('dashboard', [WebAdminEvoucherReportingController::class, 'dashboard']);
    Route::get('activity', [WebAdminEvoucherReportingController::class, 'activity']);
});
