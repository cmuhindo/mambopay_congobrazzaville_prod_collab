<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_voucher_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('customer_payment_attempts')->nullOnDelete();
            $table->string('idempotency_key', 36)->unique();
            $table->string('payload_hash', 64);
            $table->string('quote_token_hash', 64)->nullable();
            $table->timestamp('quote_expires_at')->nullable();
            $table->string('state', 24)->default('quoted');
            $table->string('payer_provider', 16);
            $table->string('payer_msisdn', 12);
            $table->unsignedInteger('voucher_amount');
            $table->unsignedBigInteger('voucher_validity_id');
            $table->string('voucher_type', 16);
            $table->string('merchant_id', 64)->nullable();
            $table->text('custom_message')->nullable();
            $table->json('categories');
            $table->unsignedInteger('recipient_count');
            $table->decimal('per_voucher_total', 12, 2);
            $table->decimal('aggregate_amount', 14, 2);
            $table->string('provider_reference', 64)->unique();
            $table->timestamps();
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('customer_voucher_batch_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('customer_voucher_batches')->cascadeOnDelete();
            $table->string('recipient_msisdn', 12);
            $table->string('state', 24)->default('pending');
            $table->unsignedBigInteger('customer_voucher_id')->nullable()->unique();
            $table->timestamps();
            $table->unique(['batch_id', 'recipient_msisdn']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_voucher_batch_items');
        Schema::dropIfExists('customer_voucher_batches');
    }
};
