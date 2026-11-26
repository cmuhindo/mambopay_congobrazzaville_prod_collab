<?php

namespace App\Services;

use App\Models\CustomerVoucher;
use App\Support\BulkVoucherCodeGenerator;
use App\Support\EvoucherLedgerPersistence;

/**
 * Bulk-only post-payment activation.
 * Collection authorization must be completed by the payment service first.
 */
final class PaidVoucherActivation
{
    public function __construct(private SmsService $sms)
    {
    }

    public function attributes(CustomerVoucher $voucher): array
    {
        $existing = $voucher->voucher_code;

        return [
            'status' => 'active',
            'status_message' => 'Payé',
            'voucher_code' => is_string($existing) && $existing !== ''
                ? $existing
                : BulkVoucherCodeGenerator::uniqueSixDigit(),
        ];
    }

    public function needsActivation(CustomerVoucher $voucher): bool
    {
        return ! (
            $voucher->status === 'active'
            && is_string($voucher->voucher_code)
            && $voucher->voucher_code !== ''
            && (string) $voucher->status_message === 'Payé'
        );
    }

    public function write(CustomerVoucher $voucher, array $additional = []): void
    {
        $attributes = EvoucherLedgerPersistence::onlyExisting(
            'customer_vouchers',
            array_merge($additional, $this->attributes($voucher))
        );

        if ($attributes !== []) {
            $voucher->update($attributes);
        }
    }

    public function notify(CustomerVoucher $voucher): void
    {
        $copy = $this->smsCopy($voucher);
        $this->sms->sendSms($voucher->receiver_msisdn, $copy['receiver']);
        $this->sms->sendSms($voucher->sender_msisdn, $copy['sender']);
    }

    public function bulkReceiverSmsCopy(
        CustomerVoucher $voucher,
        string $companyName,
        string $companyPhone
    ): string {
        $couponName = $voucher->coupon_name ?: $voucher->voucher_name;
        $amount = $voucher->amount;
        $voucherCode = $voucher->voucher_code;
        $expiry = $voucher->voucher_expiry_date;

        $locked = $voucher->merchant_locked === 'true'
            || $voucher->merchant_locked === true;

        $merchantName = $locked
            ? $voucher->merchant_name
            : 'Tous les Marchands';

        return "Bonne nouvelle ! Vous avez reçu un bon d’achat MamboPay {$couponName} d'une valeur de {$amount} FCFA, offert par {$companyName} ({$companyPhone}), à utiliser chez {$merchantName}. Votre Code : {$voucherCode}. Valable jusqu'au {$expiry}.";
    }

    public function smsCopy(CustomerVoucher $voucher): array
    {

        $couponName = $voucher->coupon_name ?: $voucher->voucher_name;
        $amount = $voucher->amount;
        $receiver = $voucher->receiver_msisdn;
        $sender = $voucher->sender_msisdn;
        $merchantName = $voucher->merchant_name;
        $voucherCode = $voucher->voucher_code;
        $expiry = $voucher->voucher_expiry_date;
        $locked = $voucher->merchant_locked === 'true'
            || $voucher->merchant_locked === true;

        if ($locked) {
            $senderMessage = "Bonjour, vous avez acheté avec succès un coupon {$couponName} d'une valeur de {$amount} FCFA pour le {$receiver} à utiliser chez {$merchantName}. Merci d'avoir choisi MamboPay.";
            $receiverMessage = "Bonjour, vous avez reçu un coupon {$couponName} d'une valeur de {$amount} FCFA, offert par {$sender}, à utiliser chez {$merchantName}. Code du coupon : {$voucherCode}. Valable jusqu'au {$expiry}.";
        } else {
            $senderMessage = "Bonjour, vous avez acheté avec succès un coupon {$couponName} d'une valeur de {$amount} FCFA pour le {$receiver} à utiliser chez Tous les Marchands. Merci d'avoir choisi MamboPay.";
            $receiverMessage = "Bonjour, vous avez reçu un coupon {$couponName} d'une valeur de {$amount} FCFA, offert par {$sender}, à utiliser chez Tous les Marchands. Code du coupon : {$voucherCode}. Valable jusqu'au {$expiry}.";
        }


        return ['sender' => $senderMessage, 'receiver' => $receiverMessage];
    }
}
