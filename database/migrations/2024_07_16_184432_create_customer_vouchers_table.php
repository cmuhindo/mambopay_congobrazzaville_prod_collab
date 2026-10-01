<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('customer_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name');
            $table->string('msisdn');
            $table->string('voucher_name');
            $table->unsignedBigInteger('voucher_id'); // Ensure the type matches the primary key type in vouchers table
            $table->string('voucher_code')->unique();
            $table->string('status');
            $table->timestamps();

            // Add foreign key constraint
            $table->foreign('voucher_id')->references('id')->on('vouchers')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_vouchers');
    }
};
