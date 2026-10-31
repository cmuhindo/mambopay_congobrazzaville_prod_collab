<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_voucher_sms_notifications')) {
            return;
        }

        Schema::create('bulk_voucher_sms_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_order_id')->constrained('bulk_orders');
            $table->foreignId('bulk_order_item_id')->constrained('bulk_order_items');
            $table->foreignId('customer_voucher_id')->constrained('customer_vouchers');
            $table->string('recipient_type', 16);
            $table->string('recipient_msisdn', 32);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('provider_accepted_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['bulk_order_item_id', 'recipient_type'],
                'bulk_voucher_sms_item_recipient_unique'
            );
            $table->index(
                ['bulk_order_id', 'status'],
                'bulk_voucher_sms_order_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_voucher_sms_notifications');
    }
};