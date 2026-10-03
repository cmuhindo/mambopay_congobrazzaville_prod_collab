<?php

namespace App\Services\WebCustomerAuth;

use RuntimeException;

/**
 * A controlled Web-auth failure carrying its HTTP status and stable code.
 *
 * Messages are user-facing and must never contain a PIN, passcode, OTP,
 * hash or token.
 */
final class WebCustomerAuthException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode,
        public readonly array $meta = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidCredentials(): self
    {
        return new self('Invalid phone number or PIN.', 401, 'INVALID_CREDENTIALS');
    }

    public static function locked(int $retryAfterSeconds): self
    {
        return new self(
            'Too many failed attempts. Try again later.',
            423,
            'ACCOUNT_LOCKED',
            ['retry_after' => max(1, $retryAfterSeconds)],
        );
    }

    public static function inactive(): self
    {
        return new self('This account is not active.', 403, 'ACCOUNT_INACTIVE');
    }

    public static function otpUnavailable(): self
    {
        return new self(
            'Verification codes are temporarily unavailable. Please try again later.',
            503,
            'OTP_DELIVERY_UNAVAILABLE',
        );
    }

    public static function otpInvalid(): self
    {
        return new self('The verification code is invalid or has expired.', 422, 'OTP_INVALID');
    }

    public static function otpAttemptsExceeded(): self
    {
        return new self(
            'Too many incorrect codes. Request a new verification code.',
            429,
            'OTP_ATTEMPTS_EXCEEDED',
        );
    }

    public static function otpCooldown(int $retryAfterSeconds): self
    {
        return new self(
            'Please wait before requesting another code.',
            429,
            'OTP_COOLDOWN',
            ['retry_after' => max(1, $retryAfterSeconds)],
        );
    }
}
