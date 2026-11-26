<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_voucher_app_owners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            // Legacy voucher schemas vary; this is the existing CustomerVoucher primary key.
            // A unique mapping avoids changing the existing voucher model/fillable or refund jobs.
            $table->unsignedBigInteger('customer_voucher_id')->unique();
            $table->string('owner_msisdn', 12);
            $table->string('payer_msisdn', 12);
            $table->string('provider', 16);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Never run automatically: this table preserves ownership/payer audit records.
        Schema::dropIfExists('customer_voucher_app_owners');
    }
};
