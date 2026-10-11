<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One employee request inside a bulk order.
 *
 * category_id and validity_id are not foreign keys: a rejected line must
 * still store the requested ids when the catalogue row does not exist.
 * customer_voucher_id is the only link to an existing voucher, and it stays
 * null until a later, separately approved handoff.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_order_items')) {
            return;
        }

        Schema::create('bulk_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_order_id')->constrained('bulk_orders')->cascadeOnDelete();
            $table->string('employee_name', 120);
            $table->string('employee_msisdn', 32);
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('validity_id');
            $table->unsignedInteger('requested_amount');
            $table->string('personal_message', 500)->nullable();
            $table->char('item_fingerprint', 64);
            $table->foreignId('customer_voucher_id')->nullable()->constrained('customer_vouchers')->nullOnDelete();
            $table->string('orchestration_state', 32);
            $table->string('rejection_reason', 64)->nullable();
            $table->timestamps();

            $table->unique(['bulk_order_id', 'item_fingerprint'], 'bulk_order_items_fingerprint_unique');
            $table->unique('customer_voucher_id', 'bulk_order_items_customer_voucher_unique');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE bulk_order_items ADD CONSTRAINT bulk_order_items_orchestration_state_check CHECK (orchestration_state IN ('pending', 'submitting', 'submitted', 'rejected', 'failed'))"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_order_items');
    }
};
