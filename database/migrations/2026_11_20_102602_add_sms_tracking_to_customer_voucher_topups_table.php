<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_voucher_topups', function (Blueprint $table) {
            $table->string('sms_status', 20)->default('PENDING')->after('completed_at');
            $table->timestamp('sms_accepted_at')->nullable()->after('sms_status');
            $table->text('sms_error')->nullable()->after('sms_accepted_at');
        });
    }

    public function down(): void
    {
        Schema::table('customer_voucher_topups', function (Blueprint $table) {
            $table->dropColumn([
                'sms_status',
                'sms_accepted_at',
                'sms_error',
            ]);
        });
    }
};
