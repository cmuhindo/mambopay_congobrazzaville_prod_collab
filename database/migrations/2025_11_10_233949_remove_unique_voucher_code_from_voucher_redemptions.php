<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->dropUnique(['voucher_code']);
            // Optional: add regular index for faster queries
            $table->index('voucher_code');
        });
    }

    public function down()
    {
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->unique('voucher_code');
        });
    }
};