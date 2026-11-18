<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            if (!Schema::hasColumn('customer_vouchers', 'airtel_transaction_id')) {
                $table->string('airtel_transaction_id', 80)->nullable();
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_initiated_at')) {
                $table->dateTime('airtel_initiated_at')->nullable();
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_deadline_at')) {
                $table->dateTime('airtel_deadline_at')->nullable();
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_last_checked_at')) {
                $table->dateTime('airtel_last_checked_at')->nullable();
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_poll_count')) {
                $table->unsignedInteger('airtel_poll_count')->default(0);
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_status_code')) {
                $table->string('airtel_status_code', 32)->nullable();
            }

            if (!Schema::hasColumn('customer_vouchers', 'airtel_status_message')) {
                $table->text('airtel_status_message')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Intentionally non-destructive.
        // Airtel tracking columns may pre-exist this migration on environments
        // where they were added manually or used by deployed application code.
    }
};
