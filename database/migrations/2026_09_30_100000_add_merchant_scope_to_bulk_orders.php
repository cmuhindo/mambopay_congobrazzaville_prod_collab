<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order-level merchant scope for a non-financial bulk submission.
 *
 * Existing rows stay All Merchants with no merchant id. This does not assign
 * a merchant to history and does not store a payment or a voucher.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_orders') || Schema::hasColumn('bulk_orders', 'merchant_scope')) {
            return;
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            $table->string('merchant_scope', 16)->default('ALL');
            $table->foreignId('merchant_id')->nullable()->constrained('merchants');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE bulk_orders ADD CONSTRAINT bulk_orders_merchant_scope_check CHECK ((merchant_scope = 'ALL' AND merchant_id IS NULL) OR (merchant_scope = 'SPECIFIC' AND merchant_id IS NOT NULL))"
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('bulk_orders') || ! Schema::hasColumn('bulk_orders', 'merchant_scope')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE bulk_orders DROP CHECK bulk_orders_merchant_scope_check');
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merchant_id');
            $table->dropColumn('merchant_scope');
        });
    }
};
