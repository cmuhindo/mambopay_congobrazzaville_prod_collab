<?php

use App\Http\Controllers\Api\V1\AdminBulkTemplateController;
use Illuminate\Support\Facades\Route;

/*
 * Admin bulk-template configuration only.
 *
 * Loaded by AdminBulkTemplateServiceProvider. This file must not register
 * customer purchase, corporate onboarding, voucher, Mobile Money, redemption,
 * or USSD routes. POST /api/v1/customer/corporate stays on the staging
 * routes file.
 */

Route::middleware(['auth:sanctum', 'sanctum.active', 'sanctum.admin'])
    ->prefix('v1')
    ->group(function () {
        Route::get('bulk-template', [AdminBulkTemplateController::class, 'show']);
        Route::post('bulk-template/fields', [AdminBulkTemplateController::class, 'store']);
        Route::put('bulk-template/fields/{field}', [AdminBulkTemplateController::class, 'update'])
            ->whereNumber('field');
        Route::put('bulk-template/order', [AdminBulkTemplateController::class, 'reorder']);
    });
