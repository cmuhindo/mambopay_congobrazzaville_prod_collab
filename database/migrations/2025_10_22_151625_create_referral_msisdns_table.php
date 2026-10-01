<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateReferralMsisdnsTable extends Migration
{
    public function up()
    {
        Schema::create('referral_msisdns', function (Blueprint $table) {
            $table->id();
            $table->string('referral_id')->unique();
            $table->string('customer_id');
            $table->string('referer_msisdn');
            $table->string('referee_msisdn');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('referral_msisdns');
    }
}