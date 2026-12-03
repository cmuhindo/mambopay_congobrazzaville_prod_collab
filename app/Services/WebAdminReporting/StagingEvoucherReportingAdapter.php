<?php

namespace App\Services\WebAdminReporting;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only eVoucher reporting over the Staging tables.
 *
 * Issues SELECT statements only, through the query builder, and reads only the
 * columns in STAGING_COLUMNS. Stored values are mapped with the constants below,
 * which follow the observed Staging value distribution; values outside them are
 * reported as "unclassified" rather than guessed. Metrics without an
 * authoritative stored source are returned as null.
 */
final class StagingEvoucherReportingAdapter
{
    public const EVENTS = ['PURCHASE', 'REDEMPTION', 'REFUND'];

    /**
     * @var array<string, list<string>>
     */
    public const STAGING_COLUMNS = [
        'customer_vouchers' => [
            'id', 'voucher_code', 'amount', 'status', 'current_state', 'transaction_status', 'created_at',
            'merchant_id', 'merchant_name', 'agent_name', 'external_txn_id',
            'total_fees', 'commission_fees', 'wallet_collection_fees', 'wallet_payout_fees',
        ],
        'voucher_redemptions' => [
            'id', 'voucher_code', 'amount', 'merchant_id', 'merchant_name', 'agent_name',
            'txn_id', 'ext_id', 'status', 'created_at',
        ],
        'voucher_refunds' => [
            'id', 'voucher_code', 'amount', 'merchant_id', 'merchant_name', 'txn_id', 'ext_id', 'status', 'created_at',
        ],
    ];

    // customer_vouchers.status. "retired" is kept separate: its meaning is not verified.
    public const VOUCHER_STATUS_CATEGORIES = [
        'active' => 'active',
        'PENDING' => 'pending',
        'CREATED' => 'pending',
        'partially_redeemed' => 'partially_redeemed',
        'fully_redeemed' => 'fully_redeemed',
        'cancelled' => 'cancelled',
        'FAILED' => 'failed',
        'retired' => 'retired',
        'inactive' => 'inactive',
    ];

    // customer_vouchers.transaction_status. Redemption overwrites it with free text such as "redeemed 5.00".
    public const COLLECTION_OUTCOMES = [
        'SUCCESSFUL' => 'successful',
        'FAILED' => 'failed',
        'PENDING' => 'pending',
        'CREATED' => 'pending',
    ];

    // voucher_redemptions.status. "completed" carries no payout outcome.
    public const REDEMPTION_OUTCOMES = [
        'PAYOUT SUCCESSFUL' => 'successful',
        'PAYOUT FAILED' => 'failed',
        'FAILED - LOW BALANCE OR LIMIT' => 'failed',
        'PENDING_PAYOUT' => 'pending',
        'completed' => 'unverified',
    ];

    // voucher_refunds.status. Does not distinguish cancellation from expiry.
    public const REFUND_OUTCOMES = [
        'PAYOUT SUCCESSFUL' => 'successful',
        'PAYOUT FAILED' => 'failed',
        // Historical rows with this value have no verified payout outcome.
        'completed' => 'unverified',
    ];

    public const FEE_COLUMNS = ['total_fees', 'commission_fees', 'wallet_collection_fees', 'wallet_payout_fees'];

    private const GROUP_LIMIT = 50;

    public function __construct(
        private readonly CarbonImmutable $fromDay,
        private readonly CarbonImmutable $toDay,
        private readonly ?int $merchantId = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $statusRows = $this->groupCounts('customer_vouchers', 'status');
        $categories = $this->voucherCategoryCounts($statusRows);
        $redemptions = $this->outcomeTotals('voucher_redemptions', self::REDEMPTION_OUTCOMES);
        $refunds = $this->outcomeTotals('voucher_refunds', self::REFUND_OUTCOMES);
        $channelCollections = $this->channelCollections();
        $total = array_sum(array_column($statusRows, 'count'));

        return [
            'summary' => [
                'total_vouchers' => $total,
                'purchased' => null,
                'active' => $categories['active'],
                'pending' => $categories['pending'],
                'partially_redeemed' => $categories['partially_redeemed'],
                'fully_redeemed' => $categories['fully_redeemed'],
                'redeemed' => $categories['partially_redeemed'] + $categories['fully_redeemed'],
                'cancelled' => $categories['cancelled'],
                'expired' => null,
                'failed' => $categories['failed'],
                'retired' => $categories['retired'],
                'inactive' => $categories['inactive'],
                'unclassified' => $categories['unclassified'],
            ],
            'financial' => [
                'voucher_value' => null,
                'purchase_fees' => null,
                'total_collected' => null,
                'redeemed_value' => $redemptions['successful']['amount'],
                'payout_value' => null,
                'refunded_value' => $refunds['successful']['amount'],
                'verified_channel_collections' => $channelCollections,
                'cancellation_fees' => null,
                'remaining_value' => null,
                'fees' => null,
            ],
            'lifecycle' => [
                'purchase' => ['count' => null, 'value' => null],
                'collection' => ['count' => null, 'value' => null],
                'active' => ['count' => $categories['active'], 'value' => null],
                'partial_redemption' => ['count' => $categories['partially_redeemed'], 'value' => null],
                'full_redemption' => ['count' => $categories['fully_redeemed'], 'value' => null],
                'payout' => ['count' => $redemptions['successful']['count'], 'value' => null],
                'cancellation' => ['count' => $categories['cancelled'], 'value' => null],
                'expiry' => ['count' => null, 'value' => null],
                'refund' => ['count' => $refunds['successful']['count'], 'value' => $refunds['successful']['amount']],
            ],
            'trends' => [
                'collection' => null,
                'redemptions' => $this->successfulRedemptionTrend(),
            ],
            'attention' => $this->attention($categories, $redemptions),
            'breakdowns' => [
                'voucher_status' => $statusRows,
                'voucher_current_state' => $this->groupCounts('customer_vouchers', 'current_state'),
                'collection_outcome' => $this->collectionOutcomeCounts(),
                'redemption_status' => $this->groupTotals('voucher_redemptions'),
                'redemption_outcome' => $this->outcomeList($redemptions),
                'refund_status' => $this->groupTotals('voucher_refunds'),
                'stored_fees' => $this->storedFees(),
            ],
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function activity(?string $event, ?string $status, ?string $search, int $page, int $perPage): array
    {
        $parts = [];
        if ($event === null || $event === 'PURCHASE') {
            $parts[] = $this->purchaseRows($status, $search);
        }
        if ($event === null || $event === 'REDEMPTION') {
            $parts[] = $this->redemptionRows($status, $search);
        }
        if ($event === null || $event === 'REFUND') {
            $parts[] = $this->refundRows($status, $search);
        }

        $total = 0;
        foreach ($parts as $part) {
            $total += (clone $part)->count();
        }

        $offset = ($page - 1) * $perPage;
        if ($total === 0 || $offset >= $total) {
            return ['rows' => [], 'total' => $total];
        }

        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $rows = $this->connection()->query()
            ->fromSub($union, 'activity')
            ->orderByDesc('occurred_at')
            ->orderBy('event_rank')
            ->orderByDesc('source_id')
            ->offset($offset)
            ->limit($perPage)
            ->get();

        return [
            'rows' => $rows->map(fn (object $row) => $this->serializeActivityRow($row))->values()->all(),
            'total' => $total,
        ];
    }

    public static function storageTimezone(): string
    {
        return (string) (config('web_admin_reporting.storage_timezone') ?: config('app.timezone', 'UTC'));
    }

    public static function reportTimezone(): string
    {
        return (string) config('web_admin_reporting.timezone', 'Africa/Brazzaville');
    }

    public static function collectionOutcome(?string $transactionStatus): string
    {
        if ($transactionStatus === null || $transactionStatus === '') {
            return 'unknown';
        }
        if (isset(self::COLLECTION_OUTCOMES[$transactionStatus])) {
            return self::COLLECTION_OUTCOMES[$transactionStatus];
        }
        if (preg_match('/^(redeemed|partially redeemed|paritally redeemed)\s/i', $transactionStatus) === 1) {
            return 'overwritten_by_redemption';
        }

        return 'unclassified';
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection(config('web_admin_reporting.connection'));
    }

    private function windowed(string $table): Builder
    {
        $query = $this->connection()->table($table)
            ->where('created_at', '>=', $this->storageBoundary($this->fromDay))
            ->where('created_at', '<', $this->storageBoundary($this->toDay->addDay()));

        if ($this->merchantId !== null) {
            $query->where('merchant_id', $this->merchantId);
        }

        return $query;
    }

    private function storageBoundary(CarbonImmutable $reportDay): string
    {
        return $reportDay->startOfDay()->setTimezone(self::storageTimezone())->format('Y-m-d H:i:s');
    }

    /**
     * @return list<array{value: string|null, count: int}>
     */
    private function groupCounts(string $table, string $column): array
    {
        return $this->windowed($table)
            ->select($column)
            ->selectRaw('COUNT(*) AS total')
            ->groupBy($column)
            ->orderByDesc('total')
            ->limit(self::GROUP_LIMIT)
            ->get()
            ->map(fn (object $row) => ['value' => $row->{$column}, 'count' => (int) $row->total])
            ->values()
            ->all();
    }

    /**
     * @return list<array{value: string|null, count: int, amount: int|float}>
     */
    private function groupTotals(string $table): array
    {
        return $this->windowed($table)
            ->select('status')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(amount) AS amount_sum')
            ->groupBy('status')
            ->orderByDesc('total')
            ->limit(self::GROUP_LIMIT)
            ->get()
            ->map(fn (object $row) => [
                'value' => $row->status,
                'count' => (int) $row->total,
                'amount' => self::money($row->amount_sum) ?? 0,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{value: string|null, count: int}>  $statusRows
     * @return array<string, int>
     */
    private function voucherCategoryCounts(array $statusRows): array
    {
        $counts = array_fill_keys(array_merge(array_values(array_unique(self::VOUCHER_STATUS_CATEGORIES)), ['unclassified']), 0);
        foreach ($statusRows as $row) {
            $category = self::VOUCHER_STATUS_CATEGORIES[(string) $row['value']] ?? 'unclassified';
            $counts[$category] += $row['count'];
        }

        return $counts;
    }

    /**
     * @param  array<string, string>  $map
     * @return array<string, array{count: int, amount: int|float}>
     */
    private function outcomeTotals(string $table, array $map): array
    {
        $totals = [];
        foreach (array_merge(array_values(array_unique($map)), ['unclassified']) as $outcome) {
            $totals[$outcome] = ['count' => 0, 'amount' => 0];
        }

        foreach ($this->groupTotals($table) as $row) {
            $outcome = $map[(string) $row['value']] ?? 'unclassified';
            $totals[$outcome]['count'] += $row['count'];
            $totals[$outcome]['amount'] = self::money($totals[$outcome]['amount'] + $row['amount']) ?? 0;
        }

        return $totals;
    }

    /**
     * @param  array<string, array{count: int, amount: int|float}>  $totals
     * @return list<array{outcome: string, count: int, amount: int|float}>
     */
    private function outcomeList(array $totals): array
    {
        $list = [];
        foreach ($totals as $outcome => $total) {
            $list[] = ['outcome' => $outcome, 'count' => $total['count'], 'amount' => $total['amount']];
        }

        return $list;
    }

    /**
     * @return list<array{outcome: string, count: int}>
     */
    private function collectionOutcomeCounts(): array
    {
        $counts = ['successful' => 0, 'failed' => 0, 'pending' => 0, 'overwritten_by_redemption' => 0, 'unknown' => 0, 'unclassified' => 0];

        $rows = $this->windowed('customer_vouchers')
            ->select('transaction_status')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('transaction_status')
            ->get();

        foreach ($rows as $row) {
            $counts[self::collectionOutcome($row->transaction_status)] += (int) $row->total;
        }

        $list = [];
        foreach ($counts as $outcome => $count) {
            $list[] = ['outcome' => $outcome, 'count' => $count];
        }

        return $list;
    }

    /**
     * Verified collection channels. These are deliberately separate from
     * financial.total_collected, which remains unavailable while individual
     * purchase collection outcomes can be overwritten by redemption.
     *
     * @return array<string, array{count: int|null, collected_amount: int|float|null, face_value: int|float|null}>
     */
    private function channelCollections(): array
    {
        $batchQuery = $this->connection()->table('customer_voucher_batches as b')
            ->join('customer_payment_attempts as a', 'a.id', '=', 'b.payment_attempt_id')
            ->where('b.state', 'issued')
            ->where('a.status', 'SUCCEEDED')
            ->where('a.direction', 'COLLECTION')
            ->whereNotNull('a.completed_at')
            ->where('a.completed_at', '>=', $this->storageBoundary($this->fromDay))
            ->where('a.completed_at', '<', $this->storageBoundary($this->toDay->addDay()));
        if ($this->merchantId !== null) {
            $batchQuery->where('b.merchant_id', (string) $this->merchantId);
        }
        $batch = $batchQuery->selectRaw('COUNT(DISTINCT a.id) AS row_count')
            ->selectRaw('SUM(a.amount) AS collected_sum')
            ->selectRaw('SUM(b.voucher_amount * b.recipient_count) AS face_sum')
            ->first();

        $bulkQuery = $this->connection()->table('bulk_order_payments as p')
            ->join('bulk_orders as o', 'o.id', '=', 'p.bulk_order_id')
            ->where('p.state', 'confirmed')
            ->where('p.updated_at', '>=', $this->storageBoundary($this->fromDay))
            ->where('p.updated_at', '<', $this->storageBoundary($this->toDay->addDay()));
        if ($this->merchantId !== null) {
            $bulkQuery->where('o.merchant_id', $this->merchantId);
        }
        $bulk = $bulkQuery->selectRaw('COUNT(DISTINCT p.id) AS row_count')
            ->selectRaw('SUM(p.provider_amount) AS collected_sum')
            ->selectRaw('COUNT(p.provider_amount) AS collected_present')
            ->selectRaw('SUM(p.face_total) AS face_sum')
            ->first();

        $topupQuery = $this->connection()->table('customer_voucher_topups as t')
            ->join('customer_vouchers as v', 'v.id', '=', 't.customer_voucher_id')
            ->where('t.status', 'SUCCEEDED')
            ->whereNotNull('t.completed_at')
            ->where('t.completed_at', '>=', $this->storageBoundary($this->fromDay))
            ->where('t.completed_at', '<', $this->storageBoundary($this->toDay->addDay()));
        if ($this->merchantId !== null) {
            $topupQuery->where('v.merchant_id', $this->merchantId);
        }
        $topup = $topupQuery->selectRaw('COUNT(DISTINCT t.id) AS row_count')
            ->selectRaw('SUM(t.amount) AS collected_sum')
            ->first();

        // Count issued individual vouchers, including redeemed vouchers whose
        // transaction_status was overwritten during redemption. Group and bulk
        // vouchers are excluded by their authoritative item links. No amount is
        // inferred because historical initial_amount values are not certified.
        $individualQuery = $this->windowed('customer_vouchers as v')
            ->whereNotNull('v.external_txn_id')
            ->where(function ($query) {
                $query->whereIn('v.status', [
                    'active',
                    'partially_redeemed',
                    'fully_redeemed',
                ])->orWhere(function ($cancelled) {
                    $cancelled->where('v.status', 'cancelled')
                        ->where('v.transaction_status', 'SUCCESSFUL');
                });
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('customer_voucher_batch_items as bi')
                    ->whereColumn('bi.customer_voucher_id', 'v.id');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('bulk_order_items as boi')
                    ->whereColumn('boi.customer_voucher_id', 'v.id');
            });
        if ($this->merchantId !== null) {
            $individualQuery->where('v.merchant_id', $this->merchantId);
        }
        $individual = $individualQuery->selectRaw('COUNT(DISTINCT v.id) AS row_count')->first();

        return [
            'individual_vouchers' => [
                'count' => (int) ($individual->row_count ?? 0),
                'collected_amount' => null,
                'face_value' => null,
            ],
            'group_vouchers' => [
                'count' => (int) ($batch->row_count ?? 0),
                'collected_amount' => self::money($batch->collected_sum ?? null),
                'face_value' => self::money($batch->face_sum ?? null),
            ],
            'corporate_bulk' => [
                'count' => (int) ($bulk->row_count ?? 0),
                'collected_amount' => (int) ($bulk->collected_present ?? 0) > 0 ? self::money($bulk->collected_sum) : null,
                'face_value' => self::money($bulk->face_sum ?? null),
            ],
            'topups' => [
                'count' => (int) ($topup->row_count ?? 0),
                'collected_amount' => self::money($topup->collected_sum ?? null),
                'face_value' => null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedFees(): array
    {
        $query = $this->windowed('customer_vouchers')->selectRaw('COUNT(*) AS row_count');
        foreach (self::FEE_COLUMNS as $column) {
            $query->selectRaw("SUM({$column}) AS {$column}_sum")
                ->selectRaw("COUNT({$column}) AS {$column}_present");
        }
        $row = $query->first();
        $rowCount = (int) ($row->row_count ?? 0);

        $columns = [];
        foreach (self::FEE_COLUMNS as $column) {
            $present = (int) ($row->{$column.'_present'} ?? 0);
            $columns[$column] = [
                'sum' => $present > 0 ? self::money($row->{$column.'_sum'}) : null,
                'rows_with_value' => $present,
                'rows_null' => $rowCount - $present,
            ];
        }

        return [
            'scope' => 'all customer_vouchers rows created in the period, any status',
            'certified' => false,
            'columns' => $columns,
        ];
    }

    /**
     * @return list<array{date: string, value: int|float}>
     */
    private function successfulRedemptionTrend(): array
    {
        $successful = array_keys(array_filter(self::REDEMPTION_OUTCOMES, fn ($outcome) => $outcome === 'successful'));

        $buckets = $this->windowed('voucher_redemptions')
            ->whereIn('status', $successful)
            ->selectRaw('SUBSTR(created_at, 1, 13) AS hour_bucket')
            ->selectRaw('SUM(amount) AS amount_sum')
            ->groupBy('hour_bucket')
            ->get();

        $byDay = [];
        foreach ($buckets as $bucket) {
            $day = CarbonImmutable::createFromFormat('Y-m-d H', (string) $bucket->hour_bucket, self::storageTimezone())
                ->setTimezone(self::reportTimezone())
                ->toDateString();
            $byDay[$day] = ($byDay[$day] ?? 0.0) + (float) $bucket->amount_sum;
        }

        $points = [];
        for ($day = $this->fromDay; $day->lessThanOrEqualTo($this->toDay); $day = $day->addDay()) {
            $date = $day->toDateString();
            $points[] = ['date' => $date, 'value' => self::money($byDay[$date] ?? 0) ?? 0];
        }

        return $points;
    }

    /**
     * @param  array<string, int>  $categories
     * @param  array<string, array{count: int, amount: int|float}>  $redemptions
     * @return list<array{code: string, label: string, count: int, href: null, event: string}>
     */
    private function attention(array $categories, array $redemptions): array
    {
        $items = [
            ['vouchers_pending_collection', 'Vouchers awaiting a collection outcome (PENDING or CREATED)', $categories['pending'], 'PURCHASE'],
            ['payouts_pending', 'Redemptions awaiting payout (PENDING_PAYOUT)', $redemptions['pending']['count'], 'REDEMPTION'],
            ['payouts_failed', 'Redemptions with a failed payout', $redemptions['failed']['count'], 'REDEMPTION'],
            ['redemptions_unverified', 'Redemptions marked completed without a payout outcome', $redemptions['unverified']['count'], 'REDEMPTION'],
        ];

        $attention = [];
        foreach ($items as [$code, $label, $count, $event]) {
            if ($count > 0) {
                $attention[] = ['code' => $code, 'label' => $label, 'count' => $count, 'href' => null, 'event' => $event];
            }
        }

        return $attention;
    }

    private function purchaseRows(?string $status, ?string $search): Builder
    {
        $query = $this->windowed('customer_vouchers')->select([
            $this->connection()->raw("'PURCHASE' AS event"),
            $this->connection()->raw('1 AS event_rank'),
            'id AS source_id',
            'created_at AS occurred_at',
            'id AS customer_voucher_id',
            'voucher_code',
            'amount AS value',
            'status',
            'transaction_status AS detail_status',
            'agent_name AS operator_name',
            'merchant_name',
            'merchant_id',
            $this->connection()->raw('NULL AS application_reference'),
            'external_txn_id AS provider_financial_id',
        ]);

        return $this->applyRowFilters($query, $status, $search, ['voucher_code', 'external_txn_id']);
    }

    private function redemptionRows(?string $status, ?string $search): Builder
    {
        $query = $this->windowed('voucher_redemptions')->select([
            $this->connection()->raw("'REDEMPTION' AS event"),
            $this->connection()->raw('2 AS event_rank'),
            'id AS source_id',
            'created_at AS occurred_at',
            $this->connection()->raw('NULL AS customer_voucher_id'),
            'voucher_code',
            'amount AS value',
            'status',
            $this->connection()->raw('NULL AS detail_status'),
            'agent_name AS operator_name',
            'merchant_name',
            'merchant_id',
            'txn_id AS application_reference',
            'ext_id AS provider_financial_id',
        ]);

        return $this->applyRowFilters($query, $status, $search, ['voucher_code', 'txn_id', 'ext_id']);
    }

    private function refundRows(?string $status, ?string $search): Builder
    {
        $query = $this->windowed('voucher_refunds')->select([
            $this->connection()->raw("'REFUND' AS event"),
            $this->connection()->raw('3 AS event_rank'),
            'id AS source_id',
            'created_at AS occurred_at',
            $this->connection()->raw('NULL AS customer_voucher_id'),
            'voucher_code',
            'amount AS value',
            'status',
            $this->connection()->raw('NULL AS detail_status'),
            $this->connection()->raw('NULL AS operator_name'),
            'merchant_name',
            'merchant_id',
            'txn_id AS application_reference',
            'ext_id AS provider_financial_id',
        ]);

        return $this->applyRowFilters($query, $status, $search, ['voucher_code', 'txn_id', 'ext_id']);
    }

    /**
     * @param  list<string>  $searchColumns
     */
    private function applyRowFilters(Builder $query, ?string $status, ?string $search, array $searchColumns): Builder
    {
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($search !== null) {
            $query->where(function (Builder $nested) use ($search, $searchColumns) {
                foreach ($searchColumns as $column) {
                    $nested->orWhere($column, $search);
                }
            });
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeActivityRow(object $row): array
    {
        $event = (string) $row->event;
        $status = $row->status === null ? null : (string) $row->status;

        [$outcome, $lifecycle] = match ($event) {
            'PURCHASE' => [
                self::collectionOutcome($row->detail_status === null ? null : (string) $row->detail_status),
                self::VOUCHER_STATUS_CATEGORIES[(string) $status] ?? 'unclassified',
            ],
            'REDEMPTION' => [self::REDEMPTION_OUTCOMES[(string) $status] ?? 'unclassified', 'redemption'],
            default => [self::REFUND_OUTCOMES[(string) $status] ?? 'unclassified', 'refund'],
        };

        return [
            'occurred_at' => $row->occurred_at === null
                ? null
                : CarbonImmutable::parse((string) $row->occurred_at, self::storageTimezone())
                    ->setTimezone(self::reportTimezone())
                    ->toIso8601String(),
            'event' => $event,
            'source_id' => (int) $row->source_id,
            'customer_voucher_id' => $row->customer_voucher_id === null ? null : (int) $row->customer_voucher_id,
            'voucher_code' => $row->voucher_code,
            'value' => self::money($row->value),
            'status' => $status,
            'outcome' => $outcome,
            'lifecycle' => $lifecycle,
            'operator_name' => $row->operator_name,
            'merchant_name' => $row->merchant_name,
            'merchant_id' => $row->merchant_id === null ? null : (int) $row->merchant_id,
            'outlet_id' => null,
            'agent_id' => null,
            'application_reference' => $row->application_reference,
            'provider_financial_id' => $row->provider_financial_id,
        ];
    }

    /**
     * Whole amounts are returned as integers, otherwise rounded to 2 decimals.
     */
    private static function money(mixed $value): int|float|null
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $rounded = round((float) $value, 2);

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }
}
