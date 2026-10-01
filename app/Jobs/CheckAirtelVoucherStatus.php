<?php

namespace App\Jobs;

use App\Models\CustomerVoucher;
use App\Services\AirtelMoneyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CheckAirtelVoucherStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 45;
    private const MAX_POLLS = 12;

    public function __construct(public int $voucherId)
    {
    }

    public function handle(AirtelMoneyService $airtel): void
    {
        $voucher = CustomerVoucher::query()->find($this->voucherId);
        if (!$voucher || $voucher->transaction_status !== 'PENDING') {
            return;
        }

        $pollCount = (int) ($voucher->airtel_poll_count ?? 0) + 1;
        $voucher->update(['airtel_poll_count' => $pollCount]);

        $result = $airtel->collectionStatus((string) $voucher->external_txn_id);

        if ($airtel->isSuccessful($result)) {
            $scheduled = (bool) $voucher->schedule_enabled;

            $voucher->update([
                'transaction_status' => 'SUCCESS',
                'status' => $scheduled ? 'PENDING' : 'APPROVED',
                'status_message' => $scheduled
                    ? 'Paiement reçu; voucher programmé'
                    : 'Paiement reçu; voucher approuvé',
            ]);
            return;
        }

        if ($airtel->isFailed($result)) {
            $voucher->update([
                'transaction_status' => 'FAILED',
                'status' => 'FAILED',
                'status_message' => (string) data_get(
                    $result,
                    'data.transaction.message',
                    'Airtel payment failed'
                ),
            ]);
            return;
        }

        if ($pollCount >= self::MAX_POLLS) {
            $voucher->update([
                'transaction_status' => 'TIMEOUT',
                'status' => 'FAILED',
                'status_message' => 'Airtel payment status timed out',
            ]);
            return;
        }

        Log::info('Airtel voucher payment still pending', [
            'voucher_id' => $voucher->id,
            'poll_count' => $pollCount,
        ]);

        self::dispatch($voucher->id)
            ->onQueue('payments')
            ->delay(now()->addSeconds(8));
    }
}
