<?php

namespace App\Jobs;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Log;

class MakeMobileMoneyDeposit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $msisdn;
    protected $voucherAmount;
    protected $xReferenceId;

    /**
     * Create a new job instance.
     */
    public function __construct($msisdn, $voucherAmount, $xReferenceId)
    {
        $this->msisdn = $msisdn;
        $this->voucherAmount = $voucherAmount;
        $this->xReferenceId = $xReferenceId;
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        // Initialize the HTTP client
        $client = new Client();

        try {
            // Make the POST request to MoMo API
            $response = $client->post('https://api.mambopay.net/api/deposit-funds', [
                'json' => [
                    'customer_msisdn' => $this->msisdn,
                    'amount' => $this->voucherAmount,
                    'xReferenceId' => $this->xReferenceId,
                ],
            ]);

            // Log the response
            $responseBody = json_decode($response->getBody(), true);
            Log::info('MoMo API deposit successful', [
                'response' => $responseBody
            ]);

        } catch (RequestException $e) {
            Log::error('MoMo API deposit failed: ' . $e->getMessage());
            if ($e->hasResponse()) {
                $errorResponse = json_decode($e->getResponse()->getBody(), true);
                Log::error('MoMo API error response', [
                    'error' => $errorResponse
                ]);
            }
        }
    }
}
