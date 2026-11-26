<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_admin_role_metadata', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id')->primary();
            $table->string('slug', 120)->unique();
            // Existing roles are deliberately non-addressable until explicitly
            // recreated/reclassified by a Super Admin.
            $table->string('scope_type', 30)->default('self');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_protected')->default(false);
            $table->timestamps();
            $table->index('scope_type');
            $table->index(['is_protected', 'scope_type']);
        });

        foreach (DB::table('roles')->orderBy('id')->get(['id', 'name']) as $role) {
            $base = Str::slug((string) $role->name);
            $base = substr($base !== '' ? $base : 'legacy-role', 0, 99);
            $slug = $base.'-'.$role->id;

            DB::table('web_admin_role_metadata')->insert([
                'role_id' => $role->id,
                'slug' => $slug,
                'scope_type' => 'self',
                'is_system' => false,
                'is_protected' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('web_admin_role_metadata');
    }
};
