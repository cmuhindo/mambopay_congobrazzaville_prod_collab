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
        Schema::table('merchants', function (Blueprint $table) {
            $table->string('ussd_display')->default('no')->nullable()->after('merchant_name'); // Default to 'no'
            $table->integer('ussd_display_position')->nullable()->after('ussd_display'); // Nullable integer
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn(['ussd_display', 'ussd_display_position']);
        });
    }
};
