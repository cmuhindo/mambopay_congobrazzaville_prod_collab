<?php

namespace App\Console\Commands;

use App\Jobs\SendBulkVoucherSmsNotification;
use App\Models\BulkVoucherSmsNotification;
use Illuminate\Console\Command;
use Throwable;

class RecoverStaleBulkVoucherSmsNotifications extends Command
{
    protected $signature = 'bulk-voucher-sms:recover-queued';

    protected $description = 'Redispatch stale queued bulk voucher SMS notifications; never retries ambiguous sending records.';

    private const STALE_AFTER_MINUTES = 5;

    public function handle(): int
    {
        $cutoff = now()->subMinutes(self::STALE_AFTER_MINUTES);
        $now = now();
        $recovered = 0;
        $dispatchFailed = 0;

        $ids = BulkVoucherSmsNotification::query()
            ->where('status', 'queued')
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            // Atomic lease claim: only one recovery process can claim this
            // record while its queued timestamp is still stale.
            $claimed = BulkVoucherSmsNotification::query()
                ->whereKey($id)
                ->where('status', 'queued')
                ->where('updated_at', '<=', $cutoff)
                ->update(['updated_at' => $now]);

            if ($claimed !== 1) {
                continue;
            }

            try {
                SendBulkVoucherSmsNotification::dispatch((int) $id);
                $recovered++;
            } catch (Throwable $exception) {
                // Do not overwrite a state transition made by another worker.
                BulkVoucherSmsNotification::query()
                    ->whereKey($id)
                    ->where('status', 'queued')
                    ->update([
                        'status' => 'failed',
                        'last_error' => 'Recovery dispatch failed: '.$exception::class,
                    ]);

                report($exception);
                $dispatchFailed++;
            }
        }

        $this->info("Recovered queued notifications: {$recovered}");
        $this->line("Dispatch failures: {$dispatchFailed}");

        return $dispatchFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}