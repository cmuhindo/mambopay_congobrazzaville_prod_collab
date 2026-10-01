<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            //
            $table->decimal('total_fees', 20, 2)->nullable();
            $table->decimal('commission_fees', 20, 2)->nullable();
            $table->decimal('wallet_collection_fees', 20, 2)->nullable();
            $table->decimal('wallet_payout_fees', 20, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            //
            $table->dropColumn(['total_fees', 'commission_fees', 'wallet_collection_fees', 'wallet_payout_fees']);
        });
    }
};
