<?php

namespace App\Jobs;

use App\Models\CustomerVoucher;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RetireOldVouchersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle()
    {
        $oneYearAgo = Carbon::now()->subYear(); // 1 year ago

        // Retrieve and update vouchers in batches
        CustomerVoucher::where('status', 'active')
            ->where('updated_at', '<', $oneYearAgo)
            ->chunkById(100, function ($vouchers) { // Process in chunks of 100
                foreach ($vouchers as $voucher) {
                    $originalCode = $voucher->voucher_code;
                    $voucher->update([
                        'status' => 'retired',
                        'voucher_code' => $originalCode . '_RETIRED'
                    ]);

                    Log::info("Voucher ID: {$voucher->id}, Code: {$originalCode} has been retired.");
                }
            });
    }
}
