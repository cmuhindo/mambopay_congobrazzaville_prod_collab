<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_customer_otp_challenges', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('customer_id');

            $table->string('msisdn');

            $table->string('otp_hash');

            $table->string('purpose');

            $table->timestamp('expires_at');

            $table->timestamp('consumed_at')->nullable();

            $table->unsignedTinyInteger('attempts')->default(0);

            $table->unsignedTinyInteger('max_attempts')->default(5);

            $table->timestamp('last_sent_at')->nullable();

            $table->timestamps();

            $table->index('customer_id');
            $table->index(['msisdn', 'purpose']);
            $table->index(['expires_at', 'consumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_customer_otp_challenges');
    }
};
