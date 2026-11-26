<?php

use App\Http\Controllers\Api\WebAdmin\AdminRoleController;
use App\Http\Controllers\Api\WebAdmin\AdminSettingsController;
use App\Http\Controllers\Api\WebAdmin\AdminUserController;
use Illuminate\Support\Facades\Route;

// Loaded only by WebAdminAuthServiceProvider after its full collision check.
Route::middleware(['auth:sanctum', 'sanctum.active', 'sanctum.admin'])->group(function (): void {
    Route::get('v1/users', [AdminUserController::class, 'index']);
    Route::get('v1/users/{id}', [AdminUserController::class, 'show'])->whereNumber('id');
    Route::post('v1/users', [AdminUserController::class, 'store']);
    Route::put('v1/users/{id}', [AdminUserController::class, 'update'])->whereNumber('id');
    Route::put('v1/users/{id}/status', [AdminUserController::class, 'updateStatus'])->whereNumber('id');
    Route::post('v1/users/{id}/password/reset', [AdminUserController::class, 'resetPassword'])->whereNumber('id');

    Route::get('v1/roles/catalog', [AdminRoleController::class, 'catalog']);
    Route::get('v1/roles', [AdminRoleController::class, 'index']);
    Route::post('v1/roles', [AdminRoleController::class, 'store']);
    Route::get('v1/roles/{id}', [AdminRoleController::class, 'show'])->whereNumber('id');
    Route::put('v1/roles/{id}', [AdminRoleController::class, 'update'])->whereNumber('id');
    Route::put('v1/roles/{id}/capabilities', [AdminRoleController::class, 'updateCapabilities'])->whereNumber('id');
    Route::delete('v1/roles/{id}', [AdminRoleController::class, 'destroy'])->whereNumber('id');

    Route::get('v1/settings', [AdminSettingsController::class, 'show']);
    Route::put('v1/settings', [AdminSettingsController::class, 'update']);
});
