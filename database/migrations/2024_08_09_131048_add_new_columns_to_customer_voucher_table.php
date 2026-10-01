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
            $table->string('sender_msisdn')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_provider')->nullable();
            $table->string('external_txn_id')->nullable();
            $table->string('transaction_status')->nullable();
            $table->string('merchant_msisdn')->nullable();
            $table->string('merchant_name')->nullable();
            $table->string('agent_msisdn')->nullable();
            $table->string('agent_name')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            //
            $table->dropColumn([
            'sender_msisdn',
            'payment_method',
            'payment_provider',
            'external_txn_id',
            'transaction_status',
            'merchant_msisdn',
            'merchant_name',
            'agent_msisdn',
            'agent_name',
        ]);
        });
    }
};
