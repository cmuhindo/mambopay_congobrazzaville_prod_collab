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
        Schema::create('customer_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('owner_msisdn', 32)->index();
            $table->unsignedBigInteger('bill_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->unsignedBigInteger('schedule_id')->nullable()->index();

            $table->uuid('attempt_reference')->unique();
            $table->string('idempotency_key', 120)->unique();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 8)->default('XAF');
            $table->string('direction', 16)->default('OUT');
            $table->string('momo_provider', 32)->nullable();
            $table->string('status', 20)->default('CREATED')->index();
            $table->unsignedSmallInteger('poll_count')->default(0);
            $table->string('provider_transaction_id', 160)->nullable()->index();
            $table->text('failure_reason')->nullable();
            $table->json('provider_response')->nullable();
            $table->dateTime('requested_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['owner_msisdn', 'status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_payment_attempts');
    }
};
