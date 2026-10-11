<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned bulk-upload template.
 *
 * A new configuration copies forward into a new version. Older versions stay
 * so a previous upload can still be explained. Only one version is active.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_template_versions')) {
            Schema::create('bulk_template_versions', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('version')->unique();
                $table->boolean('is_active')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('bulk_template_fields')) {
            Schema::create('bulk_template_fields', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bulk_template_version_id')
                    ->constrained('bulk_template_versions')
                    ->cascadeOnDelete();
                $table->string('field_key', 64);
                $table->string('label', 120);
                $table->string('description', 255)->nullable();
                $table->string('data_type', 16);
                $table->boolean('is_required')->default(false);
                $table->unsignedSmallInteger('display_order')->default(0);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->json('options')->nullable();
                $table->timestamps();

                $table->unique(
                    ['bulk_template_version_id', 'field_key'],
                    'bulk_template_fields_version_key_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_template_fields');
        Schema::dropIfExists('bulk_template_versions');
    }
};
