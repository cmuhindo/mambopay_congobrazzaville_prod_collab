<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order-level category for Option A bulk purchase.
 *
 * Existing orders stay nullable. Conflicting historical item categories
 * are not backfilled. Do not run this on staging from this task.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_orders') || Schema::hasColumn('bulk_orders', 'category_id')) {
            return;
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('category_id')->nullable()->after('merchant_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bulk_orders') || ! Schema::hasColumn('bulk_orders', 'category_id')) {
            return;
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            $table->dropColumn('category_id');
        });
    }
};
