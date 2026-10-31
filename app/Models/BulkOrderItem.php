<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee line on a bulk order. The voucher link stays null until a
 * later handoff. Payment state is never stored here.
 */
class BulkOrderItem extends Model
{
    public const STATE_PENDING = 'pending';

    public const STATE_SUBMITTING = 'submitting';

    public const STATE_SUBMITTED = 'submitted';

    public const STATE_REJECTED = 'rejected';

    public const STATE_FAILED = 'failed';

    public const STATES = [
        self::STATE_PENDING,
        self::STATE_SUBMITTING,
        self::STATE_SUBMITTED,
        self::STATE_REJECTED,
        self::STATE_FAILED,
    ];

    public const REASON_INVALID_EMPLOYEE_MSISDN = 'invalid_employee_msisdn';

    public const REASON_INVALID_CATEGORY = 'invalid_category';

    public const REASON_INVALID_VALIDITY = 'invalid_validity';

    public const REASON_INVALID_PERSONAL_MESSAGE = 'invalid_personal_message';

    public const REASON_INVALID_CUSTOM_FIELD = 'invalid_custom_field';

    protected $fillable = [
        'bulk_order_id',
        'employee_name',
        'employee_msisdn',
        'category_id',
        'validity_id',
        'requested_amount',
        'personal_message',
        'custom_fields',
        'item_fingerprint',
        'merchant_scope',
        'merchant_code',
        'merchant_id',
        'customer_voucher_id',
        'orchestration_state',
        'rejection_reason',
    ];

    protected $casts = [
        'custom_fields' => 'array',
    ];

    public function bulkOrder(): BelongsTo
    {
        return $this->belongsTo(BulkOrder::class);
    }

    public function customerVoucher(): BelongsTo
    {
        return $this->belongsTo(CustomerVoucher::class, 'customer_voucher_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }

    public function validity(): BelongsTo
    {
        return $this->belongsTo(voucherValidity::class, 'validity_id');
    }
}
