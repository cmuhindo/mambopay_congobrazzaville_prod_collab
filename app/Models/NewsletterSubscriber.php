<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Home "Stay in the loop" mailing list row.
 *
 * Email is the unique identity. Customer accounts are MSISDN-keyed and have
 * no email column, so a subscription may optionally record who submitted it.
 */
class NewsletterSubscriber extends Model
{
    public const STATUS_SUBSCRIBED = 'subscribed';

    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    protected $fillable = [
        'email',
        'customer_id',
        'status',
        'unsubscribe_token',
        'subscribed_at',
        'unsubscribed_at',
    ];

    protected $hidden = [
        'unsubscribe_token',
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'subscribed_at' => 'datetime',
        'unsubscribed_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isSubscribed(): bool
    {
        return $this->status === self::STATUS_SUBSCRIBED;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SUBSCRIBED);
    }

    public static function newUnsubscribeToken(): string
    {
        return Str::lower(Str::random(64));
    }

    public function ensureUnsubscribeToken(): string
    {
        if (is_string($this->unsubscribe_token) && $this->unsubscribe_token !== '') {
            return $this->unsubscribe_token;
        }

        $this->unsubscribe_token = self::newUnsubscribeToken();
        $this->save();

        return $this->unsubscribe_token;
    }
}
