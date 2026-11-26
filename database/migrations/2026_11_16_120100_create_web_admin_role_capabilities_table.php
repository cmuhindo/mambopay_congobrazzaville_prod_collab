<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_admin_role_capabilities', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('capability', 120);
            $table->timestamps();
            $table->unique(['role_id', 'capability'], 'web_admin_role_capabilities_role_capability_unique');
            $table->index('capability');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_admin_role_capabilities');
    }
};
