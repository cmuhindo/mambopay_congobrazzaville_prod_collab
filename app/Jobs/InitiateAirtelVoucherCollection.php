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

class InitiateAirtelVoucherCollection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(
        public int $voucherId,
        public string $payerMsisdn,
        public float $amount,
        public string $reference,
    ) {
    }

    public function handle(AirtelMoneyService $airtel): void
    {
        $voucher = CustomerVoucher::query()->find($this->voucherId);
        if (!$voucher) {
            return;
        }

        // One worker only may claim this voucher payment.
        $claimed = CustomerVoucher::query()
            ->whereKey($voucher->id)
            ->whereIn('transaction_status', ['PENDING', 'INITIATING'])
            ->update([
                'transaction_status' => 'INITIATING',
                'status_message' => 'Airtel payment request is being sent',
            ]);


        if ($claimed !== 1) {
            Log::info('Airtel voucher initiation skipped; already claimed or finalized', [
                'voucher_id' => $voucher->id,
                'reference' => $this->reference,
            ]);
            return;
        }

        $airtelTransactionId = now()->format('ymdHis') . random_int(1000000, 9999999);

        $voucher->update([
            'external_txn_id' => $airtelTransactionId,
        ]);


        try {
            
            $result = $airtel->collect(
                msisdn: $this->payerMsisdn,
                amount: $this->amount,
                reference: 'MamboPay Voucher ' . $voucher->id,
                transactionId: $airtelTransactionId,
            );



            $voucher->update([
                'transaction_status' => 'PENDING',
                'status_message' => 'En attente du PIN Mobile Money',
            ]);

            CheckAirtelVoucherStatus::dispatch($voucher->id)
                ->onQueue('payments')
                ->delay(now()->addSeconds(8));


            } catch (\Throwable $exception) {
            Log::error('Airtel voucher collection initiation failed', [
                'voucher_id' => $voucher->id,
                'reference' => $this->reference,
                'message' => $exception->getMessage(),
                'transient' => $this->isTransientAirtelFailure($exception),
            ]);

            
            if ($this->isTransientAirtelFailure($exception)) {
                $voucher->update([
                    'transaction_status' => 'PENDING',
                    'status_message' => 'Airtel payment is temporarily unavailable. Please try again later.',
                ]);

                return;
            }


            $voucher->update([
                'transaction_status' => 'FAILED',
                'status' => 'FAILED',
                'status_message' => 'Airtel payment request failed',
            ]);

            throw $exception;
        }

    }

    private function isTransientAirtelFailure(\Throwable $exception): bool
    {
        $message = strtoupper($exception->getMessage());

        return str_contains($message, '0000900')
            || str_contains($message, 'SOMETHING WENT WRONG')
            || str_contains($message, 'TIMEOUT')
            || str_contains($message, 'CONNECTION')
            || str_contains($message, 'HTTP FAILURE')
            || str_contains($message, '5XX');
    }

}
