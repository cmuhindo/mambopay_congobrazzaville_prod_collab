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
            $table->unsignedBigInteger('locked_merchant_id')->nullable()->after('agent_name'); // Adjust 'after' as needed
            $table->string('merchant_locked')->nullable()->after('merchant_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            //
            $table->dropColumn(['locked_merchant_id', 'merchant_locked']);
        });
    }
};
