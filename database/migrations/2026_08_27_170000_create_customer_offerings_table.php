<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-managed customer discovery content.
 *
 * Purchaseable kinds (good_deal, promotion) point at existing catalogue rows.
 * They do not store face, fee, collection, or payout amounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_offerings')) {
            return;
        }

        Schema::create('customer_offerings', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);
            $table->string('title', 191);
            $table->string('short_description', 255)->nullable();
            $table->text('detailed_description')->nullable();
            $table->text('terms')->nullable();
            $table->string('image_path', 255)->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('outlet_id')->nullable();
            $table->unsignedBigInteger('validity_id')->nullable();
            $table->unsignedBigInteger('voucher_id')->nullable();
            $table->integer('display_order')->default(0);
            $table->boolean('featured')->default(false);
            $table->string('status', 20)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'status']);
            $table->index(['featured', 'display_order']);
            $table->index('starts_at');
            $table->index('ends_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_offerings');
    }
};
