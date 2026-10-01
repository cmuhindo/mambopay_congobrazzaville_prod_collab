<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('voucher_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_name')->nullable();
            $table->unsignedBigInteger('voucher_id')->nullable();
            $table->string('voucher_code')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('merchant_name')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('sender_name')->nullable();
            $table->string('sender_msisdn')->nullable();
            $table->string('txn_id')->nullable();
            $table->string('ext_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('voucher_refunds');
    }
};
