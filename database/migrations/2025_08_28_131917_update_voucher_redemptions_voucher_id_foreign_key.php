<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            // Drop the old foreign key constraint
            $table->dropForeign(['voucher_id']);

            // Add the new foreign key referencing voucher_categories
            $table->foreign('voucher_id')
                  ->references('id')
                  ->on('voucher_categories')
                  ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            // Revert to original foreign key
            $table->dropForeign(['voucher_id']);

            $table->foreign('voucher_id')
                  ->references('id')
                  ->on('vouchers')
                  ->onDelete('cascade');
        });
    }
};
