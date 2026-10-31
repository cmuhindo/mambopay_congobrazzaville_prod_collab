<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_order_items')) {
            throw new RuntimeException('bulk_order_items table is missing.');
        }

        if (! Schema::hasColumn('bulk_order_items', 'merchant_scope')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->string('merchant_scope', 16)->nullable()->after('bulk_order_id');
            });
        }

        if (! Schema::hasColumn('bulk_order_items', 'merchant_code')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->string('merchant_code', 120)->nullable()->after('merchant_scope');
            });
        }

        if (! Schema::hasColumn('bulk_order_items', 'merchant_id')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->foreignId('merchant_id')
                    ->nullable()
                    ->after('merchant_code')
                    ->constrained('merchants')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('bulk_order_items')) {
            return;
        }

        if (Schema::hasColumn('bulk_order_items', 'merchant_id')) {
            Schema::table('bulk_order_items', function (Blueprint $table) {
                $table->dropForeign(['merchant_id']);
                $table->dropColumn('merchant_id');
            });
        }

        foreach (['merchant_code', 'merchant_scope'] as $column) {
            if (Schema::hasColumn('bulk_order_items', $column)) {
                Schema::table('bulk_order_items', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
