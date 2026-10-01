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
            $table->string('created_by')->nullable()->after('status');
            $table->string('edited_by')->nullable()->after('created_by');
            $table->string('deleted_by')->nullable()->after('edited_by');
            $table->string('revived_by')->nullable()->after('deleted_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table) {

            $table->dropColumn(['created_by', 'edited_by', 'deleted_by', 'revived_by']);
        });
    }
};
