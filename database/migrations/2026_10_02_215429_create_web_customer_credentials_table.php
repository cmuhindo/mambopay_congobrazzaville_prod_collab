<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_customer_credentials', function (Blueprint $table) {
            $table->id();

            /*
             * References the authoritative customers.id.
             *
             * Deliberately no foreign-key constraint is added here.
             * Existing customer lifecycle/deletion behavior must remain
             * unchanged by introducing Web authentication.
             */
            $table->unsignedBigInteger('customer_id')->unique();

            /*
             * Normalized MSISDN used as the Web authentication identifier.
             * This is a separate Web identifier field and does not replace
             * or modify customers.msisdn.
             */
            $table->string('web_identifier')->unique();

            /*
             * Web-only PIN credential. The plaintext PIN must never be
             * stored in this table.
             */
            $table->string('web_pin_hash');

            /*
             * Web credential lifecycle is independent from
             * customers.status.
             */
            $table->string('status')->default('active');

            /*
             * Web-login security state is independent from the legacy
             * customer passcode and customer status.
             */
            $table->unsignedTinyInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();

            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_login_at')->nullable();

            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_customer_credentials');
    }
};
