<?php

namespace App\Services\Bulk;

use App\Models\BulkOrder;
use App\Models\BulkOrderItem;
use App\Models\BulkOrderPayment;
use App\Models\BulkVoucherSmsNotification;
use App\Jobs\SendBulkVoucherSmsNotification;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Merchant;
use App\Models\Voucher;
use App\Models\VoucherCategory;
use App\Models\voucherValidity;
use App\Services\PaidVoucherActivation;
use App\Support\BulkMerchantEligibility;
use App\Support\CongoMsisdn;
use App\Support\CongoVoucherRecipientMsisdn;
use App\Support\CustomerVoucherPersistence;
use App\Support\EvoucherLedgerPersistence;
use App\Support\VoucherIssuanceTarget;
use App\Support\XafAmount;
use Illuminate\Support\Facades\DB;

/**
 * Issues one voucher per eligible recipient after a confirmed aggregate payment.
 *
 * Uses the existing amount, phone, validity, category, and merchant rules, then
 * PaidVoucherActivation for the code, active state, inbox, and SMS.
 * Does not collect, and does not call the individual purchase flow.
 */
final class BulkOrderFulfilmentService
{
    /**
     * @return array{issued: int, failed: int, skipped: int, order_state: string}
     */
    public function fulfil(int $orderId): array
    {


        $result = DB::transaction(function () use ($orderId) {
            $order = BulkOrder::query()->whereKey($orderId)->lockForUpdate()->first();
            if ($order === null) {
                return $this->emptyResult('');
            }

            // Fulfilment can only use a verified confirmed payment attempt.
            $payment = BulkOrderPayment::query()
                ->where('bulk_order_id', $order->id)
                ->where('state', BulkOrderPayment::CONFIRMED)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $this->paymentAuthorizes($order, $payment)) {
                return $this->emptyResult((string) $order->orchestration_state);
            }

            $customer = Customer::query()->find($order->customer_id);
            if ($customer === null || ! CongoMsisdn::isValid($customer->msisdn)) {
                return $this->emptyResult((string) $order->orchestration_state);
            }

            $issued = 0;
            $failed = 0;
            $skipped = 0;
            $order->load('items');

            foreach ($order->items as $item) {
                $locked = BulkOrderItem::query()->whereKey($item->id)->lockForUpdate()->first();
                if ($locked === null) {
                    continue;
                }
                if ($locked->customer_voucher_id !== null) {
                    $existingVoucher = CustomerVoucher::query()->find(
                        $locked->customer_voucher_id
                    );

                    if ($existingVoucher !== null) {
                        $this->ensureSmsNotifications($order, $locked, $existingVoucher);
                    }

                    $issued++;
                    continue;
                }
                if ($locked->orchestration_state === BulkOrderItem::STATE_REJECTED) {
                    $skipped++;
                    continue;
                }

                $reason = $this->ruleFailure($order, $locked);
                if ($reason !== null) {
                    $locked->orchestration_state = BulkOrderItem::STATE_FAILED;
                    $locked->rejection_reason = $reason;
                    $locked->save();
                    $failed++;
                    continue;
                }

                $voucher = $this->issue($order, $locked, $customer);
                $activation = app(PaidVoucherActivation::class);
                $activation->write($voucher);
                $this->ensureSmsNotifications($order, $locked, $voucher);
                $locked->customer_voucher_id = $voucher->id;
                $locked->orchestration_state = BulkOrderItem::STATE_SUBMITTED;
                $locked->rejection_reason = null;
                $locked->save();
                $issued++;
            }

            $order->orchestration_state = $this->orderState($issued, $failed);
            $order->save();

            return [
                'issued' => $issued,
                'failed' => $failed,
                'skipped' => $skipped,
                'order_state' => $order->orchestration_state,
            ];
        });

        // Dispatch only after the fulfilment transaction has committed.
        BulkVoucherSmsNotification::query()
            ->where('bulk_order_id', $orderId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->pluck('id')
            ->each(function ($notificationId): void {
                $claimed = BulkVoucherSmsNotification::query()
                    ->whereKey($notificationId)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'queued',
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                if ($claimed !== 1) {
                    return;
                }

                try {
                    SendBulkVoucherSmsNotification::dispatch((int) $notificationId);
                } catch (\Throwable $exception) {
                    BulkVoucherSmsNotification::query()
                        ->whereKey($notificationId)
                        ->where('status', 'queued')
                        ->update([
                            'status' => 'failed',
                            'last_error' => 'Dispatch failed: '.$exception::class,
                            'updated_at' => now(),
                        ]);

                    report($exception);
                }
            });

        return $result;
    }

    private function ensureSmsNotifications(
        BulkOrder $order,
        BulkOrderItem $item,
        CustomerVoucher $voucher
    ): void {
        BulkVoucherSmsNotification::query()->firstOrCreate(
            ['sender_order_key' => $order->id],
            [
                'bulk_order_id' => $order->id,
                'bulk_order_item_id' => null,
                'customer_voucher_id' => $voucher->id,
                'recipient_type' => 'sender',
                'recipient_msisdn' => trim((string) $voucher->sender_msisdn),
                'status' => 'pending',
                'attempts' => 0,
            ]
        );

        BulkVoucherSmsNotification::query()->firstOrCreate(
            ['receiver_item_key' => $item->id],
            [
                'bulk_order_id' => $order->id,
                'bulk_order_item_id' => $item->id,
                'customer_voucher_id' => $voucher->id,
                'recipient_type' => 'receiver',
                'recipient_msisdn' => trim((string) $voucher->receiver_msisdn),
                'status' => 'pending',
                'attempts' => 0,
            ]
        );
    }

    private function paymentAuthorizes(BulkOrder $order, ?BulkOrderPayment $payment): bool
    {
        if ($payment === null || $payment->state !== BulkOrderPayment::CONFIRMED) {
            return false;
        }

        if ($payment->currency !== 'XAF' || $payment->provider_currency !== 'XAF') {
            return false;
        }

        if ((int) $payment->provider_amount !== (int) $payment->expected_amount) {
            return false;
        }

        if ((string) $payment->provider_reference !== (string) $payment->reference) {
            return false;
        }

        return (int) $payment->face_total === $this->faceTotal($order);
    }

    private function faceTotal(BulkOrder $order): int
    {
        $order->loadMissing('items');
        $total = 0;
        foreach ($order->items as $item) {
            if ($item->orchestration_state === BulkOrderItem::STATE_REJECTED) {
                continue;
            }
            $total += (int) $item->requested_amount;
        }

        return $total;
    }

    private function ruleFailure(BulkOrder $order, BulkOrderItem $item): ?string
    {
        $amount = XafAmount::positiveWholeUnits($item->requested_amount);
        if ($amount === null || $amount > 1000000) {
            return 'invalid_amount';
        }

        if (! CongoVoucherRecipientMsisdn::isValid($item->employee_msisdn)) {
            return BulkOrderItem::REASON_INVALID_EMPLOYEE_MSISDN;
        }

        $name = trim((string) $item->employee_name);
        if ($name === '' || strlen($name) > 120) {
            return 'invalid_employee_name';
        }

        $message = $item->personal_message;
        if ($message !== null && strlen((string) $message) > CustomerVoucher::PERSONAL_MESSAGE_MAX) {
            return BulkOrderItem::REASON_INVALID_PERSONAL_MESSAGE;
        }

        $validity = voucherValidity::query()
            ->whereKey($item->validity_id)
            ->where('status', 'active')
            ->first();
        if ($validity === null || ! is_numeric($validity->no_of_days)) {
            return BulkOrderItem::REASON_INVALID_VALIDITY;
        }

        $category = VoucherCategory::query()->find($item->category_id);
        if ($category === null) {
            return BulkOrderItem::REASON_INVALID_CATEGORY;
        }

        $target = $this->merchantTarget($order, $item);
        if ($target['merchant_scope'] === BulkOrder::SCOPE_SPECIFIC) {
            $merchant = Merchant::query()->find($target['merchant_id']);
            if (! $merchant instanceof Merchant
                || BulkMerchantEligibility::eligible((int) $merchant->id, (int) $category->id) === null) {
                return 'invalid_merchant';
            }
        }

        $catalog = Voucher::query()
            ->where('category_id', $category->id)
            ->where('status', 'active')
            ->first();
        if ($catalog === null) {
            return BulkOrderItem::REASON_INVALID_CATEGORY;
        }

        $locked = $target['merchant_scope'] === BulkOrder::SCOPE_SPECIFIC;
        $merchantId = $locked ? (int) $target['merchant_id'] : null;
        // Bulk issuance has no selected outlet. Enforce the merchant scope
        // using the existing staging merchant/category eligibility contract.
        if ($locked) {
            $eligibleMerchant = BulkMerchantEligibility::eligible(
                $merchantId,
                (int) $category->id
            );

            if ($eligibleMerchant === null
                || (int) $merchantId < 1
                || (int) $target['merchant_id'] !== (int) $merchantId) {
                return 'invalid_merchant';
            }
        } elseif ($merchantId !== null) {
            return 'invalid_merchant';
        }

        return null;
    }

    private function issue(BulkOrder $order, BulkOrderItem $item, Customer $customer): CustomerVoucher
    {
        $validity = voucherValidity::query()->findOrFail($item->validity_id);
        $category = VoucherCategory::query()->findOrFail($item->category_id);
        $catalog = Voucher::query()
            ->where('category_id', $category->id)
            ->where('status', 'active')
            ->firstOrFail();
        $target = $this->merchantTarget($order, $item);
        $locked = $target['merchant_scope'] === BulkOrder::SCOPE_SPECIFIC;
        $merchant = $locked ? Merchant::query()->findOrFail($target['merchant_id']) : null;
        $amount = (int) $item->requested_amount;

        $attributes = [
            'customer_name' => trim($customer->first_name.' '.$customer->last_name),
            'receiver_msisdn' => CongoVoucherRecipientMsisdn::canonical($item->employee_msisdn),
            'sender_msisdn' => CongoMsisdn::canonical($customer->msisdn),
            'voucher_name' => $category->category_name,
            'coupon_name' => $category->coupon_name,
            'voucher_id' => $category->id,
            'voucher_code' => \App\Support\BulkVoucherCodeGenerator::uniqueSixDigit(),
            'amount' => $amount,
            'status' => 'PENDING',
            'merchant_locked' => $locked ? 'true' : 'false',
            'locked_merchant_id' => $locked ? $merchant->id : null,
            'merchant_name' => $locked ? $merchant->merchant_name : VoucherIssuanceTarget::CATEGORY_WIDE_MERCHANT_NAME,
            'merchant_id' => $locked ? $merchant->id : null,
            'voucher_expiry_date' => now()->addDays((int) $validity->no_of_days),
            'personal_message' => $item->personal_message,
        ];

        $attributes = EvoucherLedgerPersistence::onlyExisting('customer_vouchers', $attributes);

        return CustomerVoucher::create(CustomerVoucherPersistence::withOptionalCustomerId(
            $attributes,
            $customer->id
        ));
    }

    /**
     * Row merchant fields win. A blank row falls back to the order coverage.
     *
     * @return array{merchant_scope: string, merchant_id: ?int}
     */
    public function merchantTarget(BulkOrder $order, BulkOrderItem $item): array
    {
        $scope = $item->merchant_scope;
        $merchantId = $item->merchant_id;
        if (! is_string($scope) || $scope === '') {
            $scope = (string) $order->merchant_scope;
            $merchantId = $order->merchant_id;
        }

        $specific = $scope === BulkOrder::SCOPE_SPECIFIC;

        return [
            'merchant_scope' => $specific ? BulkOrder::SCOPE_SPECIFIC : BulkOrder::SCOPE_ALL,
            'merchant_id' => $specific ? (int) $merchantId : null,
        ];
    }

    private function orderState(int $issued, int $failed): string
    {
        if ($issued > 0 && $failed === 0) {
            return BulkOrder::STATE_COMPLETED;
        }
        if ($issued > 0 && $failed > 0) {
            return BulkOrder::STATE_COMPLETED_WITH_ERRORS;
        }

        return BulkOrder::STATE_FAILED;
    }

    /**
     * @return array{issued: int, failed: int, skipped: int, order_state: string}
     */
    private function emptyResult(string $orderState): array
    {
        return [
            'issued' => 0,
            'failed' => 0,
            'skipped' => 0,
            'order_state' => $orderState,
        ];
    }
}
