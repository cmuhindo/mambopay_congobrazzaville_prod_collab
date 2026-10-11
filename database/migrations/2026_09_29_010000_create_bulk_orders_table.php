<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Non-financial corporate bulk submission.
 *
 * Counts are derived from bulk_order_items. This table does not store a
 * payment, a voucher code, or a Mobile Money reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_orders')) {
            return;
        }

        Schema::create('bulk_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('client_reference', 120)->nullable();
            $table->string('idempotency_key', 128);
            $table->char('request_hash', 64);
            $table->string('orchestration_state', 32);
            $table->timestamps();

            $table->unique(['customer_id', 'idempotency_key'], 'bulk_orders_customer_idempotency_unique');
            $table->index('customer_id');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE bulk_orders ADD CONSTRAINT bulk_orders_orchestration_state_check CHECK (orchestration_state IN ('draft', 'submitted', 'processing', 'completed', 'completed_with_errors', 'failed', 'cancelled'))"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_orders');
    }
};
