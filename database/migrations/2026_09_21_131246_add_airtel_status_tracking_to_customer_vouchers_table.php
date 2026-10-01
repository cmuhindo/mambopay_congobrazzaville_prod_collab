<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->string('airtel_transaction_id', 80)
                ->nullable()
                ->after('external_txn_id');

            $table->dateTime('airtel_initiated_at')
                ->nullable()
                ->after('airtel_transaction_id');

            $table->dateTime('airtel_deadline_at')
                ->nullable()
                ->after('airtel_initiated_at');

            $table->dateTime('airtel_last_checked_at')
                ->nullable()
                ->after('airtel_deadline_at');

            // Add this only if it does not already exist.
            $table->unsignedInteger('airtel_poll_count')
                ->default(0)
                ->after('airtel_last_checked_at');

            $table->string('airtel_status_code', 32)
                ->nullable()
                ->after('airtel_poll_count');

            $table->text('airtel_status_message')
                ->nullable()
                ->after('airtel_status_code');
        });
    }

    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->dropColumn([
                'airtel_transaction_id',
                'airtel_initiated_at',
                'airtel_deadline_at',
                'airtel_last_checked_at',
                'airtel_poll_count',
                'airtel_status_code',
                'airtel_status_message',
            ]);
        });
    }
};