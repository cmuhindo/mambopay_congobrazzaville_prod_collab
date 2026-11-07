<?php

namespace App\Services\Bulk;

use App\Models\BulkOrder;
use App\Models\BulkOrderItem;
use App\Models\BulkOrderPayment;
use App\Models\Customer;
use App\Support\BulkCollectionStatus;
use App\Support\BulkFeePolicy;
use App\Support\BulkPurchaseAuthorizer;
use App\Support\CongoMsisdn;
use App\Support\XafAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * One corporate MTN collection per bulk order. Provider acceptance is pending,
 * never paid; fulfilment is invoked only after a verified successful status.
 */
final class BulkOrderPaymentService
{
    public const CODE_FEE_UNAPPROVED = 'BULK_FEE_UNAPPROVED';
    public const CODE_NOT_PAYABLE = 'BULK_ORDER_NOT_PAYABLE';

    public function assess(Customer $customer, int $orderId): array
    {
        $denied = $this->deny($customer);
        if ($denied !== null) {
            return $denied;
        }

        $order = BulkOrder::query()->where('customer_id', $customer->id)
            ->whereKey($orderId)->with('items')->first();

        if ($order === null) {
            return $this->result(404, 'NOT_FOUND', 'Bulk order not found.', []);
        }

        // Prefer a verified successful attempt; otherwise display the newest attempt.
        $payment = BulkOrderPayment::query()->where('bulk_order_id', $order->id)
            ->where('state', BulkOrderPayment::CONFIRMED)->orderByDesc('id')->first();
        if ($payment === null) {
            $payment = BulkOrderPayment::query()->where('bulk_order_id', $order->id)
                ->orderByDesc('id')->first();
        }
        if ($payment !== null && $payment->state === BulkOrderPayment::PENDING) {
            $this->refreshPending($payment);
            $payment->refresh();
        }

        // Retry idempotent fulfilment for confirmed payments without recollecting.
        if ($payment !== null && $payment->state === BulkOrderPayment::CONFIRMED) {
            try {
                app(BulkOrderFulfilmentService::class)->fulfil((int) $order->id);
                $order->load('items');
                $payment->refresh();
            } catch (\Throwable $exception) {
                report($exception);
                // Preserve confirmed payment status; a later GET can retry.
            }
        }

        if ($payment !== null) {
            return $this->result(200, 'BULK_PAYMENT_STATUS', 'Bulk payment status.', $this->paymentPayload($order, $payment, (string) $customer->msisdn));
        }

        $problem = $this->payabilityProblem($order);
        if ($problem !== null) {
            return $this->result(409, self::CODE_NOT_PAYABLE, $problem, $this->payload($order, (string) $customer->msisdn, false));
        }

        return $this->result(200, 'BULK_PAYMENT_QUOTE', 'Bulk payment quote calculated.', $this->payload($order, (string) $customer->msisdn, true));
    }

    public function initiate(Customer $customer, int $orderId): array
    {
        $denied = $this->deny($customer);
        if ($denied !== null) {
            return $denied;
        }

        $payerMsisdn = CongoMsisdn::providerDigits((string) $customer->msisdn);
        if ($payerMsisdn === "") {
            return $this->result(
                422,
                "INVALID_PAYER_MSISDN",
                "The customer mobile number is invalid for MTN collection.",
                []
            );
        }

        $created = DB::transaction(function () use ($customer, $orderId) {
            $order = BulkOrder::query()->where('customer_id', $customer->id)
                ->whereKey($orderId)->with('items')->lockForUpdate()->first();

            if ($order === null) {
                return ['error' => $this->result(404, 'NOT_FOUND', 'Bulk order not found.', [])];
            }

            // The order row is locked above, serializing concurrent initiation requests.
            $attempts = BulkOrderPayment::query()->where('bulk_order_id', $order->id)
                ->orderBy('id')->lockForUpdate()->get();

            $confirmed = $attempts->first(
                fn (BulkOrderPayment $a) => $a->state === BulkOrderPayment::CONFIRMED
            );
            if ($confirmed !== null) {
                return ['payment_id' => $confirmed->id, 'existing' => true, 'order_id' => $order->id];
            }

            // Never recollect while any attempt is pending, uncertain, or not
            // explicitly failed by the provider. Retry only after definitive FAILED.
            $blocked = $attempts->first(
                fn (BulkOrderPayment $a) => $a->state !== BulkOrderPayment::FAILED
                    || strtoupper((string) $a->provider_status) !== 'FAILED'
            );
            if ($blocked !== null) {
                return ['payment_id' => $blocked->id, 'existing' => true, 'order_id' => $order->id];
            }

            $problem = $this->payabilityProblem($order);
            if ($problem !== null) {
                return ['error' => $this->result(409, self::CODE_NOT_PAYABLE, $problem, $this->payload($order, (string) $customer->msisdn, false))];
            }

            $amounts = $this->eligibleAmounts($order);
            $face = array_sum($amounts);
            $expected = BulkFeePolicy::collectionAmount($amounts);
            $payment = BulkOrderPayment::query()->create([
                'bulk_order_id' => $order->id,
                'reference' => (string) Str::uuid(),
                'face_total' => $face,
                'expected_amount' => $expected,
                'currency' => 'XAF',
                // Reserve the unique attempt before making an external call.
                // If the process dies, the attempt is never silently re-sent.
                'state' => BulkOrderPayment::PENDING,
            ]);

            return ['payment_id' => $payment->id, 'existing' => false, 'order_id' => $order->id];
        });

        if (isset($created['error'])) {
            return $created['error'];
        }

        $payment = BulkOrderPayment::query()->findOrFail($created['payment_id']);

        if (! $created['existing']) {
            try {
                $accepted = app(\App\Services\Bulk\BulkCollectionPort::class)->requestToPay(
                    $payerMsisdn,
                    (string) $payment->expected_amount,
                    (string) $payment->reference
                );

                if (($accepted['accepted'] ?? false) !== true) {
                    $payment->state = BulkOrderPayment::RECONCILIATION_REQUIRED;
                    $payment->provider_status = 'REQUEST_NOT_ACCEPTED';
                    $payment->save();

                    return $this->result(
                        502,
                        'BULK_COLLECTION_NOT_ACCEPTED',
                        'MTN did not accept the collection request. The attempt requires reconciliation.',
                        $this->paymentPayload(
                            $payment->bulkOrder()->with('items')->firstOrFail(),
                            $payment,
                            (string) $customer->msisdn
                        )
                    );
                }
            } catch (Throwable $exception) {
                report($exception);

                $payment->state = BulkOrderPayment::RECONCILIATION_REQUIRED;
                $payment->provider_status = 'REQUEST_OUTCOME_UNKNOWN';
                $payment->save();

                return $this->result(
                    502,
                    'BULK_COLLECTION_OUTCOME_UNKNOWN',
                    'The collection outcome is unknown. Do not retry or submit another payment; reconcile this reference.',
                    $this->paymentPayload(
                        $payment->bulkOrder()->with('items')->firstOrFail(),
                        $payment,
                        (string) $customer->msisdn
                    )
                );
            }
        }

        $order = BulkOrder::query()
            ->with('items')
            ->findOrFail($created['order_id']);

        $data = $this->paymentPayload(
            $order,
            $payment,
            (string) $customer->msisdn
        );

        if ($payment->state === BulkOrderPayment::CONFIRMED) {
            return $this->result(
                200,
                'BULK_PAYMENT_CONFIRMED',
                'Payment is confirmed.',
                $data
            );
        }

        if ($payment->state === BulkOrderPayment::FAILED) {
            return $this->result(
                409,
                'BULK_PAYMENT_FAILED',
                'Payment failed. A new collection is not started automatically.',
                $data
            );
        }

        if ($payment->state === BulkOrderPayment::RECONCILIATION_REQUIRED) {
            return $this->result(
                409,
                'BULK_PAYMENT_RECONCILIATION_REQUIRED',
                'Payment requires reconciliation. Do not submit another collection.',
                $data
            );
        }

        if ($payment->state === BulkOrderPayment::PENDING) {
            return $this->result(
                202,
                'BULK_COLLECTION_PENDING',
                'MTN collection is pending confirmation. Vouchers will be issued only after confirmed payment.',
                $data
            );
        }

        return $this->result(
            409,
            'BULK_PAYMENT_NOT_READY',
            'The payment is not in a state that permits collection or fulfilment.',
            $data
        );
    }

    /** @param array<string, mixed> $payload */
    public function applyProviderResult(string $reference, array $payload): array
    {
        $decision = DB::transaction(function () use ($reference, $payload) {
            $payment = BulkOrderPayment::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($payment === null) {
                return ['payment_state' => BulkOrderPayment::RECONCILIATION_REQUIRED, 'order_id' => null];
            }
            if ($payment->state === BulkOrderPayment::CONFIRMED) {
                return ['payment_state' => BulkOrderPayment::CONFIRMED, 'order_id' => (int) $payment->bulk_order_id];
            }

            $outcome = BulkCollectionStatus::fromProvider($payload, (int) $payment->expected_amount, (string) $payment->currency, (string) $payment->reference);
            if (in_array($payment->state, [BulkOrderPayment::FAILED, BulkOrderPayment::RECONCILIATION_REQUIRED], true) && $outcome === BulkCollectionStatus::CONFIRMED) {
                $outcome = BulkOrderPayment::RECONCILIATION_REQUIRED;
            }

            $payment->provider_status = isset($payload['status']) ? (string) $payload['status'] : null;
            $payment->provider_amount = XafAmount::wholeUnits($payload['amount'] ?? null);
            $payment->provider_currency = isset($payload['currency']) ? (string) $payload['currency'] : null;
            $payment->provider_reference = $outcome === BulkCollectionStatus::CONFIRMED
                ? (string) $payment->reference
                : (string) ($payload['reference_id'] ?? $payload['externalId'] ?? '');
            $payment->state = $outcome;
            $payment->save();

            return ['payment_state' => $payment->state, 'order_id' => $payment->state === BulkOrderPayment::CONFIRMED ? (int) $payment->bulk_order_id : null];
        });

        if ($decision['order_id'] === null) {
            return ['payment_state' => $decision['payment_state'], 'issued' => 0, 'failed' => 0];
        }

        $fulfilled = app(BulkOrderFulfilmentService::class)->fulfil((int) $decision['order_id']);
        return ['payment_state' => BulkOrderPayment::CONFIRMED, 'issued' => $fulfilled['issued'], 'failed' => $fulfilled['failed']];
    }

    private function refreshPending(BulkOrderPayment $payment): void
    {
        try {
            $status = app(\App\Services\Bulk\BulkCollectionPort::class)->requestToPayStatus((string) $payment->reference);
            $this->applyProviderResult((string) $payment->reference, $status);
        } catch (Throwable $exception) {
            // A status lookup failure is not evidence of payment failure.
            report($exception);
        }
    }

    private function payabilityProblem(BulkOrder $order): ?string
    {
        if ($order->orchestration_state !== BulkOrder::STATE_SUBMITTED) {
            return 'This bulk order cannot be paid in its current state.';
        }
        foreach ($order->items as $item) {
            if (! in_array($item->orchestration_state, [BulkOrderItem::STATE_PENDING, BulkOrderItem::STATE_REJECTED], true)) {
                return 'This bulk order contains recipients that are not eligible for payment.';
            }
        }
        if (count($this->eligibleAmounts($order)) === 0) {
            return 'This bulk order has no chargeable recipients.';
        }
        return null;
    }

    /** @return list<int> */
    private function eligibleAmounts(BulkOrder $order): array
    {
        $amounts = [];
        foreach ($order->items as $item) {
            if ($item->orchestration_state === BulkOrderItem::STATE_PENDING) {
                $amounts[] = (int) $item->requested_amount;
            }
        }
        return $amounts;
    }

    private function payload(BulkOrder $order, string $payer, bool $available): array
    {
        $amounts = $available ? $this->eligibleAmounts($order) : [];
        $rejected = $order->items->where('orchestration_state', BulkOrderItem::STATE_REJECTED)->count();
        $face = array_sum($this->eligibleAmounts($order));
        $fee = $available ? BulkFeePolicy::totalFees($amounts) : 0;

        return [
            'order_id' => (int) $order->id,
            'payment_state' => 'unpaid',
            'collection_authorized' => $available,
            'retry_authorized' => false,
            'currency' => 'XAF',
            'face_total' => $face,
            'fee_total' => $fee,
            'indicative_collection_total' => $available ? $face + $fee : null,
            'eligible_recipient_count' => count($this->eligibleAmounts($order)),
            'rejected_recipient_count' => $rejected,
            'quote_status' => $available ? 'payable' : 'unavailable',
            'payable_amount' => $available ? $face + $fee : null,
            'payer_msisdn' => $payer,
            'employee_collections' => 0,
        ];
    }

    private function paymentPayload(BulkOrder $order, BulkOrderPayment $payment, string $payer): array
    {
        $data = $this->payload($order, $payer, true);
        $data['payment_state'] = (string) $payment->state;
        $data['collection_authorized'] = true;
        $data['retry_authorized'] = $this->retryAuthorized($order);
        $data['face_total'] = (int) $payment->face_total;
        $data['fee_total'] = (int) $payment->expected_amount - (int) $payment->face_total;
        $data['indicative_collection_total'] = (int) $payment->expected_amount;
        $data['payable_amount'] = (int) $payment->expected_amount;
        $data['payment_reference'] = (string) $payment->reference;
        $data['provider_status'] = $payment->provider_status;
        return $data;
    }

    private function retryAuthorized(BulkOrder $order): bool
    {
        if ($this->payabilityProblem($order) !== null) {
            return false;
        }

        $attempts = BulkOrderPayment::query()
            ->where('bulk_order_id', $order->id)
            ->orderBy('id')
            ->get();

        if ($attempts->isEmpty()) {
            return false;
        }

        foreach ($attempts as $attempt) {
            if (
                $attempt->state !== BulkOrderPayment::FAILED
                || strtoupper((string) $attempt->provider_status) !== 'FAILED'
            ) {
                return false;
            }
        }

        return true;
    }

    private function deny(Customer $customer): ?array
    {
        $decision = BulkPurchaseAuthorizer::decide($customer);
        if ($decision['allowed'] === true) {
            return null;
        }
        $reason = (string) $decision['reason'];
        return $this->result($reason === BulkPurchaseAuthorizer::REASON_UNAUTHENTICATED ? 401 : 403, $reason, 'Bulk purchase is not available.', []);
    }

    private function result(int $status, string $code, string $message, array $data): array
    {
        return compact('status', 'code', 'message', 'data');
    }
}
