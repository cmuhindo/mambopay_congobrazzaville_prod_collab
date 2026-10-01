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
        Schema::table('agent_payouts', function (Blueprint $table) {
            //
            $table->decimal('transaction_fees', 15, 2)->default(0)->after('amount');
            $table->decimal('total_payout_amount', 15, 2)->default(0)->after('transaction_fees');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agent_payouts', function (Blueprint $table) {
            //
            $table->dropColumn(['transaction_fees', 'total_payout_amount']);
        });
    }
};
