<?php

namespace App\Jobs;

use App\Models\CustomerVoucherBatch;
use App\Services\CustomerVoucherBatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CheckAirtelVoucherBatchStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $tries = 1;
    public function __construct(public int $batchId, public bool $manual = false) {}

    public function handle(CustomerVoucherBatchService $batchService): void
    {
        $batch = CustomerVoucherBatch::find($this->batchId);
        if (!$batch || !in_array($batch->state, ['pending', 'unknown'], true)) return;
        $manualUnknownCheck = $this->manual || $batch->state === 'unknown';
        if (!$manualUnknownCheck && !$batchService->canAutomaticallyPollAirtel($batch->id)) return;
        try {
            $airtel = app('App\\Services\\AirtelMoneyService');
            $providerTransactionId = $batch->paymentAttempt?->provider_transaction_id ?: $batch->provider_reference;
            $result = $airtel->collectionStatus($providerTransactionId);
            $summary = $batchService->airtelResponseSummary($result, $batch->provider_reference);
            $providerStatus = strtoupper((string) (data_get($result, 'data.transaction.status')
                ?: data_get($result, 'provider_status') ?: ''));
            if (in_array($providerStatus, ['TS', 'SUCCESS', 'SUCCESSFUL', 'COMPLETED'], true)) {
                $batchService->handleAirtelResult($batch->id, 'SUCCESS', $summary['transaction_id'], $summary['safe_result']);
            } elseif (in_array($providerStatus, ['TF', 'TA', 'FAILED', 'FAILURE', 'REJECTED'], true)) {
                $batchService->handleAirtelResult($batch->id, 'FAILED', $summary['transaction_id'], $summary['safe_result']);
            } else {
                // TP/TI/TIP, missing, and unknown states remain unresolved; success=true
                // on the envelope means the status request was accepted, not that payment settled.
                $batchService->handleAirtelResult($batch->id, 'PENDING', $summary['transaction_id'], $summary['safe_result']);
                if (!$manualUnknownCheck && $batchService->canAutomaticallyPollAirtel($batch->id)) self::dispatch($batch->id)->delay(now()->addSeconds(20));
            }
        } catch (\Throwable $e) {
            Log::warning('Airtel voucher batch status unavailable', ['batch_id' => $batch->id, 'exception_type' => get_class($e)]);
            $batchService->handleAirtelResult($batch->id, 'PENDING', null, ['outcome' => 'unknown']);
            if (!$manualUnknownCheck && $batchService->canAutomaticallyPollAirtel($batch->id)) self::dispatch($batch->id)->delay(now()->addSeconds(20));
        }
    }
}
