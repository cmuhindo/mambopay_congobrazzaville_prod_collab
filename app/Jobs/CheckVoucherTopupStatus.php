<?php

namespace App\Jobs;

use App\Models\CustomerVoucherTopup;
use App\Services\VoucherTopupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckVoucherTopupStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $reference;
    public int $pollCount;

    /**
     * The Job itself does not retry automatically. It schedules a new
     * delayed copy while the provider status remains non-terminal.
     */
    public int $tries = 1;
    public int $timeout = 30;

    public function __construct(string $reference, int $pollCount = 0)
    {
        $this->reference = $reference;
        $this->pollCount = $pollCount;
    }

    public function handle(VoucherTopupService $service): void
    {
        $topup = CustomerVoucherTopup::where('topup_reference', $this->reference)->first();

        if (!$topup) {
            Log::error('Top-up ledger row not found', [
                'reference' => $this->reference,
            ]);
            return;
        }

        // Never process a terminal top-up again. This protects against double crediting.
        $currentStatus = strtoupper((string) $topup->status);
        if (in_array($currentStatus, ['SUCCEEDED', 'SUCCESSFUL', 'FAILED', 'CANCELLED', 'CANCELED', 'TIMEOUT'], true)) {
            return;
        }

        $maximumPolls = 40; // 40 x 30 seconds is approximately 20 minutes.
        $statusUrl = "https://api.mambopay.net/api/request-to-pay-status/{$this->reference}";

        try {
            $response = Http::timeout(20 )->get($statusUrl);

            if (!$response->successful()) {
                $this->rescheduleOrTimeout(
                    $service,
                    'Mobile Money status HTTP ' . $response->status(),
                    $maximumPolls,
                );
                return;
            }

            $data = $response->json() ?: [];
            $providerStatus = data_get($data, 'status')
                ?? data_get($data, 'data.status')
                ?? data_get($data, 'transaction_status')
                ?? 'PENDING';

            $status = strtoupper(str_replace([' ', '-'], '_', (string) $providerStatus));

            Log::info('Voucher top-up status checked', [
                'reference' => $this->reference,
                'poll_count' => $this->pollCount,
                'provider_status' => $status,
            ]);

            if (in_array($status, ['SUCCESSFUL', 'SUCCESS', 'APPROVED', 'COMPLETED', 'CONFIRMED', 'PAID'], true)) {
                // This must update the top-up row and voucher balance in one transaction.
                $service->applySuccessful(
                    $this->reference,
                    data_get($data, 'financialTransactionId')
                        ?? data_get($data, 'data.financialTransactionId'),
                );
                return;
            }

            if (in_array($status, ['FAILED', 'FAILURE', 'REJECTED', 'CANCELLED', 'CANCELED'], true)) {
                $service->markFailed(
                    $this->reference,
                    (string) (
                        data_get($data, 'message')
                        ?? data_get($data, 'reason')
                        ?? $status
                    ),
                );
                return;
            }

            // PENDING, PROCESSING, ACCEPTED, or an unknown non-terminal status.
            $this->rescheduleOrTimeout(
                $service,
                'Provider status remained ' . $status,
                $maximumPolls,
            );
        } catch (\Throwable $exception) {
            Log::warning('Voucher top-up status polling exception', [
                'reference' => $this->reference,
                'poll_count' => $this->pollCount,
                'error' => $exception->getMessage(),
            ]);

            $this->rescheduleOrTimeout($service, $exception->getMessage(), $maximumPolls);
        }
    }

    private function rescheduleOrTimeout(
        VoucherTopupService $service,
        string $reason,
        int $maximumPolls,
    ): void {
        if ($this->pollCount >= $maximumPolls) {
            $service->markFailed(
                $this->reference,
                'Top-up status polling timed out: ' . $reason,
            );
            return;
        }

        self::dispatch($this->reference, $this->pollCount + 1)
            ->delay(now()->addSeconds(30));
    }
}