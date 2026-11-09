<?php

namespace App\Support;

use App\Models\BulkOrder;
use App\Models\BulkOrderItem;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\voucherValidity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Identity of one intended voucher, taken from individual purchase preparation.
 *
 * The same beneficiary, category, validity, amount, and merchant target is
 * one voucher. A personal message and template custom fields are notes.
 * The beneficiary number alone is not enough to call two vouchers the same.
 */
final class IntendedVoucherIdentity
{
    public const DUPLICATE_MESSAGE = 'Duplicate voucher already exists for this beneficiary.';

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{index: int, duplicate: bool, message: ?string, existing_order_id: ?int}>
     */
    public function assess(Customer $customer, string $merchantScope, ?int $merchantId, array $lines): array
    {
        $occupied = $this->occupied($customer, $merchantScope, $merchantId);
        $seen = [];
        $rows = [];

        foreach (array_values($lines) as $index => $line) {
            $key = $this->lineKey($line);
            $known = $key !== null && (array_key_exists($key, $occupied) || array_key_exists($key, $seen));
            $existingOrderId = null;
            if ($known && $key !== null) {
                $existingOrderId = array_key_exists($key, $occupied)
                    ? $occupied[$key]
                    : $seen[$key];
            }
            if ($key !== null && ! array_key_exists($key, $seen)) {
                $seen[$key] = array_key_exists($key, $occupied) ? $occupied[$key] : null;
            }
            $rows[] = [
                'index' => $index,
                'duplicate' => $known,
                'message' => $known ? self::DUPLICATE_MESSAGE : null,
                'existing_order_id' => $known ? $existingOrderId : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function lineKey(array $line): ?string
    {
        $msisdn = CongoMsisdn::canonical((string) ($line['employee_msisdn'] ?? ''));
        $categoryId = (int) ($line['category_id'] ?? 0);
        $validityId = (int) ($line['validity_id'] ?? $line['voucher_validity_id'] ?? 0);
        $amount = XafAmount::positiveWholeUnits($line['requested_amount'] ?? $line['amount'] ?? null);

        if ($msisdn === '' || ! CongoMsisdn::isValid($msisdn) || $categoryId < 1 || $validityId < 1 || $amount === null) {
            return null;
        }

        return $this->identity($msisdn, $categoryId, $validityId, $amount, $line['merchant_scope'] ?? null, $line['merchant_id'] ?? null);
    }

    private function identity(string $msisdn, int $categoryId, int $validityId, int $amount, mixed $merchantScope, mixed $merchantId): string
    {
        $parts = [$msisdn, $categoryId, $validityId, $amount];
        $scope = is_string($merchantScope) ? $merchantScope : '';
        $id = is_numeric($merchantId) ? (int) $merchantId : 0;
        if ($scope === BulkOrder::SCOPE_SPECIFIC && $id > 0) {
            $parts[] = 'm:'.$id;
        }

        return implode('|', $parts);
    }

    /**
     * Keys already represented by this customer's own vouchers or bulk items.
     * The value is the owning bulk order id when the match is a bulk item.
     *
     * @return array<string, ?int>
     */
    private function occupied(Customer $customer, string $merchantScope, ?int $merchantId): array
    {
        $keys = [];

        foreach ($this->bulkKeys($customer, $merchantScope, $merchantId) as $key => $orderId) {
            $keys[$key] = $orderId;
        }

        foreach ($this->voucherKeys($customer, $merchantScope, $merchantId) as $key) {
            if (! array_key_exists($key, $keys)) {
                $keys[$key] = null;
            }
        }

        return $keys;
    }

    /**
     * @return array<string, int>
     */
    private function bulkKeys(Customer $customer, string $merchantScope, ?int $merchantId): array
    {
        $query = BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->where('orchestration_state', '!=', BulkOrder::STATE_CANCELLED);

        if (Schema::hasColumn('bulk_orders', 'merchant_scope')) {
            if ($merchantScope === BulkOrder::SCOPE_SPECIFIC) {
                $query->where('merchant_scope', BulkOrder::SCOPE_SPECIFIC)
                    ->where('merchant_id', $merchantId);
            } else {
                $query->where(function ($scope) {
                    $scope->where('merchant_scope', BulkOrder::SCOPE_ALL)
                        ->orWhereNull('merchant_scope');
                })->whereNull('merchant_id');
            }
        }

        $keys = [];
        foreach ($query->with('items')->get() as $order) {
            foreach ($order->items as $item) {
                if (in_array($item->orchestration_state, [BulkOrderItem::STATE_REJECTED, BulkOrderItem::STATE_FAILED], true)) {
                    continue;
                }
                $scope = $item->merchant_scope;
                $merchantId = $item->merchant_id;
                if (! is_string($scope) || $scope === '') {
                    $scope = $order->merchant_scope;
                    $merchantId = $order->merchant_id;
                }
                $key = $this->lineKey([
                    'employee_msisdn' => $item->employee_msisdn,
                    'category_id' => $item->category_id,
                    'validity_id' => $item->validity_id,
                    'requested_amount' => $item->requested_amount,
                    'merchant_scope' => $scope,
                    'merchant_id' => $merchantId,
                ]);
                if ($key !== null) {
                    $keys[$key] = (int) $order->id;
                }
            }
        }

        return $keys;
    }

    /**
     * Issued vouchers store an expiry date rather than a validity id. The
     * validity is recovered from the day count the purchase flow adds.
     * A voucher whose validity cannot be recovered is not treated as a match.
     *
     * @return list<string>
     */
    private function voucherKeys(Customer $customer, string $merchantScope, ?int $merchantId): array
    {
        if (! Schema::hasTable('customer_vouchers') || ! Schema::hasTable('voucher_validities')) {
            return [];
        }

        $daysToId = [];
        foreach (voucherValidity::query()->get(['id', 'no_of_days']) as $validity) {
            $daysToId[(int) $validity->no_of_days] = (int) $validity->id;
        }

        $vouchers = CustomerVoucher::query()
            ->where(function ($query) use ($customer): void {
                $scoped = false;
                if (Schema::hasColumn('customer_vouchers', 'customer_id')) {
                    $query->where('customer_id', $customer->id);
                    $scoped = true;
                }
                $sender = CongoMsisdn::canonical((string) $customer->msisdn);
                if ($sender !== '' && CongoMsisdn::isValid($sender)) {
                    $scoped
                        ? $query->orWhere('sender_msisdn', $sender)
                        : $query->where('sender_msisdn', $sender);
                }
            })
            ->whereNotIn('status', ['FAILED', 'CANCELLED', 'CANCELED', 'REJECTED'])
            ->get();

        // Resolve categories through voucher_id; CustomerVoucher has no catalogVoucher relationship.
        $voucherIds = $vouchers->pluck('voucher_id')
            ->filter(static fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(static fn ($id) => (int) $id)
            ->unique()
            ->values();

        $categoryByVoucherId = $voucherIds->isEmpty()
            ? collect()
            : \App\Models\Voucher::query()
                ->whereIn('id', $voucherIds)
                ->pluck('category_id', 'id');

        $keys = [];
        foreach ($vouchers as $voucher) {
            if (! $this->voucherMerchantMatches($voucher, $merchantScope, $merchantId)) {
                continue;
            }
            $categoryId = (int) ($categoryByVoucherId[(int) $voucher->voucher_id] ?? 0);
            $validityId = $this->validityIdForVoucher($voucher, $daysToId);
            $amount = XafAmount::positiveWholeUnits($voucher->amount);
            $msisdn = CongoMsisdn::canonical((string) $voucher->receiver_msisdn);
            if ($categoryId < 1 || $validityId === null || $amount === null || $msisdn === '' || ! CongoMsisdn::isValid($msisdn)) {
                continue;
            }
            $keys[] = $this->identity($msisdn, $categoryId, $validityId, $amount, $merchantScope, $merchantId);
        }

        return $keys;
    }

    /**
     * @param  array<int, int>  $daysToId
     */
    private function validityIdForVoucher(CustomerVoucher $voucher, array $daysToId): ?int
    {
        if ($voucher->created_at === null || $voucher->voucher_expiry_date === null) {
            return null;
        }

        $days = (int) round(
            Carbon::parse($voucher->created_at)->diffInDays(
                Carbon::parse($voucher->voucher_expiry_date),
                true,
            ),
        );

        return $daysToId[$days] ?? null;
    }

    private function voucherMerchantMatches(CustomerVoucher $voucher, string $merchantScope, ?int $merchantId): bool
    {
        $locked = $voucher->merchant_locked;

        if ($locked !== 'true' && $locked !== 'false') {
            return false;
        }

        if ($merchantScope === BulkOrder::SCOPE_SPECIFIC) {
            return $locked === 'true'
                && $merchantId !== null
                && (int) $voucher->locked_merchant_id === $merchantId;
        }

        return $locked === 'false';
    }
}
