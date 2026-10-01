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
        Schema::create('customer_payment_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('owner_msisdn', 32)->index();
            $table->unsignedBigInteger('bill_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->string('schedule_type', 16); // BILL or INVOICE
            $table->string('payment_mode', 16)->default('PROMPT');
            $table->string('reminder_mode', 32)->default('beforeAndOnDueDate');
            $table->dateTime('scheduled_for')->nullable();
            $table->dateTime('next_run_at')->index();
            $table->string('timezone', 64)->default('Africa/Brazzaville');
            $table->string('status', 16)->default('ACTIVE')->index();
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->dateTime('last_run_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['bill_id', 'invoice_id']);
            $table->index(['status', 'next_run_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_payment_schedules');
    }
};
