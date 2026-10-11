<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One entitlement profile per customer.
 *
 * Absence of a row means Individual and bulk-denied. This table does not
 * change customers.user_type or customers.status.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_entitlements')) {
            return;
        }

        Schema::create('customer_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->string('account_type', 16)->default('individual');
            $table->boolean('bulk_purchase_enabled')->default(false);
            $table->string('bulk_purchase_status', 16)->default('active');
            $table->string('suspension_reason', 255)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Laravel 10.16 has no Blueprint::check(). MySQL 8 enforces this CHECK.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE customer_entitlements ADD CONSTRAINT customer_entitlements_bulk_requires_corporate CHECK (bulk_purchase_enabled = 0 OR account_type = 'corporate')"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_entitlements');
    }
};
