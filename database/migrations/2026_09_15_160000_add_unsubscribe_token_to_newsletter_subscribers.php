<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table) {
            $table->string('unsubscribe_token', 64)->nullable()->after('status');
            $table->timestamp('unsubscribed_at')->nullable()->after('subscribed_at');
        });

        $rows = DB::table('newsletter_subscribers')->whereNull('unsubscribe_token')->pluck('id');
        foreach ($rows as $id) {
            DB::table('newsletter_subscribers')->where('id', $id)->update([
                'unsubscribe_token' => Str::lower(Str::random(64)),
            ]);
        }

        Schema::table('newsletter_subscribers', function (Blueprint $table) {
            $table->unique('unsubscribe_token');
        });
    }

    public function down(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table) {
            $table->dropUnique(['unsubscribe_token']);
            $table->dropColumn(['unsubscribe_token', 'unsubscribed_at']);
        });
    }
};
