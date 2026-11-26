<?php

namespace App\Jobs;

use App\Models\CustomerVoucherBatch;
use App\Models\CustomerPaymentAttempt;
use Illuminate\Support\Facades\DB;
use App\Services\CustomerVoucherBatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class InitiateAirtelVoucherBatchCollection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $batchId) {}

    public function handle(CustomerVoucherBatchService $batchService): void
    {
        $batch = CustomerVoucherBatch::find($this->batchId);
        if (!$batch || $batch->state !== 'pending' || !$batch->payment_attempt_id) return;
        $claimed = DB::table('customer_payment_attempts')->where('id', $batch->payment_attempt_id)->where('status', 'CREATED')->update(['status' => 'INITIATING', 'requested_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) return;
        $batch = $batch->fresh();
        try {
            $airtel = app('App\\Services\\AirtelMoneyService');
            $result = $airtel->collect(msisdn: $batch->payer_msisdn, amount: (string) (int) $batch->aggregate_amount, reference: $batch->provider_reference, transactionId: $batch->provider_reference);
            $summary = $batchService->airtelResponseSummary($result, $batch->provider_reference);
            $providerStatus = strtoupper((string) (data_get($result, 'data.transaction.status')
                ?: data_get($result, 'provider_status') ?: ''));
            if (in_array($providerStatus, ['TS', 'SUCCESS', 'SUCCESSFUL', 'COMPLETED'], true)) {
                $batchService->handleAirtelResult($batch->id, 'SUCCESS', $summary['transaction_id'], $summary['safe_result']);
            } elseif (in_array($providerStatus, ['TF', 'TA', 'FAILED', 'FAILURE', 'REJECTED'], true)) {
                $batchService->handleAirtelResult($batch->id, 'FAILED', $summary['transaction_id'], $summary['safe_result']);
            } else {
                CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->update([
                    'provider_transaction_id' => $summary['transaction_id'],
                    'provider_response' => $summary['safe_result'],
                    'updated_at' => now(),
                ]);
                $batchService->handleAirtelResult($batch->id, 'PENDING', $summary['transaction_id'], $summary['safe_result']);
                CheckAirtelVoucherBatchStatus::dispatch($batch->id)->delay(now()->addSeconds(20));
            }
        } catch (\Throwable $e) {
            // A lost initiation response is ambiguous: never re-initiate. Only query the same reference.
            Log::warning('Airtel voucher batch initiation outcome unknown', ['batch_id' => $batch->id, 'exception_type' => get_class($e)]);
            $batchService->handleAirtelResult($batch->id, 'PENDING', null, ['outcome' => 'unknown']);
            CheckAirtelVoucherBatchStatus::dispatch($batch->id)->delay(now()->addSeconds(20));
        }
    }
}
