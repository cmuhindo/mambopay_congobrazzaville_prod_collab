<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hero_slides', function (Blueprint $table) {
            $table->id();
            $table->string('title', 191);
            $table->string('short_description', 255)->nullable();
            $table->string('cta_label', 64);
            $table->string('cta_type', 32);
            $table->unsignedBigInteger('customer_offering_id')->nullable();
            $table->string('image_path', 255)->nullable();
            $table->integer('display_order')->default(0);
            $table->string('status', 20)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'display_order']);
            $table->index('starts_at');
            $table->index('ends_at');
            $table->index('customer_offering_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hero_slides');
    }
};
