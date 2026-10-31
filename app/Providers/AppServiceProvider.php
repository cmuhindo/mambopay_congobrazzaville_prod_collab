<?php

namespace App\Providers;

use App\Contracts\VoucherMessageTranslator;
use App\Services\Translation\NullVoucherMessageTranslator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Services\Bulk\BulkCollectionPort::class,
            \App\Services\Bulk\MtnBulkCollectionPort::class
        );
        Schema::defaultStringLength(191);

        $this->app->singleton(SmsService::class, function ($app) {
            return new SmsService();
        });

        $this->app->singleton(
            VoucherMessageTranslator::class,
            fn () => new NullVoucherMessageTranslator()
        );
        
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrap();
    }
}
