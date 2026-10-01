<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            // Drop the old foreign key
            $table->dropForeign(['voucher_id']);

            // Add the new one pointing to voucher_categories
            $table->foreign('voucher_id')
                  ->references('id')
                  ->on('voucher_categories')
                  ->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            // Rollback to original state: link back to vouchers
            $table->dropForeign(['voucher_id']);
            $table->foreign('voucher_id')
                  ->references('id')
                  ->on('vouchers')
                  ->onDelete('cascade');
        });
    }

};
