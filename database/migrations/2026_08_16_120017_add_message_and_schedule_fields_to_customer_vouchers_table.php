<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->text('custom_message')->nullable()->after('status_message');
            $table->boolean('schedule_enabled')->default(false)->after('custom_message');
            $table->timestamp('scheduled_for')->nullable()->after('schedule_enabled');
            $table->timestamp('activated_at')->nullable()->after('scheduled_for');
            $table->string('availability_status', 32)->default('ACTIVE')->after('activated_at');

            $table->index(['schedule_enabled', 'availability_status', 'scheduled_for'], 'customer_vouchers_schedule_idx');
        });
    }

    public function down(): void
    {
        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->dropIndex('customer_vouchers_schedule_idx');
            $table->dropColumn([
                'custom_message',
                'schedule_enabled',
                'scheduled_for',
                'activated_at',
                'availability_status',
            ]);
        });
    }
};