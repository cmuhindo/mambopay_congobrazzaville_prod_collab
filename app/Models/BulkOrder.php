<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Corporate bulk submission. Orchestration only: no payment and no voucher.
 */
class BulkOrder extends Model
{
    public const STATE_DRAFT = 'draft';

    public const STATE_SUBMITTED = 'submitted';

    public const STATE_PROCESSING = 'processing';

    public const STATE_COMPLETED = 'completed';

    public const STATE_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATE_FAILED = 'failed';

    public const STATE_CANCELLED = 'cancelled';

    public const SCOPE_ALL = 'ALL';

    public const SCOPE_SPECIFIC = 'SPECIFIC';

    public const SCOPES = [
        self::SCOPE_ALL,
        self::SCOPE_SPECIFIC,
    ];

    public const STATES = [
        self::STATE_DRAFT,
        self::STATE_SUBMITTED,
        self::STATE_PROCESSING,
        self::STATE_COMPLETED,
        self::STATE_COMPLETED_WITH_ERRORS,
        self::STATE_FAILED,
        self::STATE_CANCELLED,
    ];

    protected $fillable = [
        'customer_id',
        'client_reference',
        'idempotency_key',
        'request_hash',
        'template_version_id',
        'orchestration_state',
        'merchant_scope',
        'merchant_id',
        'category_id',
        'logical_upload_fingerprint',
        'logical_fingerprint_slot',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BulkOrderItem::class);
    }

    /**
     * @return array{total: int, pending: int, submitting: int, submitted: int, rejected: int, failed: int}
     */
    public function derivedCounts(): array
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        $counts = [
            'total' => $items->count(),
            'pending' => 0,
            'submitting' => 0,
            'submitted' => 0,
            'rejected' => 0,
            'failed' => 0,
        ];

        foreach ($items as $item) {
            $state = (string) $item->orchestration_state;
            if (array_key_exists($state, $counts)) {
                $counts[$state]++;
            }
        }

        return $counts;
    }
}
