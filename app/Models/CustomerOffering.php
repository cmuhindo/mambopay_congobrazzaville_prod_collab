<?php

namespace App\Models;

use App\Support\CustomerOfferingKinds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class CustomerOffering extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'kind',
        'title',
        'short_description',
        'detailed_description',
        'terms',
        'image_path',
        'category_id',
        'merchant_id',
        'outlet_id',
        'validity_id',
        'voucher_id',
        'display_order',
        'featured',
        'status',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'featured' => 'boolean',
        'display_order' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(MerchantOutlet::class, 'outlet_id');
    }

    public function validity(): BelongsTo
    {
        return $this->belongsTo(voucherValidity::class, 'validity_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    public function isPurchaseable(): bool
    {
        return CustomerOfferingKinds::isPurchaseable((string) $this->kind);
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return Storage::disk('public')->url($this->image_path);
    }

    public function scopeOfKind(Builder $query, ?string $kind): Builder
    {
        if ($kind === null || $kind === '') {
            return $query;
        }

        return $query->where('kind', $kind);
    }
}
