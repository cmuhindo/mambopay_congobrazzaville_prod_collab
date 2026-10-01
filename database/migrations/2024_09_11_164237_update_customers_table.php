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
        Schema::table('customers', function (Blueprint $table) {
            // Rename the 'customer_name' column to 'first_name'
            $table->renameColumn('customer_name', 'first_name');
            
            // Add 'last_name', 'gender', and 'date_of_birth'
            $table->string('last_name')->nullable(); // Add 'last_name'
            $table->string('gender')->nullable();    // Add 'gender'
            $table->date('date_of_birth')->nullable(); // Add 'date_of_birth'
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // Revert the changes
            $table->renameColumn('first_name', 'customer_name');
            $table->dropColumn('last_name');
            $table->dropColumn('gender');
            $table->dropColumn('date_of_birth');
        });
    }
};
