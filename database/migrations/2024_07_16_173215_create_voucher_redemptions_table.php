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
        Schema::create('voucher_redemptions', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_name');
            $table->unsignedBigInteger('voucher_id'); // Ensure the type matches the primary key type in vouchers table
            $table->string('voucher_code')->unique();
            $table->decimal('amount', 10, 2); // Changed to decimal for monetary value
            $table->string('merchant_name');
            $table->unsignedBigInteger('merchant_id'); // Ensure the type matches the primary key type in merchants table
            $table->string('agent_name');
            $table->string('agent_msisdn'); // Ensure the type matches the primary key type in agents table
            $table->string('txn_id');
            $table->string('ext_id')->unique()->nullable();
            $table->string('status');
            $table->timestamps();

            // Add foreign key constraints
            $table->foreign('voucher_id')->references('id')->on('vouchers')->onDelete('cascade');
            $table->foreign('merchant_id')->references('id')->on('merchants')->onDelete('cascade');
            $table->foreign('agent_msisdn')->references('msisdn')->on('agents')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('voucher_redemptions');
    }
};
