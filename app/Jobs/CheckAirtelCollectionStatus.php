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

class CheckAirtelCollectionStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 45;

    private const MAX_POLLS = 12;

    public function __construct(public int $attemptId)
    {
    }

    public function handle(AirtelMoneyService $airtel, CustomerBillingService $billing): void
    {
        $attempt = CustomerPaymentAttempt::query()->find($this->attemptId);
        if (!$attempt || in_array($attempt->status, ['SUCCEEDED', 'FAILED', 'TIMEOUT', 'CANCELED'], true)) return;

        if (!$attempt->provider_transaction_id) {
            $billing->markAttemptFailed($attempt, 'Airtel transaction ID was not returned.');
            return;
        }

        $pollCount = (int) $attempt->poll_count + 1;
        $attempt->update(['poll_count' => $pollCount]);

        $result = $airtel->collectionStatus($attempt->provider_transaction_id);

        if ($airtel->isSuccessful($result)) {
            $billing->markAttemptSuccessful($attempt, $result);
            return;
        }

        if ($airtel->isFailed($result)) {
            $billing->markAttemptFailed(
                $attempt,
                (string) data_get($result, 'data.transaction.message', 'Airtel payment failed.'),
                $result
            );
            return;
        }

        if ($pollCount >= self::MAX_POLLS) {
            $billing->markAttemptTimedOut($attempt);
            return;
        }

        Log::info('Airtel collection still pending; scheduling another poll', [
            'attempt_id' => $attempt->id,
            'provider_transaction_id' => $attempt->provider_transaction_id,
            'poll_count' => $pollCount,
        ]);

        self::dispatch($attempt->id)->delay(now()->addSeconds(8));
    }
}
