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
        Schema::create('customer_bills', function (Blueprint $table) {
            $table->id();

            // Keep these nullable if the legacy customer table cannot be referenced safely.
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('owner_msisdn', 32)->index();

            $table->string('biller_name', 160);
            $table->string('bill_category', 40)->default('other')->index();
            $table->string('account_reference', 120)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 8)->default('XAF');

            $table->dateTime('due_date');
            $table->string('recurrence_frequency', 24)->default('monthly');
            $table->unsignedSmallInteger('recurrence_interval')->default(1);
            $table->dateTime('next_due_date')->nullable()->index();

            // PROMPT means notify the customer; AUTOMATIC means initiate payment server-side.
            $table->string('payment_mode', 16)->default('PROMPT')->index();
            $table->string('reminder_mode', 32)->default('beforeAndOnDueDate');
            $table->dateTime('scheduled_payment_at')->nullable()->index();
            $table->string('timezone', 64)->default('Africa/Brazzaville');
            $table->string('momo_provider', 32)->nullable();

            $table->string('status', 24)->default('UPCOMING')->index();
            $table->dateTime('last_paid_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['owner_msisdn', 'is_active', 'next_due_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_bills');
    }
};
