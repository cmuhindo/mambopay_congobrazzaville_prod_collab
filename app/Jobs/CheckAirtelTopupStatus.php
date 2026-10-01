<?php

namespace App\Jobs;

use App\Models\CustomerVoucherTopup;
use App\Services\AirtelMoneyService;
use App\Services\VoucherTopupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CheckAirtelTopupStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 45;
    private const MAX_POLLS = 12;

    public function __construct(public int $topupId)
    {
    }

    public function handle(AirtelMoneyService $airtel, VoucherTopupService $topupService): void
    {
        $topup = CustomerVoucherTopup::query()->find($this->topupId);
        if (!$topup || $topup->status !== 'PENDING') {
            return;
        }

        $pollCount = (int) ($topup->airtel_poll_count ?? 0) + 1;
        $topup->update(['airtel_poll_count' => $pollCount]);

        $result = $airtel->collectionStatus((string) $topup->external_txn_id);

        if ($airtel->isSuccessful($result)) {
            $topupService->applySuccessful(
                reference: (string) $topup->topup_reference,
                financialTransactionId: (string) (
                    data_get($result, 'data.transaction.airtel_money_id')
                    ?: $topup->external_txn_id
                ),
            );
            return;
        }

        if ($airtel->isFailed($result)) {
            $topupService->markFailed(
                (string) $topup->topup_reference,
                (string) data_get(
                    $result,
                    'data.transaction.message',
                    'Airtel top-up payment failed.'
                )
            );
            return;
        }

        if ($pollCount >= self::MAX_POLLS) {
            $topupService->markFailed(
                (string) $topup->topup_reference,
                'Airtel top-up status timed out.'
            );
            return;
        }

        Log::info('Airtel top-up still pending', [
            'topup_id' => $topup->id,
            'poll_count' => $pollCount,
        ]);

        self::dispatch($topup->id)
            ->onQueue('payments')
            ->delay(now()->addSeconds(8));
    }
}
