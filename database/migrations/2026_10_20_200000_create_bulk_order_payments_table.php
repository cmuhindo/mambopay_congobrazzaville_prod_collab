<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One aggregate collection attempt for a bulk order.
 *
 * Production does not insert a row until an approved payable amount exists.
 * A confirmed row is the only fulfilment authorization.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_order_payments')) {
            return;
        }

        Schema::create('bulk_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_order_id')->constrained('bulk_orders')->restrictOnDelete();
            $table->uuid('reference');
            $table->unsignedInteger('face_total');
            $table->unsignedInteger('expected_amount');
            $table->char('currency', 3);
            $table->string('state', 32);
            $table->unsignedInteger('provider_amount')->nullable();
            $table->char('provider_currency', 3)->nullable();
            $table->string('provider_status', 64)->nullable();
            $table->string('provider_reference', 64)->nullable();
            $table->timestamps();

            $table->unique('bulk_order_id', 'bulk_order_payments_order_unique');
            $table->unique('reference', 'bulk_order_payments_reference_unique');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE bulk_order_payments ADD CONSTRAINT bulk_order_payments_state_check CHECK (state IN ('unpaid', 'pending', 'confirmed', 'failed', 'reconciliation_required'))"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_order_payments');
    }
};
