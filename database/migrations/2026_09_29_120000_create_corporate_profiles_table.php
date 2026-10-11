<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business profile for a corporate customer.
 *
 * One row per customer. This is not a second login and it does not change
 * customers.user_type or customers.status.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('corporate_profiles')) {
            return;
        }

        Schema::create('corporate_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->string('company_name', 160);
            $table->string('company_email', 160);
            $table->string('company_phone', 32);
            $table->string('registration_number', 64)->nullable();
            $table->string('tax_identifier', 64)->nullable();
            $table->string('business_type', 80)->nullable();
            $table->string('website', 200)->nullable();
            $table->string('primary_contact_name', 120);
            $table->string('primary_contact_email', 160);
            $table->string('primary_contact_phone', 32);
            $table->string('business_address', 255);
            $table->string('city', 80);
            $table->string('country', 80);
            $table->string('postal_address', 255)->nullable();
            $table->timestamps();

            $table->unique('company_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corporate_profiles');
    }
};
