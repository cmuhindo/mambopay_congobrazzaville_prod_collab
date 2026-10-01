<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_voucher_topups', function (Blueprint $table) {
            $table->unsignedInteger('airtel_poll_count')
                ->default(0)
                ->after('external_txn_id');
        });
    }

    public function down(): void
    {
        Schema::table('customer_voucher_topups', function (Blueprint $table) {
            $table->dropColumn('airtel_poll_count');
        });
    }
};
