<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('linked_mobilemoney_numbers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('msisdn', 12);
            $table->string('label', 60)->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'provider', 'msisdn'], 'linked_momo_owner_provider_number');
        });
    }

    public function down(): void
    {
        // Destructive: saved user data is never dropped by a source installer.
        Schema::dropIfExists('linked_mobilemoney_numbers');
    }
};
