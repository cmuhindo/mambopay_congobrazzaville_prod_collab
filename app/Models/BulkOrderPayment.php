<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aggregate corporate collection for one bulk order.
 *
 * Employees are not payers. This row is not a voucher and not an
 * individual Mobile Money transaction.
 */
class BulkOrderPayment extends Model
{
    public const UNPAID = 'unpaid';

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const FAILED = 'failed';

    public const RECONCILIATION_REQUIRED = 'reconciliation_required';

    protected $fillable = [
        'bulk_order_id',
        'reference',
        'face_total',
        'expected_amount',
        'currency',
        'state',
        'provider_amount',
        'provider_currency',
        'provider_status',
        'provider_reference',
    ];

    public function bulkOrder(): BelongsTo
    {
        return $this->belongsTo(BulkOrder::class);
    }
}
