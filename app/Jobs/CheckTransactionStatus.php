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
use GuzzleHttp\Client;
use Carbon\Carbon;


class CheckTransactionStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $xReferenceId;

    public function __construct($xReferenceId)
    {
        $this->xReferenceId = $xReferenceId;
    }

    public function handle()
    {
        $url = "https://api.mambopay.net/api/request-to-pay-status/{$this->xReferenceId}";
        
        try {
            $response = Http::get($url);
            
            if ($response->successful()) {
                $data = $response->json();
                $status = $data['status'];

                // CUSTOMER_VOUCHER_BATCH_STATUS_HOOK
                $batch = \App\Models\CustomerVoucherBatch::query()
                    ->where('provider_reference', (string) $this->xReferenceId)
                    ->first();
                if ($batch) {
                    $safeStatus = is_scalar($status ?? null) ? (string) $status : 'UNKNOWN';
                    $rawTransactionId = $data['financialTransactionId'] ?? null;
                    $safeTransactionId = is_scalar($rawTransactionId) ? (string) $rawTransactionId : null;
                    $rawReason = $data['reason'] ?? null;
                    $safeReason = is_scalar($rawReason) ? substr((string) $rawReason, 0, 160) : null;

                    $providerEvidence = [
                        'status' => substr($safeStatus, 0, 32),
                        'amount' => is_scalar($data['amount'] ?? null) ? $data['amount'] : null,
                        'currency' => is_scalar($data['currency'] ?? null)
                            ? substr((string) $data['currency'], 0, 8)
                            : null,
                        'reference_id' => is_scalar($data['reference_id'] ?? null)
                            ? substr((string) $data['reference_id'], 0, 80)
                            : null,
                        '_lookup_reference' => (string) $batch->provider_reference,
                    ];

                    app(\App\Services\CustomerVoucherBatchService::class)->handleMtnProviderResult(
                        (string) $batch->provider_reference,
                        $safeStatus,
                        $safeTransactionId,
                        $safeReason,
                        $providerEvidence
                    );
                    return;
                }

                if ($status === "PENDING") {
                    self::dispatch($this->xReferenceId)->delay(now()->addMinute());
                } elseif ($status === "SUCCESSFUL") {
                    
                    $voucher = CustomerVoucher::where('external_txn_id', $this->xReferenceId)->first([
                        'id',
                        'sender_msisdn',
                        'receiver_msisdn',
                        'voucher_name',
                        'amount',
                        'merchant_name',
                        'merchant_id',
                        'voucher_code',
                        'merchant_locked',
                        'voucher_expiry_date',
                        'schedule_enabled',
                        'scheduled_for',
                        'activated_at',
                        'availability_status',
                        'current_state',
                        'status_message',
                    ]);


                    if (!$voucher) {
                        Log::error("Voucher redemption record not found for {$this->xReferenceId}");
                        return;
                    }

                    $sender_msisdn = $voucher->sender_msisdn;
                    $receiver_msisdn = $voucher->receiver_msisdn;
                    $coupon_name = $voucher->voucher_name;
                    $voucherAmount = substr($voucher->amount, 0, -3); 
                    $merchant_name = $voucher->merchant_name;
                    $voucherCode = $voucher->voucher_code;
                    $merchant_locked = $voucher->merchant_locked;
                    $voucher_expiry_date = $voucher->voucher_expiry_date;

                    $isScheduled = (bool) $voucher->schedule_enabled
                        && $voucher->scheduled_for !== null
                        && Carbon::parse($voucher->scheduled_for)->isFuture();

                    $voucher->update([
                        'status' => 'active',
                        'current_state' => $isScheduled ? 'scheduled' : 'active',
                        'availability_status' => $isScheduled ? 'SCHEDULED' : 'ACTIVE',
                        'activated_at' => $isScheduled ? null : now(),
                        'transaction_status' => $status,
                        'status_message' => $isScheduled
                            ? 'Voucher programmé — disponible à la date prévue'
                            : 'Voucher actif et prêt à être utilisé',
                    ]);


                    Log::info("Transaction {$this->xReferenceId} status updated to: active with transaction_status: {$status}");

                    if ($isScheduled) {
                        $activationText = Carbon::parse($voucher->scheduled_for)->format('d/m/Y H:i');

                        $sender_message = "Votre bon MamboPay de {$voucherAmount} FCFA est programmé pour le {$activationText}.";
                        $receiver_message = "Vous allez recevoir un bon MamboPay de {$voucherAmount} FCFA. Il sera disponible le {$activationText}, après quoi il pourra être utilisé.";
                    }elseif ($merchant_locked === 'true') { 
                        /*
                        $sender_message = "Bonjour, vous avez acheté avec succès un coupon $coupon_name d’une valeur de $voucherAmount FCFA pour le $receiver_msisdn à utiliser chez $merchant_name. Merci d’avoir choisi MamboPay.";
                        */

                        $sender_message = "Félicitations! vous venez de faire un geste d’amour!. Votre MamboPay $coupon_name d’une valeur de $voucherAmount FCFA, utilisable chez  $merchant_name,  à été envoyé avec succès au $receiver_msisdn. MamboPay vous  remercie pour votre générosité.";
                        /*
                        $receiver_message = "Bonjour, vous avez reçu un coupon $coupon_name d’une valeur de $voucherAmount FCFA, offert par $sender_msisdn, à utiliser chez $merchant_name. Code du coupon : $voucherCode. Valable jusqu’au $voucher_expiry_date.";
                        */

                        $receiver_message = "Félicitations! vous avez reçu un geste d’amour  MamboPay $coupon_name d’une valeur de $voucherAmount FCFA, offert par $sender_msisdn, à utiliser chez  $merchant_name. Code coupon: $voucherCode. Valable jusqu’au $voucher_expiry_date.";

                    } elseif ($merchant_locked === 'false') { 

                        $sender_message = "Félicitations! vous venez de faire un geste d’amour!. Votre MamboPay $coupon_name d’une valeur de $voucherAmount FCFA, utilisable chez  $merchant_name,  à été envoyé avec succès au $receiver_msisdn. MamboPay vous  remercie pour votre générosité.";
                        /*
                        $receiver_message = "Bonjour, vous avez reçu un coupon $coupon_name d’une valeur de $voucherAmount FCFA, offert par $sender_msisdn, à utiliser chez $merchant_name. Code du coupon : $voucherCode. Valable jusqu’au $voucher_expiry_date.";
                        */

                        $receiver_message = "Félicitations! vous avez reçu un geste d’amour  MamboPay $coupon_name d’une valeur de $voucherAmount FCFA, offert par $sender_msisdn, à utiliser chez  $merchant_name. Code coupon: $voucherCode. Valable jusqu’au $voucher_expiry_date.";
                        
                    } else {
                        $sender_message = 'Erreur: État du coupon inconnu.';
                        $receiver_message = 'Erreur: État du coupon inconnu.';
                    }

                    $client = new Client();
                    //$this->sendSms($client, $receiver_msisdn, $receiver_message);
                    //$this->sendSms($client, $sender_msisdn, $sender_message);

                    // Send SMS to receiver
                    $this->sendSms($client, $receiver_msisdn, $receiver_message);
                    CustomerVoucher::where('external_txn_id', $this->xReferenceId)
                        ->update(['create_voucher_receiver_sms' => $receiver_message]);

                    // Send SMS to sender
                    $this->sendSms($client, $sender_msisdn, $sender_message);
                    CustomerVoucher::where('external_txn_id', $this->xReferenceId)
                        ->update(['create_voucher_sender_sms' => $sender_message]);

                } else {

                    $newVoucherCode = time() . "_{$status}";
                    CustomerVoucher::where('external_txn_id', $this->xReferenceId)
                        ->update([
                            'status' => $status,
                            'current_state' => $status,
                            'transaction_status' => $status,
                            'voucher_code' => $newVoucherCode
                        ]);
                    Log::info("Transaction {$this->xReferenceId} status updated to: {$status} with new voucher_code: {$newVoucherCode}");
                }
                
            } else {
                Log::warning('Status endpoint returned a non-success response', ['status_code' => $response->status()]);
            }
        } catch (\Exception $e) {
            Log::warning('Status polling failed', ['exception_type' => get_class($e)]);
        }
    }

    private function sendSms($client, $phoneNumber, $message)
    {
        $headers = [
            'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
            'Content-Type' => 'application/json',
            'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
        ];

        $body = [
            'msg' => $message,
            'sender' => 'MamboPay',
            'receivers' => $phoneNumber
        ];

        Log::info('SMS dispatch started');

        try {
            $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                'headers' => $headers,
                'json' => $body,
                'verify' => false
            ]);

            Log::info('SMS response received', ['status_code' => $response->getStatusCode()]);
        } catch (\Exception $e) {
            Log::warning('SMS request failed', ['exception_type' => get_class($e)]);
        }
    }
}
