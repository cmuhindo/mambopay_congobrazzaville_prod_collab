<?php

use App\Http\Controllers\Api\V1\AdminCustomerOfferingController;
use App\Http\Controllers\Api\V1\AdminHeroSlideController;
use App\Http\Controllers\Api\V1\AdminNewsletterController;
use App\Http\Controllers\Api\V1\AdminPopularMerchantController;
use App\Http\Controllers\Api\V1\AdminCustomerPinResetController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->prefix('v1/admin')->group(function () {

    // Customer Offerings
    Route::get('customer-offerings', [AdminCustomerOfferingController::class, 'index']);
    Route::post('customer-offerings', [AdminCustomerOfferingController::class, 'store']);
    Route::get('customer-offerings/{id}', [AdminCustomerOfferingController::class, 'show']);
    Route::put('customer-offerings/{id}', [AdminCustomerOfferingController::class, 'update']);
    Route::patch('customer-offerings/{id}', [AdminCustomerOfferingController::class, 'update']);
    Route::post('customer-offerings/{id}', [AdminCustomerOfferingController::class, 'update']);
    Route::delete('customer-offerings/{id}', [AdminCustomerOfferingController::class, 'destroy']);

    // Hero Slides
    Route::get('hero-slides', [AdminHeroSlideController::class, 'index']);
    Route::post('hero-slides', [AdminHeroSlideController::class, 'store']);
    Route::post('hero-slides/reorder', [AdminHeroSlideController::class, 'reorder']);
    Route::get('hero-slides/settings', [AdminHeroSlideController::class, 'showSettings']);
    Route::put('hero-slides/settings', [AdminHeroSlideController::class, 'updateSettings']);
    Route::get('hero-slides/{id}', [AdminHeroSlideController::class, 'show']);
    Route::put('hero-slides/{id}', [AdminHeroSlideController::class, 'update']);
    Route::patch('hero-slides/{id}', [AdminHeroSlideController::class, 'update']);
    Route::post('hero-slides/{id}', [AdminHeroSlideController::class, 'update']);
    Route::delete('hero-slides/{id}', [AdminHeroSlideController::class, 'destroy']);

    // Popular Merchants
    Route::get('popular-merchants', [AdminPopularMerchantController::class, 'index']);
    Route::post('popular-merchants', [AdminPopularMerchantController::class, 'store']);
    Route::post('popular-merchants/reorder', [AdminPopularMerchantController::class, 'reorder']);
    Route::get('popular-merchants/{id}', [AdminPopularMerchantController::class, 'show']);
    Route::put('popular-merchants/{id}', [AdminPopularMerchantController::class, 'update']);
    Route::patch('popular-merchants/{id}', [AdminPopularMerchantController::class, 'update']);
    Route::delete('popular-merchants/{id}', [AdminPopularMerchantController::class, 'destroy']);

    // Newsletter management only.
    // SEND and TEST are intentionally not exposed.
    Route::get('newsletter/campaigns', [AdminNewsletterController::class, 'campaigns']);
    Route::post('newsletter/campaigns', [AdminNewsletterController::class, 'storeCampaign']);
    Route::get('newsletter/campaigns/{id}', [AdminNewsletterController::class, 'showCampaign']);
    Route::put('newsletter/campaigns/{id}', [AdminNewsletterController::class, 'updateCampaign']);
    Route::delete('newsletter/campaigns/{id}', [AdminNewsletterController::class, 'destroyCampaign']);
    Route::post('newsletter/campaigns/{id}/cancel', [AdminNewsletterController::class, 'cancelCampaign']);
    Route::get('newsletter/campaigns/{id}/preview', [AdminNewsletterController::class, 'previewCampaign']);

    Route::get('newsletter/subscribers', [AdminNewsletterController::class, 'subscribers']);
    Route::get('newsletter/subscribers/{id}', [AdminNewsletterController::class, 'showSubscriber']);
    Route::post('newsletter/subscribers/{id}/resubscribe', [AdminNewsletterController::class, 'resubscribe']);
    Route::post('newsletter/subscribers/{id}/unsubscribe', [AdminNewsletterController::class, 'unsubscribe']);

    Route::get('newsletter/summary', [AdminNewsletterController::class, 'summary']);

    Route::post('customer/{customer}/pin/reset', [AdminCustomerPinResetController::class, 'reset'])
        ->whereNumber('customer')
        ->middleware(['sanctum.active', 'sanctum.admin', 'throttle:5,1']);
});
