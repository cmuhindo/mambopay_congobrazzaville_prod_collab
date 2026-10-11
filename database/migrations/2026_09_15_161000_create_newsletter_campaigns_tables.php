<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newsletter_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 20)->default('email');
            $table->string('name');
            $table->string('subject');
            $table->string('preview_text', 255)->nullable();
            $table->string('language', 8)->default('en');
            $table->string('heading', 191)->nullable();
            $table->text('body')->nullable();
            $table->string('cta_label', 64)->nullable();
            $table->string('cta_url', 255)->nullable();
            $table->json('offering_ids')->nullable();
            $table->string('audience', 32)->default('active_subscribers');
            $table->string('status', 32)->default('draft');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('queued_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index('channel');
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('newsletter_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('subscriber_id');
            $table->string('email', 255);
            $table->string('status', 20)->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'subscriber_id']);
            $table->index(['campaign_id', 'status']);
            $table->index('email');
            $table->foreign('campaign_id')->references('id')->on('newsletter_campaigns')->cascadeOnDelete();
            $table->foreign('subscriber_id')->references('id')->on('newsletter_subscribers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_campaign_recipients');
        Schema::dropIfExists('newsletter_campaigns');
    }
};
