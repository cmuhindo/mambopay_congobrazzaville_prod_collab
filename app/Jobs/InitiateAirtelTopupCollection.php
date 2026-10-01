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

class InitiateAirtelTopupCollection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(
        public int $topupId,
        public string $payerMsisdn,
        public float $amount,
        public string $reference,
    ) {
    }

    public function handle(AirtelMoneyService $airtel): void
    {
        $topup = CustomerVoucherTopup::query()->find($this->topupId);
        if (!$topup) {
            return;
        }

        $claimed = CustomerVoucherTopup::query()
            ->whereKey($topup->id)
            ->where('topup_reference', $this->reference)
            ->whereIn('status', ['PENDING', 'CREATED'])
            ->update([
                'status' => 'INITIATING',
                'payment_provider' => 'Airtel Money CongoBrazzaville',
                'external_txn_id' => $this->reference,
            ]);

        if ($claimed !== 1) {
            Log::info('Airtel top-up initiation skipped; already claimed or finalized', [
                'topup_id' => $topup->id,
                'reference' => $this->reference,
            ]);
            return;
        }

        try {
            $result = $airtel->collect(
                msisdn: $this->payerMsisdn,
                amount: $this->amount,
                reference: $this->reference,
                transactionId: $this->reference,
            );

            $topup->refresh();
            $topup->update([
                'status' => 'PENDING',
                'external_txn_id' => (string) ($result['transaction_id'] ?? $this->reference),
            ]);

            CheckAirtelTopupStatus::dispatch($topup->id)
                ->onQueue('payments')
                ->delay(now()->addSeconds(8));
        } catch (\Throwable $exception) {
            Log::error('Airtel top-up initiation failed', [
                'topup_id' => $topup->id,
                'reference' => $this->reference,
                'message' => $exception->getMessage(),
            ]);

            app(VoucherTopupService::class)->markFailed(
                $this->reference,
                'Airtel top-up initiation failed.'
            );

            throw $exception;
        }
    }
}
