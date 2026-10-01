<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->string('idempotency_key', 120)
                ->nullable()
                ->unique('cpi_idempotency_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropUnique('cpi_idempotency_key_unique');
            $table->dropColumn('idempotency_key');
        });
    }
};
