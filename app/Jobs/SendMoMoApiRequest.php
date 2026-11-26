<?php

namespace App\Jobs;

use App\Support\CongoMsisdn;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Log;

class SendMoMoApiRequest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $msisdn;
    protected $voucherAmount;
    protected $xReferenceId;
    protected ?int $batchId;

    /**
     * Create a new job instance.
     */
    public function __construct($msisdn, $voucherAmount, $xReferenceId, ?int $batchId = null)
    {
        $this->msisdn = $msisdn;
        $this->voucherAmount = $voucherAmount;
        $this->xReferenceId = $xReferenceId;
        $this->batchId = $batchId;
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        $batchService = $this->batchId !== null ? app(\App\Services\CustomerVoucherBatchService::class) : null;
        if ($this->batchId !== null && !$batchService->claimMtnInitiation($this->batchId)) return;
        // Initialize the HTTP client
        $client = new Client();

        try {
            // Make the POST request to MoMo API
            $response = $client->post('https://api.mambopay.net/api/request-to-pay', [
                'json' => [
                    'customer_msisdn' => CongoMsisdn::providerDigits(
                        (string) $this->msisdn
                    ),
                    'amount' => $this->voucherAmount,
                    'xReferenceId' => $this->xReferenceId,
                ],
            ]);

            if ($this->batchId !== null) {
                $batchService->mtnInitiationAccepted($this->batchId);
                CheckTransactionStatus::dispatch($this->xReferenceId)->delay(now()->addSeconds(15));
            } else {
                // Preserve legacy logging and behavior for non-Bulk callers.
                $responseBody = json_decode($response->getBody(), true);
                Log::info('MoMo API request successful', ['response' => $responseBody]);
            }

        } catch (RequestException $e) {
            if ($this->batchId !== null) {
                Log::warning('Bulk MTN collection outcome unknown', ['batch_id' => $this->batchId, 'exception_type' => get_class($e)]);
                $batchService->mtnInitiationAmbiguous($this->batchId);
                CheckTransactionStatus::dispatch($this->xReferenceId)->delay(now()->addSeconds(15));
                return;
            }
            Log::error('MoMo API request failed: ' . $e->getMessage());
            if ($e->hasResponse()) {
                $errorResponse = json_decode($e->getResponse()->getBody(), true);
                Log::error('MoMo API error response', [
                    'error' => $errorResponse
                ]);
            }
        } catch (\Throwable $e) {
            if ($this->batchId === null) throw $e;
            Log::warning('Bulk MTN collection outcome unknown', ['batch_id' => $this->batchId, 'exception_type' => get_class($e)]);
            $batchService->mtnInitiationAmbiguous($this->batchId);
            CheckTransactionStatus::dispatch($this->xReferenceId)->delay(now()->addSeconds(15));
        }
    }
}
