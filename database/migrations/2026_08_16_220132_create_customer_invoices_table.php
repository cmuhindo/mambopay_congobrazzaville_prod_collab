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
        Schema::create('customer_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();

            $table->unsignedBigInteger('creator_customer_id')->nullable()->index();
            $table->string('creator_msisdn', 32)->index();
            $table->unsignedBigInteger('issuer_customer_id')->nullable()->index();
            $table->string('issuer_msisdn', 32)->index();
            $table->unsignedBigInteger('payer_customer_id')->nullable()->index();
            $table->string('payer_msisdn', 32)->index();
            $table->string('counterparty_name', 160);

            $table->decimal('amount', 15, 2);
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->string('currency', 8)->default('XAF');
            $table->dateTime('issued_at');
            $table->dateTime('due_date');
            $table->string('recurrence_frequency', 24)->default('oneOff');
            $table->unsignedSmallInteger('recurrence_interval')->default(1);
            $table->dateTime('next_due_date')->nullable()->index();

            $table->string('payment_mode', 16)->default('PROMPT');
            $table->string('reminder_mode', 32)->default('beforeAndOnDueDate');
            $table->dateTime('scheduled_payment_at')->nullable()->index();
            $table->string('timezone', 64)->default('Africa/Brazzaville');
            $table->string('status', 24)->default('SENT')->index();
            $table->text('description')->nullable();
            $table->string('share_token', 80)->nullable()->unique();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('canceled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['issuer_msisdn', 'status', 'due_date']);
            $table->index(['payer_msisdn', 'status', 'due_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_invoices');
    }
};
