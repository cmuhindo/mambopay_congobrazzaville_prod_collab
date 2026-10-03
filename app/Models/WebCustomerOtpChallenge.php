<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One-time code issued for Web enrollment or Web PIN recovery.
 *
 * Isolated from the legacy customer OTP tables. otp_hash holds either the
 * Hash::make() digest of the code, or — once an enrollment code has been
 * verified — VERIFIED_PREFIX followed by the SHA-256 of the single-use
 * verification token. The plain code and token are never stored.
 */
class WebCustomerOtpChallenge extends Model
{
    public const PURPOSE_ENROLL = 'enroll';

    public const PURPOSE_PIN_RESET = 'pin_reset';

    public const VERIFIED_PREFIX = 'verified:';

    protected $table = 'web_customer_otp_challenges';

    protected $fillable = [
        'customer_id',
        'msisdn',
        'otp_hash',
        'purpose',
        'expires_at',
        'consumed_at',
        'attempts',
        'max_attempts',
        'last_sent_at',
    ];

    protected $hidden = [
        'otp_hash',
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'last_sent_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }

    public function attemptsExhausted(): bool
    {
        return $this->attempts >= $this->max_attempts;
    }

    public function isVerified(): bool
    {
        return str_starts_with((string) $this->otp_hash, self::VERIFIED_PREFIX);
    }
}
