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
            $table->string('create_voucher_sender_sms')->nullable()->after('wallet_payout_fees');
            $table->string('create_voucher_receiver_sms')->nullable()->after('create_voucher_sender_sms');
            $table->string('voucher_expiry_refund_sms')->nullable()->after('create_voucher_receiver_sms');
            $table->string('voucher_expiry_reminder_sms')->nullable()->after('voucher_expiry_refund_sms');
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
                'create_voucher_sender_sms', 
                'create_voucher_receiver_sms', 
                'voucher_expiry_refund_sms', 
                'voucher_expiry_reminder_sms'
            ]);
        });
    }
};
