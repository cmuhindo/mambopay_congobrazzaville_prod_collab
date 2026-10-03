<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 34: enrollment OTP challenges are issued before the customer exists,
 * so web_customer_otp_challenges.customer_id must accept NULL. The id is set
 * when enrollment completes; PIN-reset challenges carry it from the start.
 *
 * Only the column's nullability changes. The type, the customer_id index and
 * every other column and index are untouched. Raw SQL is used because
 * column changes in Laravel 10 would otherwise require doctrine/dbal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->applies()) {
            return;
        }

        DB::statement('ALTER TABLE web_customer_otp_challenges MODIFY customer_id BIGINT UNSIGNED NULL');
    }

    /**
     * Fails while any enrollment challenge still has a NULL customer_id; those
     * rows must be removed before rolling back.
     */
    public function down(): void
    {
        if (! $this->applies()) {
            return;
        }

        DB::statement('ALTER TABLE web_customer_otp_challenges MODIFY customer_id BIGINT UNSIGNED NOT NULL');
    }

    private function applies(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && Schema::hasTable('web_customer_otp_challenges');
    }
};
