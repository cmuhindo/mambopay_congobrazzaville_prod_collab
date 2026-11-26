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

        // MULTIPLE vouchers must never fall through to the legacy SINGLE handler.
        // Only a pending payout may finalize a Group Voucher.
        if ($originalVoucher->voucher_type === 'MULTIPLE') {
            if ($redemption->status === 'PENDING_PAYOUT') {
                $this->handleMultipleVoucherSuccess($data);
            }

            // Already finalized or otherwise not pending: do not process again.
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

            $this->sendFullRedemptionSms($originalVoucher, $redemption->amount, $redemption->agent_msisdn, $redemption->redeemed_category_name);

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
                $redemption->agent_msisdn,
                $redemption->redeemed_category_name
            );
        }
    }

    private function handleMultipleVoucherSuccess($data)
    {
        $result = \DB::transaction(function () use ($data) {
            $redemption = VoucherRedemption::where('ext_id', $this->xReferenceId)
                ->lockForUpdate()
                ->first();

            if (!$redemption || $redemption->status !== 'PENDING_PAYOUT') {
                return null;
            }

            $originalVoucher = CustomerVoucher::where(
                'voucher_code',
                $redemption->voucher_code
            )->lockForUpdate()->first();

            if (!$originalVoucher || $originalVoucher->voucher_type !== 'MULTIPLE') {
                Log::error('MULTIPLE voucher payout success could not resolve original voucher', [
                    'ext_id' => $this->xReferenceId,
                    'voucher_code' => $redemption->voucher_code,
                ]);
                return null;
            }

            $amount = (float) $redemption->amount;
            $voucherBalance = (float) $originalVoucher->amount;

            if ($amount <= 0 || $amount > $voucherBalance) {
                Log::critical('MULTIPLE voucher payout amount is inconsistent with voucher balance', [
                    'ext_id' => $this->xReferenceId,
                    'redemption_amount' => $amount,
                    'voucher_balance' => $voucherBalance,
                ]);
                return null;
            }

            $paidAmount = $data['amount'] ?? $redemption->amount;
            $momoTxnId = $data['financialTransactionId'] ?? 'N/A';
            $timestamp = now()->timestamp;

            $isFullRedemption = $amount >= $voucherBalance;

            $redemption->update([
                'status' => 'PAYOUT SUCCESSFUL',
                'txn_id' => "MTN Txn ID: {$momoTxnId}, Amount: {$paidAmount}",
            ]);

            if ($isFullRedemption) {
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

                return [
                'type' => 'full',
                    'voucher' => $originalVoucher,
                    'amount' => $redemption->amount,
                    'agent_msisdn' => $redemption->agent_msisdn,
                
                'redeemed_category_name' => $redemption->redeemed_category_name,
            ];
            }

            $remaining = round($voucherBalance - $amount, 2);
            $newVoucherCode = $redemption->remainder_voucher_code ?: $this->generateUniqueVoucherCode();

            $remainderVoucher = CustomerVoucher::create([
                'voucher_id' => $originalVoucher->voucher_id,
                'voucher_type' => 'MULTIPLE',
                'voucher_expiry_date' => $originalVoucher->voucher_expiry_date,
                'session_identifier' => $originalVoucher->session_identifier,
                'journey_identifier' => $originalVoucher->journey_identifier,
                'coupon_name' => $originalVoucher->coupon_name,
                'sender_msisdn' => $originalVoucher->sender_msisdn,
                'merchant_locked' => $originalVoucher->merchant_locked,
                'locked_merchant_id' => $originalVoucher->locked_merchant_id,
                'customer_name' => $originalVoucher->customer_name,
                'receiver_msisdn' => $originalVoucher->receiver_msisdn,
                'voucher_name' => $originalVoucher->voucher_name,
                'voucher_code' => $newVoucherCode,
                'amount' => $remaining,
                'initial_amount' => $remaining,
                'topup_total_amount' => 0,
                'topup_count' => 0,
                'last_topup_at' => null,
                'balance_version' => 1,
                'custom_message' => $originalVoucher->custom_message,
                'schedule_enabled' => $originalVoucher->schedule_enabled,
                'scheduled_for' => $originalVoucher->scheduled_for,
                'activated_at' => $originalVoucher->activated_at,
                'availability_status' => $originalVoucher->availability_status,
                'status' => 'active',
                'current_state' => 'active',
                'merchant_id' => $originalVoucher->merchant_id,
                'merchant_name' => $originalVoucher->merchant_name,
                'agent_msisdn' => $redemption->agent_msisdn,
                'agent_name' => $redemption->agent_name,
                'status_message' => 'Active',
            ]);

            foreach ($originalVoucher->categories()->get() as $category) {
                CustomerVoucherCategory::create([
                    'customer_voucher_id' => $remainderVoucher->id,
                    'category_id' => $category->category_id,
                    'category_name' => $category->category_name,
                    'merchant_id' => $category->merchant_id,
                    'merchant_name' => $category->merchant_name,
                ]);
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

            return [
                'type' => 'partial',
                'voucher' => $originalVoucher,
                'amount' => $redemption->amount,
                'new_code' => $newVoucherCode,
                'remaining' => $remaining,
                'agent_msisdn' => $redemption->agent_msisdn,
                'redeemed_category_name' => $redemption->redeemed_category_name,
            ];
        });

        if (!$result) {
            return;
        }

        if ($result['type'] === 'full') {
            $this->sendFullRedemptionSms(
                $result['voucher'],
                $result['amount'],
                $result['agent_msisdn'],
                $result['redeemed_category_name'] ?? null
            );
        } else {
            $this->sendPartialRedemptionSms(
                $result['voucher'],
                $result['amount'],
                $result['new_code'],
                $result['remaining'],
                $result['agent_msisdn'],
                $result['redeemed_category_name']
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
    private function sendFullRedemptionSms($voucher, $amount, $agentMsisdn, $redeemedCategory = null)
    {
        $categoryName = trim((string) $redeemedCategory);
        $categoryName = $categoryName !== '' ? $categoryName : $voucher->voucher_name;
        $this->sendSms(
            $voucher->receiver_msisdn,
            "Felicitations! vous avez utilisé la totalité de votre MAMBOPAY {$categoryName} pour la somme de {$amount} FCFA. MamboPay était heureux de vous servir.\nMamboPay : Offrons autrement et sourions ensemble !"
        );

        $this->sendSms(
            $voucher->sender_msisdn,
            "Mission accomplie ! Vous avez apporter  un sourire au {$voucher->receiver_msisdn}. Votre geste d’amour {$categoryName} vient d’être entièrement utilisé chez {$voucher->merchant_name} pour un montant de {$amount} FCFA.\nMamboPay : Offrons autrement et sourions ensemble !"
        );

        $this->sendSms(
            $agentMsisdn,
            "Bonne nouvelle, vous avez reçu {$amount} FCFA suite à l’encaissement du bon d’achat Mambopay {$voucher->voucher_name}, envoyé depuis le numéro {$voucher->receiver_msisdn}. MamboPay vous remercie pour la confiance."
        );
    }

    private function sendPartialRedemptionSms($voucher, $amount, $newCode, $remaining, $agentMsisdn, $redeemedCategory = null)
    {
        // Use the category recorded for this specific redemption.
        // Never substitute another category from the original multi-category voucher.
        $categoryName = trim((string) $redeemedCategory);

        $categoryDescription = $categoryName !== ''
            ? "Votre MamboPay {$categoryName}"
            : "Votre bon d’achat MamboPay";

        $redeemedAmount = number_format((float) $amount, 0, ',', ' ');
        $remainingBalance = number_format((float) $remaining, 0, ',', ' ');

        $beneficiaryMessage = "Bravo ! {$categoryDescription} vient d’être partiellement utilisé pour un montant de {$redeemedAmount} FCFA.\n"
            . "Votre nouveau solde est de {$remainingBalance} FCFA et votre nouveau code Mambopay : {$newCode}.\n"
            . "Continuez à profiter de vos MamboPay !\n"
            . "MamboPay : Offrons autrement et sourions ensemble !";

        $this->sendSms(
            $voucher->receiver_msisdn,
            $beneficiaryMessage
        );

        // Preserve the existing sender and merchant notifications.
        $this->sendSms(
            $voucher->sender_msisdn,
            "Mission accomplie! Vous venez d’apporter un sourire au {$voucher->receiver_msisdn}. Votre geste d’amour {$categoryName} vient d’être partiellement utilisé chez {$voucher->merchant_name} pour un montant de {$amount} FCFA.\nMamboPay: Offrons autrement et sourions ensemble !"
        );

        $this->sendSms(
            $agentMsisdn,
            "Bonne nouvelle, vous avez reçu {$amount} FCFA suite à l’encaissement du bon d’achat Mambopay {$voucher->voucher_name}, envoyé depuis le numéro {$voucher->receiver_msisdn}. MamboPay vous remercie pour la confiance."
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
        try {
            // Use the same validated MTN SMS adapter as top-ups and group vouchers.
            $receiver = preg_replace('/[\\s().-]+/', '', trim((string) $msisdn));

            if (!is_string($receiver) || $receiver === '') {
                Log::warning('Redemption SMS rejected locally: empty recipient', [
                    'redemption_reference' => $this->xReferenceId,
                ]);
                return;
            }

            // Stable per-redemption/per-recipient/message reference.
            // This is for traceability; ambiguous outcomes are never automatically resent.
            $reference = 'MAMBO-RED-'
                . substr(hash(
                    'sha256',
                    (string) $this->xReferenceId . '|' . $receiver . '|' . $message
                ), 0, 32);

            $result = app(\App\Services\Bulk\BulkSmsProviderAdapter::class)
                ->send($receiver, $message, $reference);

            $outcome = $result['outcome'] ?? 'ambiguous';
            $providerId = trim((string) ($result['provider_message_id'] ?? ''));
            $error = (string) ($result['error'] ?? '');

            if ($outcome === 'accepted' && $providerId !== '') {
                Log::info('Redemption SMS accepted by provider', [
                    'redemption_reference' => $this->xReferenceId,
                    'sms_reference' => $reference,
                    'provider_message_id' => $providerId,
                ]);
                return;
            }

            if ($outcome === 'rejected') {
                Log::warning('Redemption SMS explicitly rejected by provider', [
                    'redemption_reference' => $this->xReferenceId,
                    'sms_reference' => $reference,
                    'error' => $error,
                ]);
                return;
            }

            // Provider may have received the SMS. Do not automatically resend.
            Log::warning('Redemption SMS outcome ambiguous; manual reconciliation required', [
                'redemption_reference' => $this->xReferenceId,
                'sms_reference' => $reference,
                'error' => $error,
            ]);

        } catch (\Throwable $e) {
            Log::error('Redemption SMS processing outcome uncertain', [
                'redemption_reference' => $this->xReferenceId,
                'error' => $e->getMessage(),
            ]);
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