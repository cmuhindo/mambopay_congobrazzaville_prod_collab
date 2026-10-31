<?php

namespace App\Support;

use App\Models\BulkOrder;
use App\Models\BulkOrderItem;
use App\Models\Customer;
use InvalidArgumentException;

final class BulkVoucherPurchaseEnvelope
{
    public static function make(
        Customer $customer,
        BulkOrder $order,
        BulkOrderItem $item
    ): array {
        if ((int) $item->bulk_order_id !== (int) $order->id) {
            throw new InvalidArgumentException(
                'The bulk item does not belong to this order.'
            );
        }

        if ((int) $order->customer_id !== (int) $customer->id) {
            throw new InvalidArgumentException(
                'The bulk order does not belong to this customer.'
            );
        }

        if ($item->orchestration_state !== BulkOrderItem::STATE_PENDING) {
            throw new InvalidArgumentException(
                'Only pending bulk items can be prepared.'
            );
        }

        $merchantId = $order->merchant_scope === BulkOrder::SCOPE_SPECIFIC
            ? $order->merchant_id
            : null;

        if (
            $order->merchant_scope === BulkOrder::SCOPE_SPECIFIC
            && $merchantId === null
        ) {
            throw new InvalidArgumentException(
                'A specific merchant is required for this order.'
            );
        }

        return WebCustomerPurchaseEnvelope::make($customer, [
            'category_id' => (int) $item->category_id,
            'merchant_id' => $merchantId,
            'validity_id' => (int) $item->validity_id,
            'amount' => (int) $item->requested_amount,
            'receiver_msisdn' => (string) $item->employee_msisdn,
            'personal_message' => $item->personal_message,
        ]);
    }
}
