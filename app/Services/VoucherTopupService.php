<?php

namespace App\Services;

use App\Jobs\SendVoucherTopupSms;
use App\Models\CustomerVoucher;
use App\Models\CustomerVoucherTopup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherTopupService
{
    public function createPending(
        CustomerVoucher $voucher,
        string $reference,
        float $amount,
        string $payerMsisdn,
        ?string $sessionIdentifier = null,
        ?string $journeyIdentifier = null,
    ): CustomerVoucherTopup {
        return DB::transaction(function () use (
            $voucher,
            $reference,
            $amount,
            $payerMsisdn,
            $sessionIdentifier,
            $journeyIdentifier
        ) {
            $lockedVoucher = CustomerVoucher::whereKey($voucher->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (strtolower((string) $lockedVoucher->status) !== 'active') {
                throw ValidationException::withMessages([
                    'voucher_id' => 'Only an active voucher can be topped up.',
                ]);
            }

            if (
                $lockedVoucher->voucher_expiry_date
                && now()->greaterThan($lockedVoucher->voucher_expiry_date)
            ) {
                throw ValidationException::withMessages([
                    'voucher_id' => 'This voucher has expired and cannot be topped up.',
                ]);
            }

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'topup_amount' => 'The top-up amount must be greater than zero.',
                ]);
            }

            $existing = CustomerVoucherTopup::where('topup_reference', $reference)
                ->first();

            if ($existing) {
                return $existing;
            }

            return CustomerVoucherTopup::create([
                'customer_voucher_id' => $lockedVoucher->id,
                'topup_reference' => $reference,
                'external_txn_id' => $reference,
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => 'XAF',
                'status' => 'PENDING',
                'payment_method' => 'MobileMoney',
                'payment_provider' => 'MTN CongoBrazzaville',
                'payer_msisdn' => $payerMsisdn,
                'session_identifier' => $sessionIdentifier,
                'journey_identifier' => $journeyIdentifier,
            ]);
        });
    }

    public function applySuccessful(
        string $reference,
        ?string $financialTransactionId = null
    ): CustomerVoucherTopup {
        [$topup, $newlyApplied] = DB::transaction(function () use (
            $reference,
            $financialTransactionId
        ) {
            $topup = CustomerVoucherTopup::where('topup_reference', $reference)
                ->lockForUpdate()
                ->firstOrFail();

            if (strtoupper((string) $topup->status) === 'SUCCEEDED') {
                return [$topup, false];
            }

            $voucher = CustomerVoucher::whereKey($topup->customer_voucher_id)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = (float) $voucher->amount;
            $newAmount = $previous + (float) $topup->amount;

            $topup->update([
                'status' => 'SUCCEEDED',
                'previous_amount' => number_format($previous, 2, '.', ''),
                'new_amount' => number_format($newAmount, 2, '.', ''),
                'external_txn_id' => $financialTransactionId ?: $topup->external_txn_id,
                'completed_at' => now(),
            ]);

            $voucher->update([
                'amount' => number_format($newAmount, 2, '.', ''),
                'topup_total_amount' => (float) $voucher->topup_total_amount
                    + (float) $topup->amount,
                'topup_count' => (int) $voucher->topup_count + 1,
                'last_topup_at' => now(),
                'balance_version' => (int) $voucher->balance_version + 1,
            ]);

            return [$topup->fresh(), true];
        });

        // Only a newly credited top-up generates an SMS notification.
        if ($newlyApplied) {
            SendVoucherTopupSms::dispatch($topup->id)->afterCommit();
        }

        return $topup;
    }

    public function markFailed(
        string $reference,
        string $reason
    ): ?CustomerVoucherTopup {
        return CustomerVoucherTopup::where('topup_reference', $reference)
            ->where('status', 'PENDING')
            ->update([
                'status' => 'FAILED',
                'failure_reason' => $reason,
            ])
            ? CustomerVoucherTopup::where('topup_reference', $reference)->first()
            : null;
    }
}
