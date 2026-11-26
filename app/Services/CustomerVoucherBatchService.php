<?php

namespace App\Services;

use App\Jobs\SendMoMoApiRequest;
use App\Jobs\InitiateAirtelVoucherBatchCollection;
use App\Jobs\CheckAirtelVoucherBatchStatus;
use App\Models\CustomerPaymentAttempt;
use App\Models\CustomerVoucher;
use App\Models\CustomerVoucherBatch;
use App\Models\CustomerVoucherBatchItem;
use App\Models\CustomerVoucherCategory;
use App\Models\Merchant;
use App\Models\Voucher;
use App\Models\VoucherCategory;
use App\Models\voucherValidity;
use App\Support\Msisdn;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerVoucherBatchService
{
    private const POLL_WINDOW_SECONDS = 180;

    public function __construct() {}

    public function quote($owner, array $input): array
    {
        $data = validator($input, [
            'idempotency_key' => 'required|uuid', 'payer_provider' => 'required|in:MTN,AIRTEL',
            'payer_msisdn' => 'required|string', 'voucher_amount' => 'required|integer|min:1|max:10000000',
            'voucher_validity_id' => 'required|integer', 'recipient_msisdns' => 'required|array|min:2|max:10',
            'recipient_msisdns.*' => 'required|string', 'voucher_type' => 'required|in:SINGLE,MULTIPLE',
            'categories' => 'required|array|min:1|max:5', 'categories.*.category_id' => 'required|integer',
            'categories.*.merchant_id' => 'nullable|string', 'merchant_id' => 'nullable|string', 'custom_message' => 'nullable|string|max:500',
        ])->validate();
        $this->validateOwner($owner);
        $payer = $this->normalizeNumber($data['payer_msisdn']);
        $primaryPayer = false;
        if (!empty($owner->msisdn)) {
            try {
                $primaryPayer = $this->normalizeNumber((string) $owner->msisdn) === $payer;
            } catch (\Throwable) {
                $primaryPayer = false;
            }
        }
        $linkedPayer = DB::table('linked_mobilemoney_numbers')
            ->where('customer_id', $owner->id)
            ->where('provider', $data['payer_provider'])
            ->where('msisdn', $payer)
            ->exists();
        if (!$primaryPayer && !$linkedPayer) {
            throw ValidationException::withMessages(['payer_msisdn' => 'Selected payer must be your login number or a linked Mobile Money account.']);
        }
        $recipients = array_map(fn ($n) => $this->normalizeNumber($n), $data['recipient_msisdns']);
        if (count(array_unique($recipients)) !== count($recipients)) throw ValidationException::withMessages(['recipient_msisdns' => 'Beneficiaries must be unique.']);
        $data['payer_msisdn'] = $payer; $data['recipient_msisdns'] = $recipients;
        $this->validateCatalog($data);
        $data['categories'] = array_values(array_map(fn ($c) => ['category_id' => (int) $c['category_id'], 'merchant_id' => trim((string) ($c['merchant_id'] ?? ''))], $data['categories']));
        $data['merchant_id'] = $data['merchant_id'] ?? '';
        if ($data['merchant_id'] === '') $data['merchant_id'] = null; 
        foreach ($data['categories'] as &$category) if ($category['merchant_id'] === $category['category_id'].'_TLM') $category['merchant_id'] = null;
        unset($category);
        usort($data['categories'], fn ($a, $b) => [$a['category_id'], $a['merchant_id'] ?? ''] <=> [$b['category_id'], $b['merchant_id'] ?? '']);
        $hash = hash('sha256', json_encode($data, JSON_UNESCAPED_SLASHES));

        return DB::transaction(function () use ($owner, $data, $hash): array {
            \App\Models\Customer::whereKey($owner->id)->lockForUpdate()->firstOrFail();

            $reconciliationCutoff = now()->subSeconds(self::POLL_WINDOW_SECONDS);

            // Pending batches block. Unknown batches block only during the
            // reconciliation window; stale unknown batches must not lock the customer.
            $activeBatch = CustomerVoucherBatch::where('customer_id', $owner->id)
                ->where(function ($query) use ($reconciliationCutoff) {
                    $query->where('state', 'pending')
                        ->orWhere(function ($unknown) use ($reconciliationCutoff) {
                            $unknown->where('state', 'unknown')
                                ->where('created_at', '>=', $reconciliationCutoff);
                        });
                })
                ->latest('id')->first();
            if ($activeBatch) return $this->batchResponse($activeBatch);

            $existing = CustomerVoucherBatch::where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->customer_id !== (int) $owner->id) abort(409, 'Idempotency key already belongs to another account.');
                if ($existing->payload_hash !== $hash) abort(409, 'Idempotency key already used with a different payload.');
                if ($existing->state === 'quoted') {
                    $token = (string) Str::uuid();
                    $existing->quote_token_hash = hash('sha256', $token);
                    $existing->quote_expires_at = now()->addMinutes(10);
                    $existing->save();
                    $amount = (int) $existing->voucher_amount;
                    $commission = (int) ceil(0.0 * $amount);
                    $collection = (int) ceil(0.035 * $amount);
                    $payout = (int) ceil(0.0 * $amount);
                    $fees = $this->roundFees($commission + $collection + $payout);
                    return $this->quoteResponse($existing, true, $token, [$commission, $collection, $payout, $fees]);
                }
                return $this->batchResponse($existing);
            }

            $amount = (int) $data['voucher_amount'];
            $commission = (int) ceil(0.0 * $amount);
            $collection = (int) ceil(0.035 * $amount);
            $payout = (int) ceil(0.0 * $amount);
            $fees = $this->roundFees($commission + $collection + $payout);
            $perVoucher = $amount + $fees;
            $expires = now()->addMinutes(10);
            $token = (string) Str::uuid();
            $batch = CustomerVoucherBatch::create([
                'customer_id' => $owner->id, 'idempotency_key' => $data['idempotency_key'], 'payload_hash' => $hash,
                'quote_token_hash' => hash('sha256', $token), 'quote_expires_at' => $expires, 'state' => 'quoted',
                'payer_provider' => $data['payer_provider'], 'payer_msisdn' => $data['payer_msisdn'], 'voucher_amount' => $data['voucher_amount'],
                'voucher_validity_id' => $data['voucher_validity_id'], 'voucher_type' => $data['voucher_type'], 'merchant_id' => $data['merchant_id'] ?: null,
                'custom_message' => $data['custom_message'] ?? null, 'categories' => $data['categories'], 'recipient_count' => count($data['recipient_msisdns']),
                'per_voucher_total' => $perVoucher, 'aggregate_amount' => $perVoucher * count($data['recipient_msisdns']), 'provider_reference' => (string) Str::uuid(),
            ]);
            foreach ($data['recipient_msisdns'] as $number) $batch->items()->create(['recipient_msisdn' => $number, 'state' => 'pending']);
            CustomerVoucherBatch::where('customer_id', $owner->id)->where('state', 'quoted')->where('id', '<>', $batch->id)
                ->update(['state' => 'expired', 'quote_token_hash' => null, 'quote_expires_at' => null]);

            return $this->quoteResponse($batch, false, $token, [$commission, $collection, $payout, $fees]);
        });
    }

    public function submit($owner, array $input): array
    {
        $v = validator($input, ['quote_token' => 'required|uuid', 'idempotency_key' => 'required|uuid'])->validate();
        $this->validateOwner($owner);
        $batch = CustomerVoucherBatch::where('customer_id', $owner->id)->where('idempotency_key', $v['idempotency_key'])->firstOrFail();
        if (!hash_equals((string) $batch->quote_token_hash, hash('sha256', $v['quote_token']))) abort(409, 'Quote token does not match.');
        if ($batch->state !== 'quoted') return $this->batchResponse($batch);
        if (!$batch->quote_expires_at || $batch->quote_expires_at->isPast()) abort(409, 'Quote expired; request a new quote.');
        $dispatch = false;
        $activeBatch = null;
        $attempt = DB::transaction(function () use ($batch, $owner, &$dispatch, &$activeBatch) {
            \App\Models\Customer::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $locked = CustomerVoucherBatch::whereKey($batch->id)->lockForUpdate()->first();
            if ($locked->state !== 'quoted') return null;
            $reconciliationCutoff = now()->subSeconds(self::POLL_WINDOW_SECONDS);

            // Do not permanently block new purchases on stale UNKNOWN batches.
            $activeBatch = CustomerVoucherBatch::where('customer_id', $owner->id)
                ->where('id', '<>', $locked->id)
                ->where(function ($query) use ($reconciliationCutoff) {
                    $query->where('state', 'pending')
                        ->orWhere(function ($unknown) use ($reconciliationCutoff) {
                            $unknown->where('state', 'unknown')
                                ->where('created_at', '>=', $reconciliationCutoff);
                        });
                })
                ->lockForUpdate()->first();
            if ($activeBatch) return null;
            $attempt = CustomerPaymentAttempt::create([
                'customer_id' => $locked->customer_id, 'owner_msisdn' => $this->ownerMsisdn($locked->customer_id),
                'attempt_reference' => $locked->provider_reference, 'idempotency_key' => $locked->idempotency_key,
                'amount' => (int) $locked->aggregate_amount, 'currency' => 'XAF', 'direction' => 'COLLECTION',
                'momo_provider' => $locked->payer_provider, 'status' => 'CREATED', 'poll_count' => 0,
                'requested_at' => now(),
            ]);
            $locked->payment_attempt_id = $attempt->id; $locked->state = 'pending'; $locked->save();
            $dispatch = true;
            return $attempt;
        });
        if ($activeBatch) return $this->batchResponse($activeBatch);
        if ($dispatch && $attempt) {
            if ($batch->payer_provider === 'MTN') {
                SendMoMoApiRequest::dispatch($batch->payer_msisdn, (string) (int) $batch->aggregate_amount, $batch->provider_reference, (int) $batch->id);
            } else InitiateAirtelVoucherBatchCollection::dispatch($batch->id);
        }
        return $this->batchResponse($batch->fresh());
    }

    public function status($owner, int $id): array
    {
        $this->validateOwner($owner);
        $batch = CustomerVoucherBatch::with('items')->where('customer_id', $owner->id)->findOrFail($id);
        $attempt = $batch->payment_attempt_id ? CustomerPaymentAttempt::find($batch->payment_attempt_id) : null;
        if (in_array($batch->state, ['pending', 'unknown'], true) && $attempt) {
            $status = strtoupper((string) $attempt->status);
            $withinWindow = $attempt->requested_at
                && $attempt->requested_at->diffInSeconds(now()) < self::POLL_WINDOW_SECONDS;
            if ($status === 'CREATED') {
                if ($batch->payer_provider === 'MTN') SendMoMoApiRequest::dispatch($batch->payer_msisdn, (string) (int) $batch->aggregate_amount, $batch->provider_reference, (int) $batch->id);
                else InitiateAirtelVoucherBatchCollection::dispatch($batch->id);
            } elseif ($status === 'INITIATING' && $withinWindow) {
                // Wait for the collection request to finish before querying its status.
            } elseif (in_array($status, ['INITIATING', 'PENDING', 'UNKNOWN'], true)) {
                if (in_array($status, ['INITIATING', 'PENDING'], true) && !$withinWindow) {
                    $this->markUnknownAfterWindow($batch->id);
                }
                if ($batch->payer_provider === 'MTN') \App\Jobs\CheckTransactionStatus::dispatch($batch->provider_reference);
                else CheckAirtelVoucherBatchStatus::dispatch($batch->id, true);
            }
        }
        $batch->refresh();
        $batch->load('items');
        return array_merge($this->batchResponse($batch), ['items' => $batch->items->map(fn ($i) => [
            'id' => $i->id, 'recipient_msisdn' => $i->recipient_msisdn, 'status' => $i->state,
            'voucher_id' => $i->customer_voucher_id,
            'voucher_code' => $i->state === 'issued' && $i->customer_voucher_id ? CustomerVoucher::whereKey($i->customer_voucher_id)->value('voucher_code') : null,
        ])->values()->all()]);
    }

    /** Validate MTN batch collection evidence before finalizing or issuing vouchers. */
    public function handleMtnProviderResult(string $reference, string $status, ?string $transactionId = null, ?string $safeReason = null, array $providerEvidence = []): void
    {
        $batch = CustomerVoucherBatch::where('provider_reference', $reference)->first();
        if (!$batch) return;

        try {
            $outcome = \App\Support\BulkCollectionStatus::fromProvider(
                $providerEvidence,
                (int) $batch->aggregate_amount,
                'XAF',
                (string) $batch->provider_reference
            );

            if ($outcome === 'confirmed') {
                $this->finalize($batch->id, true, $transactionId, $providerEvidence);
            } elseif ($outcome === 'failed') {
                $this->finalize($batch->id, false, null, [
                    'reason' => $safeReason,
                    'status' => strtoupper($status),
                ]);
            } elseif ($outcome === 'pending') {
                $this->recordPending($batch->id, $providerEvidence);
            } else {
                $this->markMtnReconciliationRequired($batch->id, $providerEvidence);
            }
        } catch (\Throwable $e) {
            Log::error('Voucher batch MTN status processing requires reconciliation', [
                'batch_id' => $batch->id,
                'exception_type' => get_class($e),
                'sql_state' => $e instanceof \Illuminate\Database\QueryException ? $e->getCode() : null,
                'exception_message' => $e->getMessage(),
            ]);

            $this->markMtnReconciliationRequired(
                $batch->id,
                ['status' => strtoupper($status), 'processing_error' => true]
            );
        }
    }

    /** Keep ambiguous or invalid MTN confirmation evidence from issuing vouchers. */
    private function markMtnReconciliationRequired(int $batchId, array $safeEvidence): void
    {
        DB::transaction(function () use ($batchId, $safeEvidence) {
            $batch = CustomerVoucherBatch::whereKey($batchId)->lockForUpdate()->first();

            if (!$batch || in_array($batch->state, ['issued', 'failed'], true)) {
                return;
            }

            $attempt = $batch->payment_attempt_id
                ? CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first()
                : null;

            $batch->state = 'unknown';
            $batch->save();

            if ($attempt && !in_array($attempt->status, ['SUCCEEDED', 'FAILED'], true)) {
                $attempt->status = 'UNKNOWN';
                $attempt->provider_response = $safeEvidence;
                $attempt->save();
            }
        });
    }

    public function handleAirtelResult(int $batchId, string $status, ?string $transactionId = null, array $safeResult = []): void
    {
        $s = strtoupper($status);
        if (in_array($s, ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'], true)) $this->finalize($batchId, true, $transactionId, $safeResult);
        elseif (in_array($s, ['FAILED', 'FAILURE', 'REJECTED'], true)) $this->finalize($batchId, false, null, $safeResult);
        else $this->recordPending($batchId, $safeResult);
    }

    /** Claim the one allowed Bulk MTN collection attempt. */
    public function claimMtnInitiation(int $batchId): bool
    {
        return DB::transaction(function () use ($batchId): bool {
            $batch = CustomerVoucherBatch::whereKey($batchId)->lockForUpdate()->first();
            if (!$batch || $batch->payer_provider !== 'MTN' || $batch->state !== 'pending' || !$batch->payment_attempt_id) return false;
            return DB::table('customer_payment_attempts')->where('id', $batch->payment_attempt_id)->where('status', 'CREATED')
                ->update(['status' => 'INITIATING', 'requested_at' => now(), 'updated_at' => now()]) === 1;
        });
    }

    public function mtnInitiationAccepted(int $batchId): void { $this->markMtnInitiationResult($batchId, false); }
    public function mtnInitiationAmbiguous(int $batchId): void { $this->markMtnInitiationResult($batchId, true); }

    private function markMtnInitiationResult(int $batchId, bool $ambiguous): void
    {
        DB::transaction(function () use ($batchId, $ambiguous) {
            $batch = CustomerVoucherBatch::whereKey($batchId)->lockForUpdate()->first();
            if (!$batch || in_array($batch->state, ['issued', 'failed'], true)) return;
            $attempt = $batch->payment_attempt_id ? CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first() : null;
            if (!$attempt || in_array($attempt->status, ['SUCCEEDED', 'FAILED'], true)) return;
            $attempt->status = $ambiguous ? 'UNKNOWN' : 'PENDING';
            $attempt->save();
            $batch->state = $ambiguous ? 'unknown' : 'pending';
            $batch->save();
        });
    }

    private function markUnknownAfterWindow(int $batchId): void
    {
        DB::transaction(function () use ($batchId) {
            $batch = CustomerVoucherBatch::whereKey($batchId)->lockForUpdate()->first();
            if (!$batch || in_array($batch->state, ['issued', 'failed'], true)) return;
            $attempt = $batch->payment_attempt_id ? CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first() : null;
            if (!$attempt || !$attempt->requested_at || $attempt->requested_at->diffInSeconds(now()) < self::POLL_WINDOW_SECONDS) return;
            if (in_array($attempt->status, ['INITIATING', 'PENDING'], true)) {
                $attempt->status = 'UNKNOWN'; $attempt->save();
                $batch->state = 'unknown'; $batch->save();
            }
        });
    }

    public function canAutomaticallyPollAirtel(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $batch = CustomerVoucherBatch::whereKey($id)->lockForUpdate()->first();
            if (!$batch || in_array($batch->state, ['issued', 'failed', 'unknown'], true)) return false;

            $attempt = $batch->payment_attempt_id
                ? CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first()
                : null;
            if (!$attempt || !$attempt->requested_at) {
                $batch->state = 'unknown';
                $batch->save();
                if ($attempt) {
                    $attempt->status = 'UNKNOWN';
                    $attempt->save();
                }
                return false;
            }

            if ($attempt->requested_at->diffInSeconds(now()) >= self::POLL_WINDOW_SECONDS) {
                $batch->state = 'unknown';
                $batch->save();
                $attempt->status = 'UNKNOWN';
                $attempt->save();
                return false;
            }

            return true;
        });
    }

    public function airtelResponseSummary($result, string $fallbackReference): array
    {
        $rawStatus = data_get($result, 'data.transaction.status')
            ?: data_get($result, 'provider_status');
        $rawMessage = data_get($result, 'data.transaction.message')
            ?: data_get($result, 'status.message')
            ?: 'Airtel did not provide a transaction message.';
        $rawTransactionId = data_get($result, 'data.transaction.airtel_money_id')
            ?: data_get($result, 'data.transaction.id')
            ?: data_get($result, 'provider_transaction_id')
            ?: data_get($result, 'transaction_id')
            ?: data_get($result, 'airtel_transaction_id')
            ?: $fallbackReference;

        return [
            'transaction_id' => is_scalar($rawTransactionId)
                ? substr((string) $rawTransactionId, 0, 64)
                : $fallbackReference,
            'safe_result' => [
                'provider_status' => is_scalar($rawStatus) ? substr((string) $rawStatus, 0, 32) : '',
                'provider_message' => is_scalar($rawMessage)
                    ? substr((string) $rawMessage, 0, 200)
                    : 'Airtel did not provide a transaction message.',
            ],
        ];
    }

    private function finalize(int $id, bool $success, ?string $transactionId, array $safeResponse): void
    {
        DB::transaction(function () use ($id, $success, $transactionId, $safeResponse) {
            $batch = CustomerVoucherBatch::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($batch->state === 'issued' || $batch->state === 'failed') return;
            $attempt = CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first();
            if (!$success) {
                $batch->state = 'failed'; $batch->save();
                $rawReason = $safeResponse['provider_message'] ?? $safeResponse['reason'] ?? null;
                $failureReason = is_scalar($rawReason) && trim((string) $rawReason) !== ''
                    ? substr((string) $rawReason, 0, 160)
                    : 'Provider reported definitive failure';
                if ($attempt) { $attempt->status = 'FAILED'; $attempt->failure_reason = $failureReason; if ($transactionId) $attempt->provider_transaction_id = $transactionId; $attempt->provider_response = $safeResponse; $attempt->completed_at = now(); $attempt->save(); }
                $batch->items()->update(['state' => 'failed']); return;
            }
            $validity = voucherValidity::findOrFail($batch->voucher_validity_id);
            $expires = Carbon::now()->addDays((int) $validity->no_of_days);
            $categories = collect($batch->categories);
            foreach ($batch->items as $item) {
                $first = $categories->first();
                $firstCategory = VoucherCategory::find($first['category_id'] ?? null);
                if (!$firstCategory) throw new \RuntimeException('Voucher category mapping unavailable.');
                $merchant = $this->isWildcard($first['merchant_id'] ?? null) ? null : Merchant::find($first['merchant_id']);
                $code = $this->uniqueVoucherCode();
                $voucher = new CustomerVoucher();
                $voucher->forceFill([
                    'customer_name' => $this->customerName($batch->customer_id),
                    'receiver_msisdn' => $item->recipient_msisdn, 'voucher_name' => $firstCategory->category_name ?? 'Voucher',
                    'coupon_name' => $firstCategory->coupon_name ?? null, 'voucher_id' => $firstCategory->id, 'voucher_code' => $code,
                    'amount' => $batch->voucher_amount, 'initial_amount' => $batch->voucher_amount, 'topup_total_amount' => 0,
                    'topup_count' => 0, 'balance_version' => 1, 'payment_method' => 'MobileMoney',
                    'payment_provider' => $batch->payer_provider === 'AIRTEL' ? 'Airtel Money CongoBrazzaville' : 'MTN CongoBrazzaville',
                    'external_txn_id' => $transactionId ?: $batch->provider_reference, 'transaction_status' => 'SUCCESS',
                    'airtel_transaction_id' => $batch->payer_provider === 'AIRTEL' ? ($transactionId ?: $batch->provider_reference) : null,
                    'airtel_status_code' => $batch->payer_provider === 'AIRTEL' ? (($safeResponse['provider_status'] ?? '') ?: 'TS') : null,
                    'airtel_status_message' => $batch->payer_provider === 'AIRTEL' ? (($safeResponse['provider_message'] ?? '') ?: 'Transaction Successful') : null,
                    'airtel_initiated_at' => $batch->payer_provider === 'AIRTEL' ? $attempt?->requested_at : null,
                    'airtel_deadline_at' => $batch->payer_provider === 'AIRTEL' && $attempt?->requested_at ? $attempt->requested_at->copy()->addSeconds(self::POLL_WINDOW_SECONDS) : null,
                    'airtel_last_checked_at' => $batch->payer_provider === 'AIRTEL' ? now() : null,
                    'airtel_poll_count' => $batch->payer_provider === 'AIRTEL' ? (int) ($attempt?->poll_count ?? 0) : 0,
                    'status' => 'active', 'current_state' => 'active', 'availability_status' => 'ACTIVE',
                    'merchant_locked' => $this->isWildcard($first['merchant_id'] ?? null) ? 'false' : 'true', 'locked_merchant_id' => $this->isWildcard($first['merchant_id'] ?? null) ? null : (int) $first['merchant_id'], 'merchant_name' => $this->isWildcard($first['merchant_id'] ?? null) ? 'Tous Les Marchands' : $merchant?->merchant_name, 'merchant_id' => $this->isWildcard($first['merchant_id'] ?? null) ? null : $first['merchant_id'],
                    'voucher_expiry_date' => $expires, 'sender_msisdn' => $batch->payer_msisdn, 'status_message' => 'Paiement reçu; voucher approuvé',
                    'commission_fees' => (int) ceil(0 * $batch->voucher_amount), 'wallet_collection_fees' => (int) ceil(.035 * $batch->voucher_amount), 'wallet_payout_fees' => 0,
                    'total_fees' => $this->roundFees((int) ceil(.035 * $batch->voucher_amount)), 'voucher_type' => $batch->voucher_type,
                    'session_identifier' => (string) \Illuminate\Support\Str::uuid(), 'journey_identifier' => (string) \Illuminate\Support\Str::uuid(),
                    'custom_message' => $batch->custom_message, 'schedule_enabled' => false, 'activated_at' => now()->utc(),
                ])->save();
                foreach ($categories as $cat) {
                    $c = VoucherCategory::find($cat['category_id']);
                    $wildcard = $this->isWildcard($cat['merchant_id'] ?? null);
                    $m = $wildcard ? null : Merchant::find($cat['merchant_id']);
                    $pivotMerchantName = $batch->voucher_type === 'SINGLE'
                        ? $voucher->merchant_name
                        : ($wildcard ? null : $m?->merchant_name);
                    CustomerVoucherCategory::create(['customer_voucher_id' => $voucher->id, 'category_id' => $cat['category_id'], 'category_name' => $c?->category_name, 'merchant_id' => $wildcard ? null : $m?->id, 'merchant_name' => $pivotMerchantName]);
                }
                DB::table('customer_voucher_app_owners')->insert(['customer_id' => $batch->customer_id, 'customer_voucher_id' => $voucher->id, 'owner_msisdn' => $this->ownerMsisdn($batch->customer_id), 'payer_msisdn' => $batch->payer_msisdn, 'provider' => $batch->payer_provider, 'created_at' => now(), 'updated_at' => now()]);
                $item->state = 'issued'; $item->customer_voucher_id = $voucher->id; $item->save();
                $notification = \App\Models\CustomerVoucherBatchSmsNotification::firstOrCreate(
                    ['notification_key' => 'receiver:voucher:'.$voucher->id],
                    [
                        'batch_id' => $batch->id,
                        'customer_voucher_id' => $voucher->id,
                        'recipient_type' => 'receiver',
                        'recipient_msisdn' => $voucher->receiver_msisdn,
                        'status' => 'queued',
                    ]
                );

                DB::afterCommit(fn () => $this->dispatchGroupVoucherSms($notification->id));
            }
            $batch->state = 'issued'; $batch->save();
            $senderNotification = \App\Models\CustomerVoucherBatchSmsNotification::firstOrCreate(
                ['notification_key' => 'sender:batch:'.$batch->id],
                [
                    'batch_id' => $batch->id,
                    'customer_voucher_id' => null,
                    'recipient_type' => 'sender',
                    'recipient_msisdn' => $batch->payer_msisdn,
                    'status' => 'queued',
                ]
            );

            DB::afterCommit(fn () => $this->dispatchGroupVoucherSms($senderNotification->id));
            if ($attempt) { $attempt->status = 'SUCCEEDED'; $attempt->provider_transaction_id = $transactionId; $attempt->provider_response = $safeResponse; $attempt->completed_at = now(); $attempt->save(); }
        });
    }

    private function recordPending(int $id, array $safe): void
    {
        $shouldSchedule = false;
        $reference = null;
        DB::transaction(function () use ($id, $safe, &$shouldSchedule, &$reference) {
            $batch = CustomerVoucherBatch::whereKey($id)->lockForUpdate()->first();
            if (!$batch || in_array($batch->state, ['issued', 'failed', 'unknown'], true)) return;

            $attempt = $batch->payment_attempt_id
                ? CustomerPaymentAttempt::whereKey($batch->payment_attempt_id)->lockForUpdate()->first()
                : null;
            if ($attempt) {
                $attempt->poll_count = (int) $attempt->poll_count + 1;
                $attempt->provider_response = $safe;
                if (in_array($batch->payer_provider, ['MTN', 'AIRTEL'], true)
                    && $attempt->requested_at
                    && $attempt->requested_at->diffInSeconds(now()) >= self::POLL_WINDOW_SECONDS) {
                    $batch->state = 'unknown';
                    $attempt->status = 'UNKNOWN';
                } else {
                    $batch->state = 'pending';
                    $attempt->status = 'PENDING';
                    if ($batch->payer_provider === 'MTN' && (!$attempt->requested_at || $attempt->requested_at->diffInSeconds(now()) < self::POLL_WINDOW_SECONDS)) {
                        $shouldSchedule = true;
                        $reference = $batch->provider_reference;
                    }
                }
                $attempt->save();
            } else {
                $batch->state = 'unknown';
            }
            $batch->save();
        });

        if ($shouldSchedule && $reference) {
            \App\Jobs\CheckTransactionStatus::dispatch($reference)->delay(now()->addSeconds(30));
        }
    }

    private function validateCatalog(array $d): void
    {
        $categoryIds = array_map(fn ($category) => (int) $category['category_id'], $d['categories']);
        if (count(array_unique($categoryIds)) !== count($categoryIds)) throw ValidationException::withMessages(['categories' => 'Categories must be unique.']);
        if ($d['voucher_type'] === 'SINGLE' && count($d['categories']) !== 1) throw ValidationException::withMessages(['categories' => 'SINGLE requires one category.']);
        if ($d['voucher_type'] === 'MULTIPLE' && (count($d['categories']) < 2 || count($d['categories']) > 5)) throw ValidationException::withMessages(['categories' => 'MULTIPLE requires 2–5 categories.']);
        if (!voucherValidity::whereKey($d['voucher_validity_id'])->exists()) throw ValidationException::withMessages(['voucher_validity_id' => 'Invalid validity.']);
        foreach ($d['categories'] as $c) {
            if (!VoucherCategory::whereKey($c['category_id'])->exists()) throw ValidationException::withMessages(['categories' => 'Invalid category.']);
            $merchantId = trim((string) ($c['merchant_id'] ?? ''));
            if ($merchantId === $c['category_id'].'_TLM') continue;
            if ($merchantId === '') throw ValidationException::withMessages(['categories' => 'Select a merchant or the category-specific all-merchants option.']);
            $mappedVoucherIds = DB::table('merchant_voucher_categories')->where('voucher_id', $c['category_id'])->pluck('merchant_id');
            if (!$mappedVoucherIds->contains($merchantId) || !Merchant::whereKey($merchantId)->exists()) throw ValidationException::withMessages(['categories' => 'Invalid category/merchant combination.']);
        }
    }
    private function isWildcard($merchantId): bool { return empty($merchantId) || (is_string($merchantId) && str_ends_with($merchantId, '_TLM')); }
    private function validateOwner($owner): void { if (!$owner || !$owner->id) abort(401); }
    private function normalizeNumber(string $n): string
    {
        try {
            return Msisdn::normalize($n);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['msisdn' => 'Invalid Congo mobile number.']);
        }
    }
    private function roundFees(int $n): int { $r = $n % 10; return $r <= 2 ? $n - $r : ($r <= 7 ? $n - $r + 5 : $n - $r + 10); }
    private function quoteResponse(CustomerVoucherBatch $b, bool $reuse, ?string $token = null, ?array $f = null): array
    {
        $commission = $f[0] ?? 0;
        $collection = $f[1] ?? (int) ceil(.035 * $b->voucher_amount);
        $payout = $f[2] ?? 0;
        $fees = $f[3] ?? ((int) $b->per_voucher_total - (int) $b->voucher_amount);
        $expires = $b->quote_expires_at?->toISOString();

        return [
            'quote_token' => $token,
            'quote_expires_at' => $expires,
            'expires_at' => $expires,
            'recipient_count' => (int) $b->recipient_count,
            'voucher_amount' => (int) $b->voucher_amount,
            'fees_per_voucher' => [
                'commission_fees' => $commission,
                'wallet_collection_fees' => $collection,
                'wallet_payout_fees' => $payout,
                'rounding_adjustment' => $fees - ($commission + $collection + $payout),
                'total_fees' => $fees,
            ],
            'per_voucher_total' => (int) $b->per_voucher_total,
            'subtotal' => (int) $b->voucher_amount * (int) $b->recipient_count,
            'total_fees' => (int) $fees * (int) $b->recipient_count,
            'total_amount' => (int) $b->aggregate_amount,
        ];
    }

    private function batchResponse(CustomerVoucherBatch $b): array
    {
        $issuedCount = $b->items()->where('state', 'issued')->count();
        $failureReason = $b->payment_attempt_id
            ? CustomerPaymentAttempt::whereKey($b->payment_attempt_id)->value('failure_reason')
            : null;
        $state = (string) $b->state;
        $paymentStatus = match ($state) {
            'issued' => 'SUCCESSFUL',
            'failed' => 'FAILED',
            'pending' => 'PENDING',
            'unknown' => 'UNKNOWN',
            default => strtoupper($state),
        };

        return ['batch' => [
            'id' => $b->id,
            'state' => $state,
            'status' => $paymentStatus,
            'payment_status' => $paymentStatus,
            'aggregate_amount' => (int) $b->aggregate_amount,
            'recipient_count' => (int) $b->recipient_count,
            'issued_vouchers_count' => $issuedCount,
            'failure_reason' => $failureReason,
            'created_at' => $b->created_at?->toISOString(),
        ]];
    }
    private function uniqueVoucherCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (CustomerVoucher::where('voucher_code', $code)->exists());

        return $code;
    }
    private function ownerMsisdn(int $id): string { return (string) DB::table('customers')->where('id',$id)->value('msisdn'); }
    private function customerName(int $id): string { return trim((string)DB::table('customers')->where('id',$id)->selectRaw("CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) as n")->value('n')); }
    private function dispatchGroupVoucherSms(int $notificationId): void
    {
        try {
            \App\Jobs\SendCustomerVoucherBatchSmsNotification::dispatch($notificationId);
        } catch (\Throwable $e) {
            Log::warning('Group Voucher SMS dispatch failed', [
                'notification_id' => $notificationId,
                'exception_type' => get_class($e),
            ]);
        }
    }
}
