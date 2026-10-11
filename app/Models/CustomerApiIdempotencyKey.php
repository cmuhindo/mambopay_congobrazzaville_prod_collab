<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerApiIdempotencyKey extends Model
{
    protected $fillable = [
        'customer_id',
        'key',
        'request_hash',
        'status',
        'http_status',
        'response_body',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
