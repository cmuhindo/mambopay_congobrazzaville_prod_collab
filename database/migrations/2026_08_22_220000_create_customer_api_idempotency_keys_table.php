<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer-scoped purchase idempotency. Not api_idempotency_keys (admin User).
     * Additive only. Do not run against production in this phase.
     */
    public function up(): void
    {
        if (Schema::hasTable('customer_api_idempotency_keys')) {
            return;
        }

        Schema::create('customer_api_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('key', 128);
            $table->string('request_hash', 64);
            $table->string('status', 24);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'key']);
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_api_idempotency_keys');
    }
};
