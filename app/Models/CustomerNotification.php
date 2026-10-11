<?php

namespace App\Models;

use App\Support\ContainsLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerNotification extends Model
{
    protected $fillable = [
        'customer_id',
        'type',
        'title',
        'body',
        'reference_type',
        'reference_id',
        'metadata',
        'dedupe_key',
        'read_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'read_at' => 'datetime',
        'reference_id' => 'integer',
        'customer_id' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    public function scopeMatchingSearch(Builder $query, ?string $term): Builder
    {
        $like = ContainsLike::pattern((string) $term);
        if ($like === null) {
            return $query;
        }

        return $query->where(function (Builder $builder) use ($like) {
            $builder->whereRaw('LOWER(customer_notifications.type) LIKE ? ESCAPE ?', [$like, '\\'])
                ->orWhereRaw('LOWER(title) LIKE ? ESCAPE ?', [$like, '\\'])
                ->orWhereRaw('LOWER(body) LIKE ? ESCAPE ?', [$like, '\\'])
                ->orWhereRaw('LOWER(metadata) LIKE ? ESCAPE ?', [$like, '\\']);
        });
    }
}
