<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;

/**
 * Stage 34 Web sign-in state for one canonical `customers` row.
 *
 * This is not a second identity. customers.passcode remains authoritative;
 * web_pin_hash is a derived copy refreshed on every successful Web login and
 * is never sufficient on its own to authenticate. web_identifier is the
 * customer's canonical E.164 MSISDN.
 *
 * Web customer tokens are owned by this model, so they can never satisfy the
 * staff (`User`) or Development `customer` guards.
 */
class WebCustomerCredential extends Model
{
    use HasApiTokens;

    public const STATUS_ACTIVE = 'active';

    protected $table = 'web_customer_credentials';

    protected $fillable = [
        'customer_id',
        'web_identifier',
        'web_pin_hash',
        'status',
        'failed_login_attempts',
        'locked_until',
        'enrolled_at',
        'last_login_at',
    ];

    protected $hidden = [
        'web_pin_hash',
    ];

    protected $casts = [
        'failed_login_attempts' => 'integer',
        'locked_until' => 'datetime',
        'enrolled_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
