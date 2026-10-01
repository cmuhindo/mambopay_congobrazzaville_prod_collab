<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            // Keep this as a string rather than a MySQL enum so future types can be added safely.
            $table->string('voucher_type', 16)->default('SINGLE')->after('voucher_id');
            $table->decimal('initial_amount', 10, 2)->nullable()->after('amount');
            $table->decimal('topup_total_amount', 10, 2)->default(0)->after('initial_amount');
            $table->unsignedInteger('topup_count')->default(0)->after('topup_total_amount');
            $table->timestamp('last_topup_at')->nullable()->after('topup_count');
            $table->unsignedInteger('balance_version')->default(1)->after('last_topup_at');
        });

        // Backfill the initial amount for existing rows without changing amount.
        DB::statement('UPDATE customer_vouchers SET initial_amount = amount WHERE initial_amount IS NULL');
    }

    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->dropColumn([
                'voucher_type',
                'initial_amount',
                'topup_total_amount',
                'topup_count',
                'last_topup_at',
                'balance_version',
            ]);
        });
    }
};