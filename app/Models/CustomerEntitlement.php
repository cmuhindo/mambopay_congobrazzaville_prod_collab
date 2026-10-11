<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Customer account classification and bulk-purchase entitlement.
 *
 * One row per customer. A missing row is Individual, bulk disabled, and not
 * eligible. This is not customers.user_type and not customers.status.
 */
class CustomerEntitlement extends Model
{
    public const ACCOUNT_INDIVIDUAL = 'individual';

    public const ACCOUNT_CORPORATE = 'corporate';

    public const BULK_STATUS_ACTIVE = 'active';

    public const BULK_STATUS_SUSPENDED = 'suspended';

    public const ACCOUNT_TYPES = [
        self::ACCOUNT_INDIVIDUAL,
        self::ACCOUNT_CORPORATE,
    ];

    public const BULK_STATUSES = [
        self::BULK_STATUS_ACTIVE,
        self::BULK_STATUS_SUSPENDED,
    ];

    protected $fillable = [
        'customer_id',
        'account_type',
        'bulk_purchase_enabled',
        'bulk_purchase_status',
        'suspension_reason',
        'updated_by',
    ];

    protected $casts = [
        'bulk_purchase_enabled' => 'boolean',
        'updated_by' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
