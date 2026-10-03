<?php

namespace App\Services\WebCustomerAuth;

use App\Models\WebCustomerOtpChallenge;
use App\Services\WebCustomerAuth\Delivery\WebOtpDelivery;
use App\Services\WebCustomerAuth\Delivery\WebOtpDeliveryUnavailable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Issue and verify Stage 34 Web OTP challenges.
 *
 * Codes are stored only as Hash::make() digests, expire, allow a bounded
 * number of attempts, and are single use. Purposes never share a challenge.
 *
 * A verified enrollment code is exchanged for a random verification token.
 * Only its SHA-256 is kept, in otp_hash behind VERIFIED_PREFIX, so the code
 * can no longer be checked, and expires_at is moved to the token's expiry.
 * Completing enrollment sets consumed_at, which makes the token single use.
 */
final class WebCustomerOtpService
{
    public function __construct(private readonly WebOtpDelivery $delivery)
    {
    }

    public function ensureDeliveryAvailable(): void
    {
        if (! $this->delivery->isAvailable()) {
            throw WebCustomerAuthException::otpUnavailable();
        }
    }

    /**
     * Applied identically whether or not the number is registered, so the
     * cooldown cannot be used to discover accounts.
     */
    public function enforceCooldown(string $purpose, string $canonical): void
    {
        $key = 'web-customer-otp-issue:'.$purpose.':'.$canonical;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw WebCustomerAuthException::otpCooldown(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, $this->cooldownSeconds());
    }

    public function issue(string $purpose, string $canonical, ?int $customerId): void
    {
        $length = (int) config('web_customer_auth.otp.length', 6);
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $cooldown = $this->cooldownSeconds();

        [$challenge, $retryAfter] = DB::transaction(function () use ($purpose, $canonical, $customerId, $code, $cooldown) {
            // Durable backstop for the cache-based cooldown.
            $recent = WebCustomerOtpChallenge::query()
                ->where('msisdn', $canonical)
                ->where('purpose', $purpose)
                ->where('last_sent_at', '>', now()->subSeconds($cooldown))
                ->orderByDesc('last_sent_at')
                ->lockForUpdate()
                ->first();

            if ($recent !== null) {
                return [null, $cooldown - (int) abs($recent->last_sent_at->diffInSeconds(now()))];
            }

            WebCustomerOtpChallenge::query()
                ->where('msisdn', $canonical)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return [WebCustomerOtpChallenge::create([
                'customer_id' => $customerId,
                'msisdn' => $canonical,
                'purpose' => $purpose,
                'otp_hash' => Hash::make($code),
                'attempts' => 0,
                'max_attempts' => (int) config('web_customer_auth.otp.max_attempts', 5),
                'expires_at' => now()->addMinutes((int) config('web_customer_auth.otp.ttl_minutes', 10)),
                'last_sent_at' => now(),
            ]), 0];
        });

        if ($challenge === null) {
            throw WebCustomerAuthException::otpCooldown($retryAfter);
        }

        try {
            $this->delivery->send($canonical, $code, $purpose);
        } catch (WebOtpDeliveryUnavailable) {
            $challenge->delete();

            throw WebCustomerAuthException::otpUnavailable();
        } catch (Throwable $exception) {
            $challenge->delete();
            Log::warning('Web customer OTP delivery failed.', [
                'purpose' => $purpose,
                'exception' => $exception::class,
            ]);

            throw WebCustomerAuthException::otpUnavailable();
        }
    }

    /**
     * Check a code against the newest open challenge and, on success, run
     * $onVerified with the locked challenge inside the same transaction.
     *
     * A wrong attempt is committed before the failure is reported, so the
     * attempt limit cannot be bypassed by a rolled-back transaction. If
     * $onVerified throws, its work is rolled back and the exception propagates.
     */
    public function verify(string $purpose, string $canonical, string $code, Closure $onVerified): mixed
    {
        [$result, $outcome] = DB::transaction(function () use ($purpose, $canonical, $code, $onVerified) {
            $challenge = WebCustomerOtpChallenge::query()
                ->where('msisdn', $canonical)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->where('otp_hash', 'not like', WebCustomerOtpChallenge::VERIFIED_PREFIX.'%')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->isExpired()) {
                return [null, 'invalid'];
            }

            if ($challenge->attemptsExhausted()) {
                return [null, 'exhausted'];
            }

            if (! Hash::check($code, $challenge->otp_hash)) {
                $challenge->forceFill(['attempts' => $challenge->attempts + 1])->save();

                return [null, $challenge->attemptsExhausted() ? 'exhausted' : 'invalid'];
            }

            return [$onVerified($challenge), 'verified'];
        });

        return match ($outcome) {
            'verified' => $result,
            'exhausted' => throw WebCustomerAuthException::otpAttemptsExceeded(),
            default => throw WebCustomerAuthException::otpInvalid(),
        };
    }

    /**
     * Replace the verified code with a single-use verification token.
     */
    public function authorizeEnrollment(WebCustomerOtpChallenge $challenge): array
    {
        $token = Str::random(64);
        $expiresAt = now()->addMinutes((int) config('web_customer_auth.otp.verified_ttl_minutes', 15));

        $challenge->forceFill([
            'otp_hash' => WebCustomerOtpChallenge::VERIFIED_PREFIX.hash('sha256', $token),
            'expires_at' => $expiresAt,
        ])->save();

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Must be called inside a transaction; the row stays locked until commit.
     */
    public function lockEnrollmentAuthorization(string $token, string $canonical): ?WebCustomerOtpChallenge
    {
        return WebCustomerOtpChallenge::query()
            ->where('otp_hash', WebCustomerOtpChallenge::VERIFIED_PREFIX.hash('sha256', $token))
            ->where('purpose', WebCustomerOtpChallenge::PURPOSE_ENROLL)
            ->where('msisdn', $canonical)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->lockForUpdate()
            ->first();
    }

    private function cooldownSeconds(): int
    {
        return (int) config('web_customer_auth.otp.resend_cooldown_seconds', 60);
    }
}
