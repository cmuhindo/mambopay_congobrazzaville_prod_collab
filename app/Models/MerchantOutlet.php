<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MerchantOutlet extends Model
{
    protected $table = 'merchant_branches';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'merchant_id',
        'name',
        'outlet_code',
        'msisdn',
        'payout_msisdn',
        'address',
        'status',
    ];

    protected $casts = [
        'merchant_id' => 'integer',
    ];

    public function getNameAttribute(): ?string
    {
        return $this->attributes['branch_name'] ?? null;
    }

    public function setNameAttribute($value): void
    {
        $this->attributes['branch_name'] = $value;
    }

    public function getOutletCodeAttribute(): ?string
    {
        return isset($this->attributes['id'])
            ? 'BRANCH-'.$this->attributes['id']
            : null;
    }

    public function getMsisdnAttribute(): ?string
    {
        return $this->attributes['collection_msisdn'] ?? null;
    }

    public function setMsisdnAttribute($value): void
    {
        $this->attributes['collection_msisdn'] = $value;
    }

    public function getPayoutMsisdnAttribute(): ?string
    {
        return $this->attributes['collection_msisdn'] ?? null;
    }

    public function getAddressAttribute(): ?string
    {
        return $this->attributes['branch_address'] ?? null;
    }

    public function setAddressAttribute($value): void
    {
        $this->attributes['branch_address'] = $value;
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForMerchant(Builder $query, int $merchantId): Builder
    {
        return $query->where('merchant_id', $merchantId);
    }

    public function isActive(): bool
    {
        return (string) $this->status === self::STATUS_ACTIVE;
    }
}
