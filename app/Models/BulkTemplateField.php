<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkTemplateField extends Model
{
    public const TYPE_TEXT = 'text';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DATE = 'date';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_SELECT = 'select';

    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_NUMBER,
        self::TYPE_DATE,
        self::TYPE_BOOLEAN,
        self::TYPE_SELECT,
    ];

    public const SYSTEM_KEYS = [
        'employee_name',
        'employee_msisdn',
        'category_id',
        'merchant_code',
        'validity_id',
        'amount',
        'personal_message',
    ];

    /**
     * Coverage controls that are not employee-row columns. category_id and
     * merchant_code are per recipient. merchant_scope and merchant_id stay
     * reserved so a custom field cannot reuse them.
     */
    public const ORDER_LEVEL_KEYS = [
        'merchant_scope',
        'merchant_id',
    ];

    protected $fillable = [
        'bulk_template_version_id',
        'field_key',
        'label',
        'description',
        'data_type',
        'is_required',
        'display_order',
        'is_system',
        'is_active',
        'options',
    ];

    protected $casts = [
        'is_required' => 'boolean',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
        'display_order' => 'integer',
        'options' => 'array',
    ];

    public function version(): BelongsTo
    {
        return $this->belongsTo(BulkTemplateVersion::class, 'bulk_template_version_id');
    }
}
