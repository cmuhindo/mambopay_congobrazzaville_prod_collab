<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_voucher_topups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_voucher_id')
                ->constrained('customer_vouchers')
                ->cascadeOnDelete();
            $table->uuid('topup_reference')->unique();
            $table->decimal('amount', 10, 2);
            $table->decimal('previous_amount', 10, 2)->nullable();
            $table->decimal('new_amount', 10, 2)->nullable();
            $table->char('currency', 3)->default('XAF');
            $table->string('status', 32)->default('PENDING');
            $table->string('payment_method')->nullable();
            $table->string('payment_provider')->nullable();
            $table->string('payer_msisdn')->nullable();
            $table->string('external_txn_id')->nullable()->unique();
            $table->text('failure_reason')->nullable();
            $table->string('session_identifier')->nullable();
            $table->string('journey_identifier')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['customer_voucher_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_voucher_topups');
    }
};