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
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('merchant_name');
            $table->string('msisdn');            
            $table->string('email')->unique()->nullable();
            $table->string('address')->nullable();            
            $table->unsignedBigInteger('category_id'); // Ensure the type matches the primary key type in categories table
            $table->string('category_name');
            $table->string('account_number');
            $table->string('status');
            $table->timestamps();

            // Add foreign key constraint
            $table->foreign('category_id')->references('id')->on('voucher_categories')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchants');
    }
};
