<?php

namespace App\Services;

use App\Models\CustomerBill;
use App\Models\CustomerInvoice;
use App\Models\CustomerPaymentAttempt;
use App\Models\CustomerPaymentSchedule;
use App\Support\Msisdn;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerBillingService
{
    /**
     * Create a bill owned by the supplied account holder.
     */
    public function createBill(array $data): CustomerBill
    {
        $ownerMsisdn = Msisdn::normalize((string) ($data['owner_msisdn'] ?? ''));
        $amount = $this->positiveAmount($data['amount'] ?? null);
        $dueDate = $this->dateValue($data['due_date'] ?? null, 'due_date');
        $frequency = $this->frequency($data['recurrence_frequency'] ?? 'oneOff');
        $interval = $this->interval($data['recurrence_interval'] ?? 1);

        return DB::transaction(function () use ($data, $ownerMsisdn, $amount, $dueDate, $frequency, $interval): CustomerBill {
            $bill = CustomerBill::create([
                'customer_id' => $data['customer_id'] ?? null,
                'owner_msisdn' => $ownerMsisdn,
                'biller_name' => trim((string) ($data['biller_name'] ?? '')),
                'bill_category' => $data['bill_category'] ?? 'other',
                'account_reference' => $data['account_reference'] ?? null,
                'amount' => $amount,
                'currency' => strtoupper((string) ($data['currency'] ?? 'XAF')),
                'due_date' => $dueDate,
                'recurrence_frequency' => $frequency,
                'recurrence_interval' => $interval,
                'next_due_date' => $dueDate,
                'payment_mode' => $this->paymentMode($data['payment_mode'] ?? 'PROMPT'),
                'reminder_mode' => $data['reminder_mode'] ?? 'beforeAndOnDueDate',
                'scheduled_payment_at' => $this->nullableDate($data['scheduled_payment_at'] ?? null),
                'timezone' => $data['timezone'] ?? 'Africa/Brazzaville',
                'momo_provider' => $this->provider($data['momo_provider'] ?? null),
                'status' => 'UPCOMING',
                'is_active' => true,
                'notes' => $data['notes'] ?? null,
                'metadata' => $data['metadata'] ?? null,
            ]);

            return $bill->fresh();
        });
    }

    /**
     * Update payment settings for a bill after ownership is verified.
     */
    public function configureBillPayment(CustomerBill $bill, array $data, string $ownerMsisdn): CustomerBill
    {
        $this->assertBillOwner($bill, $ownerMsisdn);
        $paymentMode = $this->paymentMode($data['payment_mode'] ?? $bill->payment_mode);
        $provider = $this->provider($data['momo_provider'] ?? $bill->momo_provider);

        return DB::transaction(function () use ($bill, $data, $paymentMode, $provider): CustomerBill {
            $locked = CustomerBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $locked->fill([
                'payment_mode' => $paymentMode,
                'reminder_mode' => $data['reminder_mode'] ?? $locked->reminder_mode,
                'scheduled_payment_at' => array_key_exists('scheduled_payment_at', $data)
                    ? $this->nullableDate($data['scheduled_payment_at'])
                    : $locked->scheduled_payment_at,
                'momo_provider' => $provider,
                'timezone' => $data['timezone'] ?? $locked->timezone,
            ]);
            $locked->save();
            return $locked->fresh();
        });
    }

    /**
     * Create an invoice. The controller must supply issuer_msisdn and payer_msisdn
     * according to the server-derived direction; this service normalizes both.
     */
    public function createInvoice(array $data): CustomerInvoice
    {
        $creatorMsisdn = Msisdn::normalize((string) ($data['creator_msisdn'] ?? ''));
        $issuerMsisdn = Msisdn::normalize((string) ($data['issuer_msisdn'] ?? ''));
        $payerMsisdn = Msisdn::normalize((string) ($data['payer_msisdn'] ?? ''));
        $amount = $this->positiveAmount($data['amount'] ?? null);
        $dueDate = $this->dateValue($data['due_date'] ?? null, 'due_date');

        if ($issuerMsisdn === $payerMsisdn) {
            throw ValidationException::withMessages([
                'payer_msisdn' => 'The issuer and payer must be different accounts.',
            ]);
        }

        return DB::transaction(function () use ($data, $creatorMsisdn, $issuerMsisdn, $payerMsisdn, $amount, $dueDate): CustomerInvoice {
            $invoice = CustomerInvoice::create([
                'invoice_number' => $data['invoice_number'] ?? null,
                'creator_customer_id' => $data['creator_customer_id'] ?? null,
                'creator_msisdn' => $creatorMsisdn,
                'issuer_customer_id' => $data['issuer_customer_id'] ?? null,
                'issuer_msisdn' => $issuerMsisdn,
                'payer_customer_id' => $data['payer_customer_id'] ?? null,
                'payer_msisdn' => $payerMsisdn,
                'counterparty_name' => trim((string) ($data['counterparty_name'] ?? '')),
                'amount' => $amount,
                'amount_paid' => 0,
                'currency' => strtoupper((string) ($data['currency'] ?? 'XAF')),
                'issued_at' => $this->nullableDate($data['issued_at'] ?? null) ?? now(),
                'due_date' => $dueDate,
                'recurrence_frequency' => $this->frequency($data['recurrence_frequency'] ?? 'oneOff'),
                'recurrence_interval' => $this->interval($data['recurrence_interval'] ?? 1),
                'next_due_date' => $dueDate,
                'payment_mode' => $this->paymentMode($data['payment_mode'] ?? 'PROMPT'),
                'reminder_mode' => $data['reminder_mode'] ?? 'beforeAndOnDueDate',
                'scheduled_payment_at' => $this->nullableDate($data['scheduled_payment_at'] ?? null),
                'timezone' => $data['timezone'] ?? 'Africa/Brazzaville',
                'status' => $data['status'] ?? 'SENT',
                'description' => $data['description'] ?? null,
                'share_token' => $data['share_token'] ?? null,
                'metadata' => $data['metadata'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);

            return $invoice->fresh();
        });
    }

    /** Update invoice payment settings; only the payer may configure payment. */
    public function configureInvoicePayment(CustomerInvoice $invoice, array $data, string $payerMsisdn): CustomerInvoice
    {
        $this->assertInvoicePayer($invoice, $payerMsisdn);
        $paymentMode = $this->paymentMode($data['payment_mode'] ?? $invoice->payment_mode);

        return DB::transaction(function () use ($invoice, $data, $paymentMode): CustomerInvoice {
            $locked = CustomerInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $locked->fill([
                'payment_mode' => $paymentMode,
                'reminder_mode' => $data['reminder_mode'] ?? $locked->reminder_mode,
                'scheduled_payment_at' => array_key_exists('scheduled_payment_at', $data)
                    ? $this->nullableDate($data['scheduled_payment_at'])
                    : $locked->scheduled_payment_at,
                'timezone' => $data['timezone'] ?? $locked->timezone,
            ]);
            $locked->save();
            return $locked->fresh();
        });
    }

    /**
     * Create exactly one pending attempt for a bill or invoice.
     *
     * Pass a deterministic idempotency_key for user initiated retries or scheduled
     * runs. A unique-key race is handled by returning the already-created attempt.
     */
    public function createPaymentAttempt(
        CustomerBill|CustomerInvoice $source,
        ?CustomerPaymentSchedule $schedule = null,
        ?string $idempotencyKey = null,
        ?string $provider = null,
    ): CustomerPaymentAttempt {
        return DB::transaction(function () use ($source, $schedule, $idempotencyKey, $provider): CustomerPaymentAttempt {
            $lockedSource = $this->lockSource($source);
            $this->assertSourcePayable($lockedSource);

            $ownerMsisdn = $lockedSource instanceof CustomerBill
                ? $lockedSource->owner_msisdn
                : $lockedSource->payer_msisdn;
            $sourceKey = $lockedSource instanceof CustomerBill
                ? 'bill:' . $lockedSource->id
                : 'invoice:' . $lockedSource->id;
            $runKey = $schedule?->next_run_at
                ? Carbon::parse($schedule->next_run_at)->utc()->format('YmdHis')
                : now()->utc()->format('YmdHis');
            $key = $idempotencyKey ?: $sourceKey . ':run:' . $runKey;

            $existing = CustomerPaymentAttempt::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }

            $attempt = new CustomerPaymentAttempt([
                'customer_id' => $lockedSource instanceof CustomerBill
                    ? $lockedSource->customer_id
                    : $lockedSource->payer_customer_id,
                'owner_msisdn' => Msisdn::normalize((string) $ownerMsisdn),
                'bill_id' => $lockedSource instanceof CustomerBill ? $lockedSource->id : null,
                'invoice_id' => $lockedSource instanceof CustomerInvoice ? $lockedSource->id : null,
                'schedule_id' => $schedule?->id,
                'attempt_reference' => (string) Str::uuid(),
                'idempotency_key' => $key,
                'amount' => $lockedSource instanceof CustomerInvoice
                    ? $lockedSource->remainingAmount()
                    : $lockedSource->amount,
                'currency' => $lockedSource->currency,
                'direction' => 'OUT',
                'momo_provider' => $provider
                    ? $this->provider($provider)
                    : ($lockedSource instanceof CustomerBill ? $lockedSource->momo_provider : null),
                'status' => 'CREATED',
                'poll_count' => 0,
            ]);
            $attempt->save();

            return $attempt->fresh();
        });
    }

    /** Mark an attempt as accepted/pending after the provider initiation call. */
    public function markAttemptPending(CustomerPaymentAttempt|int $attempt, array $providerData = []): CustomerPaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $providerData): CustomerPaymentAttempt {
            $locked = $this->lockedAttempt($attempt);
            if ($this->isTerminal($locked->status)) return $locked;

            $locked->forceFill([
                'status' => 'PENDING',
                'provider_transaction_id' => data_get($providerData, 'transaction_id', $locked->provider_transaction_id),
                'provider_response' => $providerData ?: $locked->provider_response,
                'requested_at' => $locked->requested_at ?: now(),
            ])->save();
            return $locked->fresh();
        });
    }

    /** Finalize a successful provider status exactly once. */
    public function markAttemptSuccessful(CustomerPaymentAttempt|int $attempt, array $providerData = []): CustomerPaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $providerData): CustomerPaymentAttempt {
            $lockedAttempt = $this->lockedAttempt($attempt);
            if ($this->isTerminal($lockedAttempt->status)) return $lockedAttempt;

            $lockedAttempt->forceFill([
                'status' => 'SUCCEEDED',
                'provider_transaction_id' => data_get($providerData, 'transaction_id', $lockedAttempt->provider_transaction_id),
                'provider_response' => $providerData ?: $lockedAttempt->provider_response,
                'completed_at' => now(),
            ])->save();

            if ($lockedAttempt->bill_id) {
                $bill = CustomerBill::query()->whereKey($lockedAttempt->bill_id)->lockForUpdate()->firstOrFail();
                $bill->forceFill([
                    'status' => $bill->recurrence_frequency === 'oneOff' ? 'PAID' : 'PAID',
                    'last_paid_at' => now(),
                ])->save();
                $this->advanceRecurringSource($bill);
            }

            if ($lockedAttempt->invoice_id) {
                $invoice = CustomerInvoice::query()->whereKey($lockedAttempt->invoice_id)->lockForUpdate()->firstOrFail();
                $newPaid = min((float) $invoice->amount, (float) $invoice->amount_paid + (float) $lockedAttempt->amount);
                $fullyPaid = $newPaid >= (float) $invoice->amount;
                $isRecurring = !in_array(strtolower((string) $invoice->recurrence_frequency), ['oneoff', 'one_off', 'once'], true);

                if ($fullyPaid && $isRecurring) {
                    // A recurring invoice begins a fresh balance period after success.
                    $invoice->forceFill([
                        'amount_paid' => 0,
                        'status' => 'UPCOMING',
                        'paid_at' => now(),
                    ])->save();
                    $this->advanceRecurringSource($invoice);
                } else {
                    $invoice->forceFill([
                        'amount_paid' => $newPaid,
                        'status' => $fullyPaid ? 'PAID' : 'PARTIALLY_PAID',
                        'paid_at' => $fullyPaid ? now() : null,
                    ])->save();
                }
            }

            return $lockedAttempt->fresh();
        });
    }

    /** Finalize a failed provider status without changing the source balance. */
    public function markAttemptFailed(
        CustomerPaymentAttempt|int $attempt,
        string $reason,
        array $providerData = [],
    ): CustomerPaymentAttempt {
        return DB::transaction(function () use ($attempt, $reason, $providerData): CustomerPaymentAttempt {
            $locked = $this->lockedAttempt($attempt);
            if ($this->isTerminal($locked->status)) return $locked;

            $locked->forceFill([
                'status' => 'FAILED',
                'failure_reason' => trim($reason) ?: 'Payment failed',
                'provider_response' => $providerData ?: $locked->provider_response,
                'completed_at' => now(),
            ])->save();
            return $locked->fresh();
        });
    }

    /** Mark an attempt as timed out; it remains unpaid and requires a new retry key. */
    public function markAttemptTimedOut(CustomerPaymentAttempt|int $attempt, string $reason = 'Payment status polling timed out'): CustomerPaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $reason): CustomerPaymentAttempt {
            $locked = $this->lockedAttempt($attempt);
            if ($this->isTerminal($locked->status)) return $locked;
            $locked->forceFill([
                'status' => 'TIMEOUT',
                'failure_reason' => $reason,
                'completed_at' => now(),
            ])->save();
            return $locked->fresh();
        });
    }

    /** Advance a recurring source only after a successful finalization. */
    public function advanceRecurringSource(CustomerBill|CustomerInvoice $source): void
    {
        $frequency = (string) $source->recurrence_frequency;
        if (in_array(strtolower($frequency), ['oneoff', 'one_off', 'once'], true)) {
            return;
        }

        $previousDue = Carbon::parse($source->next_due_date ?: $source->due_date);
        $nextDue = $this->nextOccurrence($previousDue, $frequency, (int) $source->recurrence_interval);
        $source->forceFill([
            'due_date' => $nextDue,
            'next_due_date' => $nextDue,
            'status' => 'UPCOMING',
        ])->save();

        $source->paymentSchedules()->update([
            'next_run_at' => $nextDue,
            'status' => 'ACTIVE',
            'last_run_at' => now(),
        ]);
    }

    private function lockSource(CustomerBill|CustomerInvoice $source): CustomerBill|CustomerInvoice
    {
        $class = $source instanceof CustomerBill ? CustomerBill::class : CustomerInvoice::class;
        return $class::query()->whereKey($source->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockedAttempt(CustomerPaymentAttempt|int $attempt): CustomerPaymentAttempt
    {
        $id = $attempt instanceof CustomerPaymentAttempt ? $attempt->getKey() : $attempt;
        return CustomerPaymentAttempt::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function assertBillOwner(CustomerBill $bill, string $msisdn): void
    {
        if (Msisdn::normalize($bill->owner_msisdn) !== Msisdn::normalize($msisdn)) {
            throw new AuthorizationException('You are not authorized to manage this bill.');
        }
    }

    private function assertInvoicePayer(CustomerInvoice $invoice, string $msisdn): void
    {
        if (Msisdn::normalize($invoice->payer_msisdn) !== Msisdn::normalize($msisdn)) {
            throw new AuthorizationException('Only the invoice payer can configure payment.');
        }
    }

    private function assertSourcePayable(CustomerBill|CustomerInvoice $source): void
    {
        if ($source instanceof CustomerBill && !$source->is_active) {
            throw ValidationException::withMessages(['status' => 'This payment source is inactive.']);
        }
        if ($source instanceof CustomerInvoice && $source->remainingAmount() <= 0) {
            throw ValidationException::withMessages(['amount' => 'This invoice has no remaining balance.']);
        }
        if (in_array(strtoupper((string) $source->status), ['PAID', 'CANCELED', 'CANCELLED'], true)) {
            throw ValidationException::withMessages(['status' => 'This payment source is not payable.']);
        }
    }

    private function isTerminal(?string $status): bool
    {
        return in_array(strtoupper((string) $status), ['SUCCEEDED', 'SUCCESSFUL', 'FAILED', 'CANCELED', 'CANCELLED', 'TIMEOUT', 'TIMED_OUT'], true);
    }

    private function nextOccurrence(Carbon $previous, string $frequency, int $interval): Carbon
    {
        return match (strtolower($frequency)) {
            'weekly' => $previous->copy()->addWeeks($interval),
            'monthly' => $previous->copy()->addMonthsNoOverflow($interval),
            'quarterly' => $previous->copy()->addMonthsNoOverflow(3 * $interval),
            'yearly', 'annual' => $previous->copy()->addYearsNoOverflow($interval),
            default => $previous->copy(),
        };
    }

    private function positiveAmount(mixed $amount): float
    {
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        return round((float) $amount, 2);
    }

    private function dateValue(mixed $value, string $field): Carbon
    {
        $date = $this->nullableDate($value);
        if (!$date) {
            throw ValidationException::withMessages([$field => 'A valid date is required.']);
        }
        return $date;
    }

    private function nullableDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') return null;
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => 'Invalid date value.']);
        }
    }

    private function interval(mixed $interval): int
    {
        $value = filter_var($interval, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 365) {
            throw ValidationException::withMessages(['recurrence_interval' => 'Interval must be between 1 and 365.']);
        }
        return $value;
    }

    private function frequency(mixed $frequency): string
    {
        $value = strtolower(trim((string) $frequency));
        $allowed = ['oneoff', 'weekly', 'monthly', 'quarterly', 'yearly', 'annual'];
        if (!in_array($value, $allowed, true)) {
            throw ValidationException::withMessages(['recurrence_frequency' => 'Unsupported recurrence frequency.']);
        }
        return $value === 'annual' ? 'yearly' : $value;
    }

    private function paymentMode(mixed $mode): string
    {
        $value = strtoupper(trim((string) $mode));
        if (!in_array($value, ['PROMPT', 'AUTOMATIC'], true)) {
            throw ValidationException::withMessages(['payment_mode' => 'Payment mode must be PROMPT or AUTOMATIC.']);
        }
        return $value;
    }

    private function provider(mixed $provider): ?string
    {
        if ($provider === null || trim((string) $provider) === '') return null;
        $value = strtoupper(trim((string) $provider));
        if (!in_array($value, ['MTN', 'AIRTEL'], true)) {
            throw ValidationException::withMessages(['momo_provider' => 'Provider must be MTN or AIRTEL.']);
        }
        return $value;
    }
}

// End of file
