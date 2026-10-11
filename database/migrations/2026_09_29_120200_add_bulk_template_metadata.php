<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional template metadata on an existing non-financial bulk order.
 *
 * custom_fields cannot replace the system columns. template_version_id is
 * not a foreign key so a historical order remains readable if a version row
 * is later removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_orders') && ! Schema::hasColumn('bulk_orders', 'template_version_id')) {
            Schema::table('bulk_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('template_version_id')->nullable();
            });
        }

        if (Schema::hasTable('bulk_order_items') && ! Schema::hasColumn('bulk_order_items', 'custom_fields')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->json('custom_fields')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bulk_order_items') && Schema::hasColumn('bulk_order_items', 'custom_fields')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->dropColumn('custom_fields');
            });
        }

        if (Schema::hasTable('bulk_orders') && Schema::hasColumn('bulk_orders', 'template_version_id')) {
            Schema::table('bulk_orders', function (Blueprint $table) {
                $table->dropColumn('template_version_id');
            });
        }
    }
};
