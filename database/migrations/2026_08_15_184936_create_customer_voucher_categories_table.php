<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_voucher_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_voucher_id')
                ->constrained('customer_vouchers')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('category_id');
            $table->string('category_name')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('merchant_name')->nullable();
            $table->timestamps();

            $table->foreign('category_id')
                ->references('id')
                ->on('voucher_categories')
                ->restrictOnDelete();
            $table->foreign('merchant_id')
                ->references('id')
                ->on('merchants')
                ->nullOnDelete();
            $table->index(['category_id', 'merchant_id']);
            $table->unique(
                ['customer_voucher_id', 'category_id', 'merchant_id'],
                'customer_voucher_category_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_voucher_categories');
    }
};