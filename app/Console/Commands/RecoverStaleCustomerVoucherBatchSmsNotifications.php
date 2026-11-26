<?php

namespace App\Console\Commands;

use App\Jobs\SendCustomerVoucherBatchSmsNotification;
use App\Models\CustomerVoucherBatchSmsNotification;
use Illuminate\Console\Command;
use Throwable;

class RecoverStaleCustomerVoucherBatchSmsNotifications extends Command
{
    protected $signature = 'customer-voucher-batch-sms:recover-queued';

    protected $description = 'Redispatch stale queued Group Voucher SMS notifications without retrying ambiguous sends.';

    private const STALE_AFTER_MINUTES = 5;

    public function handle(): int
    {
        $cutoff = now()->subMinutes(self::STALE_AFTER_MINUTES);
        $recovered = 0;
        $dispatchFailed = 0;

        $ids = CustomerVoucherBatchSmsNotification::query()
            ->where('status', 'queued')
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $claimed = CustomerVoucherBatchSmsNotification::query()
                ->whereKey($id)
                ->where('status', 'queued')
                ->where('updated_at', '<=', $cutoff)
                ->update(['updated_at' => now()]);

            if ($claimed !== 1) {
                continue;
            }

            try {
                SendCustomerVoucherBatchSmsNotification::dispatch((int) $id);
                $recovered++;
            } catch (Throwable $exception) {
                CustomerVoucherBatchSmsNotification::query()
                    ->whereKey($id)
                    ->where('status', 'queued')
                    ->update([
                        'last_error' => 'Recovery dispatch failed: '.$exception::class,
                        'updated_at' => now(),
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
