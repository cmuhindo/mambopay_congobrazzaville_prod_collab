<?php

namespace App\Jobs;

use App\Models\BulkVoucherSmsNotification;
use App\Models\BulkOrder;
use App\Models\CustomerVoucher;
use App\Services\Bulk\BulkSmsProviderAdapter;
use App\Services\PaidVoucherActivation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendBulkVoucherSmsNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public int $notificationId)
    {
    }

    public function handle(
        BulkSmsProviderAdapter $provider,
        PaidVoucherActivation $activation
    ): void {
        $notification = BulkVoucherSmsNotification::query()->find($this->notificationId);

        if (! $notification || $notification->status !== 'queued') {
            return;
        }

        if (! in_array($notification->recipient_type, ['sender', 'receiver'], true)) {
            $this->markFailed('Unsupported recipient type.');
            return;
        }

        $voucher = CustomerVoucher::query()->find($notification->customer_voucher_id);

        if (! $voucher) {
            $this->markFailed('Voucher record no longer exists.');
            return;
        }

        if ($notification->recipient_type === 'receiver') {
            $copy = $activation->smsCopy($voucher);
            $message = $copy['receiver'] ?? '';
        } else {
            $message = $this->senderOrderSummary($notification);
        }

        if (! is_string($message) || trim($message) === '') {
            $this->markFailed('Bulk voucher SMS message is empty.');
            return;
        }

        $claimed = BulkVoucherSmsNotification::query()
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

        $reference = 'MAMBO-BULK-'.$notification->bulk_order_id.'-'.$notification->id;

        $result = $provider->send(
            (string) $notification->recipient_msisdn,
            $message,
            $reference
        );

        if (($result['outcome'] ?? null) === 'accepted'
            && ! empty($result['provider_message_id'])) {
            BulkVoucherSmsNotification::query()
                ->whereKey($this->notificationId)
                ->where('status', 'sending')
                ->update([
                    'status' => 'accepted',
                    'provider_message_id' => (string) $result['provider_message_id'],
                    'provider_accepted_at' => now(),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);

            return;
        }

        if (($result['outcome'] ?? null) === 'rejected') {
            // Explicit rejection: retain a terminal failure for controlled
            // review. Do not let queue retries automatically resubmit it.
            $this->markFailed((string) ($result['error'] ?? 'Provider rejected the SMS.'));
            return;
        }

        // Ambiguous: the provider may have accepted the message. Leave it
        // in sending for reconciliation; the recovery command ignores sending.
        BulkVoucherSmsNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'sending')
            ->update([
                'last_error' => (string) ($result['error'] ?? 'Provider outcome is ambiguous.'),
                'updated_at' => now(),
            ]);
    }

    private function senderOrderSummary(BulkVoucherSmsNotification $notification): string
    {
        $order = BulkOrder::query()
            ->with('items')
            ->find($notification->bulk_order_id);

        if (! $order) {
            return '';
        }

        $issuedItems = $order->items->filter(
            fn ($item) => $item->customer_voucher_id !== null
        );

        $count = $issuedItems->count();
        if ($count < 1) {
            return '';
        }

        $total = 0;
        foreach ($issuedItems as $item) {
            $total += (int) $item->requested_amount;
        }

        return "Bonjour, votre commande MamboPay de {$count} coupon(s), pour un total de {$total} FCFA, a été traitée. Les bénéficiaires recevront leurs coupons par SMS. Merci d'avoir choisi MamboPay.";
    }

    private function markFailed(string $reason): void
    {
        BulkVoucherSmsNotification::query()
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
        // Never reset a potentially accepted send to queued.
        BulkVoucherSmsNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'queued')
            ->update([
                'status' => 'failed',
                'last_error' => 'Queue processing failed: '.$exception::class,
                'updated_at' => now(),
            ]);
    }
}
