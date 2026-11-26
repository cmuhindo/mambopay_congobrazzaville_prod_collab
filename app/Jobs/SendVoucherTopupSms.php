<?php

namespace App\Jobs;

use App\Models\CustomerVoucherCategory;
use App\Models\CustomerVoucherTopup;
use App\Services\Bulk\BulkSmsProviderAdapter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendVoucherTopupSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 30;

    public function __construct(public int $topupId)
    {
    }

    public function handle(BulkSmsProviderAdapter $sms): void
    {
        $topup = CustomerVoucherTopup::find($this->topupId);

        if (!$topup || strtoupper((string) $topup->status) !== 'SUCCEEDED') {
            return;
        }

        // Atomically claim the notification to prevent duplicate submissions.
        $claimed = CustomerVoucherTopup::whereKey($topup->id)
            ->where('sms_status', 'PENDING')
            ->update([
                'sms_status' => 'SENDING',
                'sms_error' => null,
            ]);

        if (!$claimed) {
            return;
        }

        $reference = 'MAMBO-TOPUP-' . $topup->id;

        try {
            // Resolve the actual category or categories attached to this voucher.
            $categoryNames = CustomerVoucherCategory::query()
                ->where('customer_voucher_id', $topup->customer_voucher_id)
                ->with('category')
                ->get()
                ->map(function ($voucherCategory) {
                    return trim((string) (
                        $voucherCategory->category?->category_name
                        ?: $voucherCategory->category_name
                    ));
                })
                ->filter()
                ->unique()
                ->values();

            $categoryText = $categoryNames->implode(', ');

            // Some vouchers store their category directly in voucher_name
            // without creating customer_voucher_categories pivot records.
            if ($categoryText === '') {
                $categoryText = trim((string) (
                    $topup->voucher?->voucher_name
                    ?: $topup->voucher?->coupon_name
                    ?: ''
                ));
            }

            $beneficiaryMsisdn = trim((string) ($topup->voucher?->receiver_msisdn ?? ''));

            $amount = number_format((float) $topup->amount, 0, ',', ' ');
            $previousAmount = number_format((float) $topup->previous_amount, 0, ',', ' ');
            $newAmount = number_format((float) $topup->new_amount, 0, ',', ' ');

            $message = 'Bonne nouvelle ! Votre recharge de '
                . $amount
                . ' XAF a été effectuée avec succès.'
                . "\n";

            if ($categoryText !== '') {
                $message .= 'Votre bon d’achat '
                    . $categoryText
                    . ($beneficiaryMsisdn !== '' ? ' effectué pour le numéro : ' . $beneficiaryMsisdn : '')
                    . ' est passé de '
                    . $previousAmount
                    . ' XAF à '
                    . $newAmount
                    . ' XAF.';
            } else {
                $message .= 'Le solde de votre bon d’achat passe de '
                    . $previousAmount
                    . ' XAF à '
                    . $newAmount
                    . ' XAF.';
            }

            $message .= "\nMamboPay : Offrons autrement et sourions ensemble !";

            $result = $sms->send(
                (string) $topup->payer_msisdn,
                $message,
                $reference
            );

            $outcome = $result['outcome'] ?? 'ambiguous';
            $providerId = trim((string) ($result['provider_message_id'] ?? ''));
            $error = (string) ($result['error'] ?? '');

            // Only verified provider acceptance qualifies as ACCEPTED.
            if ($outcome === 'accepted' && $providerId !== '') {
                CustomerVoucherTopup::whereKey($topup->id)
                    ->where('sms_status', 'SENDING')
                    ->update([
                        'sms_status' => 'ACCEPTED',
                        'sms_accepted_at' => now(),
                        'sms_error' => null,
                    ]);

                Log::info('Voucher top-up SMS accepted by provider', [
                    'topup_id' => $topup->id,
                    'reference' => $reference,
                    'provider_message_id' => $providerId,
                ]);

                return;
            }

            if ($outcome === 'rejected') {
                CustomerVoucherTopup::whereKey($topup->id)
                    ->where('sms_status', 'SENDING')
                    ->update([
                        'sms_status' => 'FAILED',
                        'sms_error' => substr(
                            $error ?: 'SMS provider explicitly rejected the request.',
                            0,
                            60000
                        ),
                    ]);

                Log::warning('Voucher top-up SMS rejected by provider', [
                    'topup_id' => $topup->id,
                    'reference' => $reference,
                    'error' => $error,
                ]);

                return;
            }

            // Ambiguous submissions remain SENDING; never automatically resend.
            CustomerVoucherTopup::whereKey($topup->id)
                ->where('sms_status', 'SENDING')
                ->update([
                    'sms_error' => substr(
                        $error ?: 'Provider acceptance could not be verified. Manual reconciliation required.',
                        0,
                        60000
                    ),
                ]);

            Log::warning('Voucher top-up SMS outcome is ambiguous; no retry will be attempted', [
                'topup_id' => $topup->id,
                'reference' => $reference,
                'error' => $error,
            ]);

        } catch (\Throwable $e) {
            CustomerVoucherTopup::whereKey($topup->id)
                ->where('sms_status', 'SENDING')
                ->update([
                    'sms_error' => substr(
                        'Unexpected notification error; manual reconciliation required: '
                            . $e->getMessage(),
                        0,
                        60000
                    ),
                ]);

            Log::error('Voucher top-up SMS processing outcome is uncertain', [
                'topup_id' => $topup->id,
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
