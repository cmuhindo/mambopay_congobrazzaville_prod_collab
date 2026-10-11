<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Curated Customer Home "Popular with Congolese" membership.
 *
 * Points at an existing merchant. Does not store a second logo or merchant.
 * Removing a row does not delete the merchant.
 */
class PopularMerchant extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    /**
     * Home is a horizontally scrolling strip. This cap prevents unbounded
     * admin lists from drowning the section while still allowing more cards
     * than fit in one viewport.
     */
    public const MAX_ENTRIES = 24;

    protected $fillable = [
        'merchant_id',
        'display_order',
        'status',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'merchant_id' => 'integer',
        'display_order' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }

    /**
     * Date-picker values are calendar days in the application timezone.
     * Start is the beginning of that day; end is inclusive through that day.
     */
    public function setStartsAtAttribute(mixed $value): void
    {
        $this->attributes['starts_at'] = self::normalizeScheduleDate($value, false);
    }

    public function setEndsAtAttribute(mixed $value): void
    {
        $this->attributes['ends_at'] = self::normalizeScheduleDate($value, true);
    }

    private static function normalizeScheduleDate(mixed $value, bool $endOfDay): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parsed = $value instanceof Carbon ? $value->copy() : Carbon::parse($value);

        return $endOfDay ? $parsed->endOfDay() : $parsed->startOfDay();
    }

    /**
     * Active curated rows whose merchant is still operational.
     *
     * Inactive Popular status, inactive merchants, and missing merchants are
     * omitted so Customer Home never renders a broken card.
     */
    public function scopeVisibleToCustomer(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $inner) use ($now) {
                $inner->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $inner) use ($now) {
                $inner->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            })
            ->whereHas('merchant', function (Builder $merchant) {
                $merchant->where('status', 'active');
            })
            ->with(['merchant'])
            ->orderBy('display_order')
            ->orderBy('id')
            ->limit(self::MAX_ENTRIES);
    }
}
