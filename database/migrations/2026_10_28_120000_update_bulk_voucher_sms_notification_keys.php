<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bulk_voucher_sms_notifications', function (Blueprint $table) {
            $table->foreignId('sender_order_key')
                ->nullable()
                ->unique('bulk_voucher_sms_sender_order_unique')
                ->after('bulk_order_id');

            $table->foreignId('receiver_item_key')
                ->nullable()
                ->unique('bulk_voucher_sms_receiver_item_unique')
                ->after('sender_order_key');

            $table->string('provider_message_id', 100)
                ->nullable()
                ->after('provider_accepted_at');

            $table->unsignedBigInteger('bulk_order_item_id')
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        Schema::table('bulk_voucher_sms_notifications', function (Blueprint $table) {
            $table->dropUnique('bulk_voucher_sms_sender_order_unique');
            $table->dropUnique('bulk_voucher_sms_receiver_item_unique');
            $table->dropColumn([
                'sender_order_key',
                'receiver_item_key',
                'provider_message_id',
            ]);

            // Keep bulk_order_item_id nullable on rollback. Restoring NOT NULL
            // would fail if sender notifications already exist.
        });
    }
};
