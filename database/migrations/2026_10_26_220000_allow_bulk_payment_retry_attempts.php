<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_order_payments')) {
            return;
        }

        Schema::table('bulk_order_payments', function (Blueprint $table) {
            $table->dropUnique('bulk_order_payments_order_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bulk_order_payments')) {
            return;
        }

        $duplicates = DB::table('bulk_order_payments')->select('bulk_order_id')
            ->groupBy('bulk_order_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new \RuntimeException(
                'Cannot restore uniqueness while retry attempts exist; reconcile/archive extra attempts first.'
            );
        }

        Schema::table('bulk_order_payments', function (Blueprint $table) {
            $table->unique('bulk_order_id', 'bulk_order_payments_order_unique');
        });
    }
};
