<?php

namespace App\Jobs;

use App\Models\CustomerPaymentAttempt;
use App\Services\AirtelMoneyService;
use App\Services\CustomerBillingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class InitiateAirtelCollection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(public int $attemptId)
    {
    }

    public function handle(AirtelMoneyService $airtel, CustomerBillingService $billing): void
    {
        $attempt = CustomerPaymentAttempt::query()->find($this->attemptId);
        if (!$attempt) return;

        // Exactly one worker may initiate this attempt.
        $claimed = CustomerPaymentAttempt::query()
            ->whereKey($attempt->id)
            ->where('status', 'CREATED')
            ->update(['status' => 'INITIATING', 'requested_at' => now()]);

        if ($claimed !== 1) {
            Log::info('Airtel initiation skipped; attempt already claimed or finalized', [
                'attempt_id' => $attempt->id,
                'status' => $attempt->fresh()->status,
            ]);
            return;
        }

        $attempt->refresh();

        try {
            $result = $airtel->collect(
                msisdn: $attempt->owner_msisdn,
                amount: $attempt->amount,
                reference: $attempt->attempt_reference,
                transactionId: $attempt->attempt_reference,
            );

            $billing->markAttemptPending($attempt, $result);

            CheckAirtelCollectionStatus::dispatch($attempt->id)
                ->delay(now()->addSeconds(8));
        } catch (\Throwable $exception) {
            Log::error('Airtel collection initiation failed', [
                'attempt_id' => $attempt->id,
                'message' => $exception->getMessage(),
            ]);
            $billing->markAttemptFailed($attempt, 'Airtel collection initiation failed.');
            throw $exception;
        }
    }
}
