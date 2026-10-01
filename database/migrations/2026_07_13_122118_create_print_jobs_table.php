<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();

            $table->string('agent_code')->index();

            $table->string('type'); // redemption

            $table->string('voucher_code');

            $table->decimal('redeem_amount',15,2);

            $table->string('new_code')->nullable();

            $table->decimal('new_amount',15,2)->nullable();

            $table->text('message')->nullable();

            $table->json('payload');

            $table->unsignedInteger('print_count')->default(1);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
    }
};
