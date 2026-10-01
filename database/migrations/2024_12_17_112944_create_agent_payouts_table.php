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
        Schema::create('agent_payouts', function (Blueprint $table) {
            $table->id(); // Primary Key
            $table->string('merchant_name');
            $table->unsignedBigInteger('merchant_id');
            $table->string('agent_name');
            $table->string('agent_msisdn'); // Phone number of the agent
            $table->string('txn_id')->unique(); // Transaction ID
            $table->string('status')->default('pending'); // e.g., completed, pending, etc.
            $table->decimal('amount', 15, 2)->default(0.00); // Amount with 2 decimal places
            $table->timestamps(); // created_at and updated_at
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agent_payouts');
    }
};
