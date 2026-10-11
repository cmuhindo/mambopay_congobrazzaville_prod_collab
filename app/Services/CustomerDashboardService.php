<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Support\CustomerVoucherWalletAuthorizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Receiver-owned dashboard aggregates.
 *
 * Counts are SQL GROUP BY status. Latest rows are a small newest-first
 * preview. This is not GET /v1/customer/vouchers (id ASC, full wallet
 * resource) and not purchaser history.
 */
class CustomerDashboardService
{
    /**
     * Statuses written by certified collection, settlement, redemption,
     * cancellation, and expiry paths. Always present so empty wallets
     * return zeros rather than an omitted object.
     *
     * Not a closed enum: GROUP BY extras are appended unchanged.
     *
     * @var list<string>
     */
    public const KNOWN_STATUSES = [
        'PENDING',
        'active',
        'FAILED',
        'partially_redeemed',
        'fully_redeemed',
        'cancelled',
        'expired',
    ];

    public const LATEST_LIMIT = 5;

    /**
     * @return array{counts: array<string, int>, latest: Collection<int, CustomerVoucher>}
     */
    public function summarize(Customer $customer): array
    {
        return [
            'counts' => $this->statusCounts($customer),
            'latest' => $this->latestOwned($customer),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function statusCounts(Customer $customer): array
    {
        $query = CustomerVoucher::query();
        $query = CustomerVoucherWalletAuthorizer::constrainToOwner($query, $customer);

        $grouped = $query
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return $this->mergeCounts($grouped);
    }

    /**
     * @return Collection<int, CustomerVoucher>
     */
    public function latestOwned(Customer $customer): Collection
    {
        $query = CustomerVoucher::query();
        $query = CustomerVoucherWalletAuthorizer::constrainToOwner($query, $customer);

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LATEST_LIMIT)
            ->get();
    }

    /**
     * @param  SupportCollection<array-key, mixed>  $grouped
     * @return array<string, int>
     */
    private function mergeCounts(SupportCollection $grouped): array
    {
        $counts = [];

        foreach (self::KNOWN_STATUSES as $status) {
            $counts[$status] = 0;
        }

        foreach ($grouped as $status => $aggregate) {
            if ($status === null || $status === '') {
                continue;
            }

            $counts[(string) $status] = (int) $aggregate;
        }

        return $counts;
    }
}
