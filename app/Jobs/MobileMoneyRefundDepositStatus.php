<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\CustomerVoucher;
use App\Models\VoucherRedemption;

class MobileMoneyRefundDepositStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $xReferenceId;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($xReferenceId)
    {
        $this->xReferenceId = $xReferenceId;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
     
     public function handle()
        {
            $url = "https://api.mambopay.net/api/deposit-status/{$this->xReferenceId}";
            
            try {
                $response = Http::get($url);
                
                if ($response->successful()) {
                    $data = $response->json();
                    $status = $data['status'];
                    $momo_txn_id = $data['financialTransactionId'];
                    $paid_amount = $data['amount'];

                    if ($status === "PENDING") {
                        // Re-dispatch this job after a delay (e.g., 1 minute)
                        self::dispatch($this->xReferenceId)->delay(now()->addMinute());

                    } elseif ($status === "SUCCESSFUL") {

                        // Update the transaction status in the database if the status is "SUCCESSFUL"
                        VoucherRefund::where('ext_id', $this->xReferenceId)
                            ->update(['status' => 'PAYOUT SUCCESSFUL', 'txn_id' => 'MTN Txn ID: '.$momo_txn_id.', Amount: '.$paid_amount]);

                        \Log::info("MoMo Refund Deposit with Transaction ID {$this->xReferenceId}: PAYOUT SUCCESSFUL.}");

                    } else {
                        
                        // Update the transaction status in the database if the status is "SUCCESSFUL"
                        VoucherRefund::where('ext_id', $this->xReferenceId)
                            ->update(['status' => 'PAYOUT FAILED', 'txn_id' => $status]);

                        \Log::info("MoMo Refund Deposit with Transaction ID {$this->xReferenceId}: PAYOUT FAILED.}");

                    }
                } else {
                    \Log::error("Failed to check payout transaction status for {$this->xReferenceId}.");
                }
            } catch (\Exception $e) {
                \Log::error("Error checking payout transaction status: " . $e->getMessage());
            }
        }


}

