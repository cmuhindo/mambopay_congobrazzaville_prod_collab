<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_voucher_batch_sms_notifications')) {
            return;
        }

        Schema::create('customer_voucher_batch_sms_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('customer_voucher_batches', 'id', 'group_voucher_sms_batch_fk');
            $table->foreignId('customer_voucher_id')->nullable()->constrained('customer_vouchers', 'id', 'group_voucher_sms_voucher_fk');
            $table->string('notification_key', 100)->unique('group_voucher_sms_notification_key_unique');
            $table->string('recipient_type', 16);
            $table->string('recipient_msisdn', 32);
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('provider_message_id', 100)->nullable();
            $table->timestamp('provider_accepted_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'status'], 'group_voucher_sms_batch_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_voucher_batch_sms_notifications');
    }
};
