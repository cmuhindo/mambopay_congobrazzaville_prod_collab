<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class ModifyVoucherIdInCustomerVouchersTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            // Temporarily disable foreign key checks
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            // Drop the foreign key constraint
            $table->dropForeign(['voucher_id']);

            // Drop the unique constraint
            $table->dropUnique(['voucher_id']);

            // Re-enable foreign key checks
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');

            // Re-add the foreign key constraint without unique index
            $table->foreign('voucher_id')->references('id')->on('vouchers')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            // Temporarily disable foreign key checks
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            // Drop the foreign key constraint
            $table->dropForeign(['voucher_id']);

            // Re-add the unique constraint
            $table->unique('voucher_id');

            // Re-enable foreign key checks
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');

            // Re-add the foreign key constraint
            $table->foreign('voucher_id')->references('id')->on('vouchers')->onDelete('cascade');
        });
    }
}
