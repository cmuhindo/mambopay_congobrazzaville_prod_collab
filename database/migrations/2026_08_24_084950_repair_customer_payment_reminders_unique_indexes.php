<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_payment_reminders', function (Blueprint $table) {
            $table->dropUnique('cpr_bill_invoice_channel_due_unique');

            $table->unique(
                ['bill_id', 'channel', 'due_at'],
                'cpr_bill_channel_due_unique'
            );

            $table->unique(
                ['invoice_id', 'channel', 'due_at'],
                'cpr_invoice_channel_due_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('customer_payment_reminders', function (Blueprint $table) {
            $table->dropUnique('cpr_bill_channel_due_unique');
            $table->dropUnique('cpr_invoice_channel_due_unique');

            $table->unique(
                ['bill_id', 'invoice_id', 'channel', 'due_at'],
                'cpr_bill_invoice_channel_due_unique'
            );
        });
    }
};
