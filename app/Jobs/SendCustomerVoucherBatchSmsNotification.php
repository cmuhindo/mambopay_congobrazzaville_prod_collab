<?php

namespace App\Jobs;

use App\Models\CustomerVoucher;
use App\Models\CustomerVoucherBatch;
use App\Models\CustomerVoucherBatchSmsNotification;
use App\Services\Bulk\BulkSmsProviderAdapter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendCustomerVoucherBatchSmsNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public int $notificationId)
    {
    }

    public function handle(BulkSmsProviderAdapter $provider): void
    {
        $notification = CustomerVoucherBatchSmsNotification::query()
            ->find($this->notificationId);

        if (! $notification || $notification->status !== 'queued') {
            return;
        }

        $batch = CustomerVoucherBatch::query()->find($notification->batch_id);

        if (! $batch || $batch->state !== 'issued') {
            $this->markFailed('Group voucher batch is not in issued state.');
            return;
        }

        if ($notification->recipient_type === 'receiver') {
            $voucher = CustomerVoucher::query()->with('categories')->find($notification->customer_voucher_id);

            if (! $voucher || $voucher->transaction_status !== 'SUCCESS') {
                $this->markFailed('Issued voucher could not be verified.');
                return;
            }

            $message = $this->receiverMessage($voucher);
        } elseif ($notification->recipient_type === 'sender') {
            $message = $this->senderMessage($batch);
        } else {
            $this->markFailed('Unsupported recipient type.');
            return;
        }

        if (trim($message) === '') {
            $this->markFailed('SMS message is empty.');
            return;
        }

        $claimed = CustomerVoucherBatchSmsNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'queued')
            ->update([
                'status' => 'sending',
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => null,
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        $result = $provider->send(
            (string) $notification->recipient_msisdn,
            $message,
            'MAMBO-GROUP-'.$notification->batch_id.'-'.$notification->id
        );

        if (($result['outcome'] ?? null) === 'accepted'
            && ! empty($result['provider_message_id'])) {
            CustomerVoucherBatchSmsNotification::query()
                ->whereKey($this->notificationId)
                ->where('status', 'sending')
                ->update([
                    'status' => 'accepted',
                    'provider_message_id' => (string) $result['provider_message_id'],
                    'provider_accepted_at' => now(),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);

            if ($notification->recipient_type === 'receiver'
                && $notification->customer_voucher_id) {
                CustomerVoucher::query()
                    ->whereKey($notification->customer_voucher_id)
                    ->update(['create_voucher_receiver_sms' => 'sent']);
            }

            return;
        }

        if (($result['outcome'] ?? null) === 'rejected') {
            $this->markFailed((string) ($result['error'] ?? 'Provider rejected SMS.'));
            return;
        }

        // Provider outcome is ambiguous. Never automatically resend.
        CustomerVoucherBatchSmsNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'sending')
            ->update([
                'last_error' => (string) ($result['error'] ?? 'Provider outcome is ambiguous.'),
                'updated_at' => now(),
            ]);
    }

    private function receiverMessage(CustomerVoucher $voucher): string
    {
        $senderNumber = preg_replace('/\D/', '', (string) ($voucher->sender_msisdn ?? ''));
        if (str_starts_with($senderNumber, '242') && strlen($senderNumber) > 3) {
            $senderNumber = substr($senderNumber, 3);
        }

        if (strtoupper((string) $voucher->voucher_type) === 'MULTIPLE') {
            $categories = $voucher->categories
                ->pluck('category_name')->filter()->unique()->values()->implode(', ');
            $category = $categories !== '' ? $categories : 'Voucher';

            $message = 'Bonne nouvelle ! Vous avez reçu un bon d’achat Mambopay '
                .'à usage multiple ('.$category.'), code : '.$voucher->voucher_code
                .', d’une valeur de '.$voucher->amount
                .' XAF, valable jusqu’au '.$voucher->voucher_expiry_date.'.';
        } else {
            $category = trim((string) ($voucher->voucher_name ?? '')) ?: 'Voucher';
            $message = 'Bonne nouvelle ! Vous avez reçu un bon d’achat Mambopay '
                .$category.' '.$voucher->voucher_code.' d’une valeur de '
                .$voucher->amount.' XAF, valable jusqu’au '.$voucher->voucher_expiry_date.'.';
        }

        if (trim((string) $voucher->custom_message) !== '') {
            $message .= ' Message du '.$senderNumber.': '.trim((string) $voucher->custom_message);
        }

        return $message;
    }

    private function senderMessage(CustomerVoucherBatch $batch): string
    {
        $issuedVouchers = $batch->items()
            ->where('state', 'issued')
            ->with('voucher')
            ->get()
            ->filter(function ($item) {
                return $item->voucher
                    && $item->voucher->transaction_status === 'SUCCESS';
            })
            ->pluck('voucher');

        if ($issuedVouchers->isEmpty()) {
            throw new \RuntimeException(
                'Cannot confirm group purchase SMS without successfully issued vouchers.'
            );
        }

        $voucherCount = $issuedVouchers->count();
        $totalAmount = (float) $batch->aggregate_amount;

        $formattedAmount = number_format($totalAmount, 0, ',', ' ');

        return 'Félicitations ! Votre achat groupé de '.$voucherCount
            .' bons, d’une valeur totale de '.$formattedAmount.' XAF, est confirmé ! '
            .'Les notifications SMS destinées aux bénéficiaires sont en cours d’envoi. '
            .'MamboPay : Offrons autrement et sourions ensemble !';
    }

    private function markFailed(string $reason): void
    {
        CustomerVoucherBatchSmsNotification::query()
            ->whereKey($this->notificationId)
            ->whereIn('status', ['queued', 'sending'])
            ->update([
                'status' => 'failed',
                'last_error' => $reason,
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        CustomerVoucherBatchSmsNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'queued')
            ->update([
                'status' => 'failed',
                'last_error' => 'Queue processing failed: '.$exception::class,
                'updated_at' => now(),
            ]);
    }
}
