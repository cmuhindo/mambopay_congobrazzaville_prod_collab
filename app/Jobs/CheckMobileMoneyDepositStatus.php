<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\VoucherRedemption;
use App\Models\CustomerVoucher;
use GuzzleHttp\Client;
use App\Models\CustomerVoucherCategory;

class CheckMobileMoneyDepositStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 10;
    public $backoff = [10, 30, 60, 120, 300]; // seconds

    protected $xReferenceId;

    public function __construct($xReferenceId)
    {
        $this->xReferenceId = $xReferenceId;
    }

    public function handle()
    {
        $url = "https://api.mambopay.net/api/deposit-funds-status/{$this->xReferenceId}";

        try {
            $response = Http::get($url);
            Log::info("MTN Deposit Status Check", [
                'ext_id' => $this->xReferenceId,
                'response' => $response->body()
            ]);

            if (!$response->successful()) {
                Log::warning("API call failed, retrying...", ['ext_id' => $this->xReferenceId]);
                $this->release(60);
                return;
            }

            $data = $response->json();
            $status = $data['status'] ?? null;
            $reason = $data['reason'] ?? '';
            $momo_txn_id = $data['financialTransactionId'] ?? 'N/A';
            $paid_amount = $data['amount'] ?? 0;

            // === STILL PENDING ===
            if ($status === "PENDING") {
                $this->release(60);
                return;
            }

            // === SUCCESS ===
            if ($status === "SUCCESSFUL") {
                $this->handleSuccess($data);
                return;
            }

            // === FAILED ===
            if ($status === "FAILED") {
                $this->handleFailure($reason);
            }

        } catch (\Exception $e) {
            Log::error("CheckMobileMoneyDepositStatus Exception", [
                'ext_id' => $this->xReferenceId,
                'error' => $e->getMessage()
            ]);
            $this->release(60);
        }
    }

    private function handleSuccess($data)
    {
        $redemption = VoucherRedemption::where('ext_id', $this->xReferenceId)->first();
        if (!$redemption) {
            Log::error("Redemption record not found", ['ext_id' => $this->xReferenceId]);
            return;
        }

        $originalVoucher = CustomerVoucher::where('voucher_code', $redemption->voucher_code)->first();
        if (!$originalVoucher) {
            Log::error("Original voucher not found", ['voucher_code' => $redemption->voucher_code]);
            return;
        }

        // === Validate voucher category exists (safety) ===
        if (! \DB::table('voucher_categories')->where('id', $originalVoucher->voucher_id)->exists()) {
            Log::emergency("Voucher category missing!", [
                'voucher_id' => $originalVoucher->voucher_id,
                'voucher_code' => $originalVoucher->voucher_code
            ]);
            return;
        }

        $paid_amount = $data['amount'] ?? $redemption->amount;
        $momo_txn_id = $data['financialTransactionId'] ?? 'N/A';
        $timestamp = now()->timestamp;

        // Update redemption record
        $redemption->update([
            'status' => 'PAYOUT SUCCESSFUL',
            'txn_id' => "MTN Txn ID: $momo_txn_id, Amount: $paid_amount",
        ]);

        $isFullRedemption = $redemption->amount >= $originalVoucher->amount;

        if ($isFullRedemption) {
            // === FULL REDEMPTION ===
            $originalVoucher->update([
                'status' => 'fully_redeemed',
                'current_state' => 'fully_redeemed',
                'status_message' => 'Utilisé',
                'voucher_code' => $originalVoucher->voucher_code . "_fully_redeemed_{$timestamp}",
                'payment_method' => 'MTN Mobile Money',
                'payment_provider' => 'MTN CongoBrazzaville',
                'transaction_status' => "redeemed {$redemption->amount}",
                'merchant_msisdn' => $redemption->agent_msisdn,
                'merchant_name' => $redemption->merchant_name,
                'agent_msisdn' => $redemption->agent_msisdn,
                'agent_name' => $redemption->agent_name,
            ]);

            $this->sendFullRedemptionSms($originalVoucher, $redemption->amount, $redemption->agent_msisdn);

        } else {
            // === PARTIAL REDEMPTION ===
            $remaining = $originalVoucher->amount - $redemption->amount;
            $newVoucherCode = $this->generateUniqueVoucherCode();

            CustomerVoucher::create([
                // === REQUIRED & FOREIGN KEY FIELDS ===
                'voucher_id'               => $originalVoucher->voucher_id,           // FK to voucher_categories
                'voucher_expiry_date'      => $originalVoucher->voucher_expiry_date,
                'session_identifier'       => $originalVoucher->session_identifier,
                'journey_identifier'       => $originalVoucher->journey_identifier,
                'coupon_name'              => $originalVoucher->coupon_name,
                'sender_msisdn'            => $originalVoucher->sender_msisdn,
                'merchant_locked'          => $originalVoucher->merchant_locked,
                'locked_merchant_id'       => $originalVoucher->locked_merchant_id,

                // === CORE FIELDS ===
                'customer_name'            => $originalVoucher->customer_name,
                'receiver_msisdn'          => $originalVoucher->receiver_msisdn,
                'voucher_name'             => $originalVoucher->voucher_name,
                'voucher_code'             => $newVoucherCode,
                'amount'                   => $remaining,
                'status'                   => 'active',
                'current_state'            => 'active',

                // === MERCHANT / AGENT INFO ===
                'merchant_id'              => $originalVoucher->merchant_id,
                'merchant_name'            => $originalVoucher->merchant_name,
                'agent_msisdn'             => $redemption->agent_msisdn,
                'agent_name'               => $redemption->agent_name,

                // === OPTIONAL ===
                'status_message'           => 'En attente de paiement',
            ]);

            $newRemainderVoucher = CustomerVoucher::latest('id')->first();

            if ($originalVoucher->voucher_type === 'MULTIPLE') {
                foreach ($originalVoucher->categories as $category) {
                    CustomerVoucherCategory::create([
                        'customer_voucher_id' => $newRemainderVoucher->id,
                        'category_id' => $category->category_id,
                        'category_name' => $category->category_name,
                        'merchant_id' => $category->merchant_id,
                        'merchant_name' => $category->merchant_name,
                    ]);
                }
            }

            $originalVoucher->update([
                'status' => 'partially_redeemed',
                'current_state' => 'partially_redeemed',
                'voucher_code' => $originalVoucher->voucher_code . "_partially_redeemed_{$timestamp}",
                'payment_method' => 'MTN Mobile Money',
                'payment_provider' => 'MTN CongoBrazzaville',
                'transaction_status' => "redeemed {$redemption->amount}",
                'merchant_msisdn' => $redemption->agent_msisdn,
                'merchant_name' => $redemption->merchant_name,
                'agent_msisdn' => $redemption->agent_msisdn,
                'agent_name' => $redemption->agent_name,
            ]);

            $this->sendPartialRedemptionSms(
                $originalVoucher,
                $redemption->amount,
                $newVoucherCode,
                $remaining,
                $redemption->agent_msisdn
            );
        }
    }

    private function handleFailure($reason)
    {
        $redemption = VoucherRedemption::where('ext_id', $this->xReferenceId)->first();
        if (!$redemption) return;

        $status = $reason === "LOW_BALANCE_OR_PAYEE_LIMIT_REACHED_OR_NOT_ALLOWED"
            ? 'FAILED - LOW BALANCE OR LIMIT'
            : 'PAYOUT FAILED';

        $redemption->update([
            'status' => $status,
            'txn_id' => $reason,
        ]);

        Log::warning("Payout failed", ['ext_id' => $this->xReferenceId, 'reason' => $reason]);

        $voucher = CustomerVoucher::where('voucher_code', $redemption->voucher_code)->first();
        if ($voucher) {
            $this->sendFailureSms($voucher);
        }
    }

    // === SMS METHODS ===
    private function sendFullRedemptionSms($voucher, $amount, $agentMsisdn)
    {
        $this->sendSms(
            $voucher->receiver_msisdn,
            "Felicitations! vous avez utilisé la totalité de votre MAMBOPAY {$voucher->voucher_name} pour la somme de {$amount} FCFA. MamboPay était heureux de vous servir."
        );

        $this->sendSms(
            $voucher->sender_msisdn,
            "Bravo! vous venez d’apporter un sourire au {$voucher->receiver_msisdn}. Votre geste d’amour {$voucher->voucher_name} vient d’etre entièrement utilisé chez {$voucher->merchant_name} pour un montant de {$amount} FCFA. MamboPay etait heureux de vous servir"
        );

        $this->sendSms(
            $agentMsisdn,
            "Bonjour, vous avez reçu {$amount} FCFA suite a l’encaissement du coupon {$voucher->voucher_name}. envoyé depuis le numéro {$voucher->receiver_msisdn}. Merci d’avoir choisi MamboPay."
        );
    }

    private function sendPartialRedemptionSms($voucher, $amount, $newCode, $remaining, $agentMsisdn)
    {
        $this->sendSms(
            $voucher->receiver_msisdn,
            "Bravo!, vous avez partiellement utilisé votre MAMBOPAY {$voucher->coupon_name} a hauteur de {$amount} FCFA. Votre nouveau code coupon est : {$newCode} pour un solde de {$remaining} FCFA. MamboPay reste à votre service"
        );

        $this->sendSms(
            $voucher->sender_msisdn,
            "Bravo! vous venez d’apporter un sourire au {$voucher->receiver_msisdn}. Votre geste d’amour {$voucher->voucher_name} vient d’etre partiellement utilisé chez {$voucher->merchant_name} pour un montant de {$amount} FCFA. MamboPay vous en Félicite"
        );

        $this->sendSms(
            $agentMsisdn,
            "Bonjour, vous avez reçu {$amount} FCFA suite a l’encaissement du coupon {$voucher->voucher_name}. envoyé depuis le numéro {$voucher->receiver_msisdn}. Merci d’avoir choisi MamboPay."
        );
    }

    private function sendFailureSms($voucher)
    {
        $this->sendSms(
            $voucher->receiver_msisdn,
            "Votre transaction a échoué, le bénéficiaire a atteint sa limite du jour ou opération non autorisée. Contacter le support MamboPay pour assistance au 061170194."
        );
    }

    private function sendSms($msisdn, $message)
    {
        $msisdn = preg_replace('/\D/', '', $msisdn);
        if (empty($msisdn) || strlen($msisdn) < 10) {
            Log::warning("Invalid MSISDN for SMS", ['msisdn' => $msisdn]);
            return;
        }

        try {
            $client = new Client(['verify' => false]);
            $client->post('https://sms.mtncongo.net/api/sms/', [
                'headers' => [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'msg' => $message,
                    'sender' => 'MamboPay',
                    'receivers' => $msisdn,
                ],
            ]);
            Log::info("SMS sent successfully", ['to' => $msisdn, 'msg' => $message]);
        } catch (\Exception $e) {
            Log::error("SMS failed", ['to' => $msisdn, 'error' => $e->getMessage()]);
        }
    }

    private function generateUniqueVoucherCode()
    {
        do {
            $code = strtoupper(Str::random(10));
        } while (CustomerVoucher::where('voucher_code', $code)->exists());
        return $code;
    }

    public function failed(\Throwable $exception)
    {
        $redemption = VoucherRedemption::where('ext_id', $this->xReferenceId)->first();
        if ($redemption) {
            $redemption->update(['status' => 'CHECK_FAILED_PERMANENTLY']);
        }

        Log::critical("CheckMobileMoneyDepositStatus job failed permanently", [
            'ext_id' => $this->xReferenceId,
            'error' => $exception->getMessage()
        ]);
    }
}