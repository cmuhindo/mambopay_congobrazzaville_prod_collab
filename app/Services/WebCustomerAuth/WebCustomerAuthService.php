<?php

namespace App\Services\WebCustomerAuth;

use App\Models\Customer;
use App\Models\WebCustomerCredential;
use App\Models\WebCustomerOtpChallenge;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Stage 34 cross-channel Web authentication for the canonical customer.
 *
 * customers.passcode is the credential of record: the App/USSD channels compare
 * it directly, so it is read and written as-is and never hashed here. Every
 * PIN write updates customers.passcode and web_pin_hash in one transaction.
 */
final class WebCustomerAuthService
{
    public const USER_TYPE = 'customer';

    public const STATUS_ACTIVE = 'active';

    public function __construct(private readonly WebCustomerOtpService $otp)
    {
    }

    public function login(string $msisdn, string $pin): array
    {
        $canonical = WebCustomerMsisdn::canonical($msisdn);
        $customer = $canonical === null ? null : $this->uniqueCustomer($canonical);

        if ($customer === null) {
            throw WebCustomerAuthException::invalidCredentials();
        }

        $credential = $this->credentialFor($customer);

        if ($credential?->isLocked()) {
            throw WebCustomerAuthException::locked($this->secondsUntilUnlocked($credential));
        }

        if (! $this->passcodeMatches($customer, $pin)) {
            if ($credential !== null && $this->recordFailure($credential)) {
                throw WebCustomerAuthException::locked($this->secondsUntilUnlocked($credential->refresh()));
            }

            throw WebCustomerAuthException::invalidCredentials();
        }

        $this->assertEligible($customer);

        if ($credential !== null && ! $credential->isActive()) {
            throw WebCustomerAuthException::inactive();
        }

        return DB::transaction(function () use ($customer, $pin, $canonical) {
            $credential = $this->syncCredential($customer, $pin, $canonical);
            $credential->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
                'last_login_at' => now(),
            ])->save();

            return $this->issueToken($credential, $customer);
        });
    }

    public function logout(WebCustomerCredential $credential): void
    {
        $credential->currentAccessToken()?->delete();
    }

    public function requestEnrollment(string $canonical): void
    {
        $this->otp->ensureDeliveryAvailable();
        $this->otp->enforceCooldown(WebCustomerOtpChallenge::PURPOSE_ENROLL, $canonical);

        // A registered number gets the same response but no code.
        if ($this->customersMatching($canonical)->isNotEmpty()) {
            return;
        }

        $this->otp->issue(WebCustomerOtpChallenge::PURPOSE_ENROLL, $canonical, null);
    }

    public function verifyEnrollment(string $canonical, string $code): array
    {
        $authorization = $this->otp->verify(
            WebCustomerOtpChallenge::PURPOSE_ENROLL,
            $canonical,
            $code,
            fn (WebCustomerOtpChallenge $challenge) => $this->otp->authorizeEnrollment($challenge),
        );

        return [
            'verification_token' => $authorization['token'],
            'expires_at' => $authorization['expires_at']->toIso8601String(),
        ];
    }

    /**
     * @param  array{msisdn: string, verification_token: string, pin: string, first_name: string, last_name: string, gender?: ?string, date_of_birth?: ?string}  $input
     */
    public function completeEnrollment(string $canonical, array $input): array
    {
        $lock = Cache::lock('web-customer-enroll:'.$canonical, 10);
        if (! $lock->get()) {
            throw new WebCustomerAuthException(
                'An enrollment for this number is already in progress.',
                409,
                'ENROLLMENT_IN_PROGRESS',
            );
        }

        try {
            return DB::transaction(function () use ($canonical, $input) {
                $challenge = $this->otp->lockEnrollmentAuthorization($input['verification_token'], $canonical);
                if ($challenge === null) {
                    throw new WebCustomerAuthException(
                        'The phone verification is invalid or has expired. Verify your number again.',
                        422,
                        'VERIFICATION_INVALID',
                    );
                }

                if ($this->customersMatching($canonical)->isNotEmpty()) {
                    throw $this->msisdnTaken();
                }

                $attributes = [
                    'msisdn' => WebCustomerMsisdn::forStorage($canonical),
                    'first_name' => $input['first_name'],
                    'last_name' => $input['last_name'],
                    'passcode' => $input['pin'],
                    'registration_date' => now()->toDateString(),
                    'user_type' => self::USER_TYPE,
                    'status' => self::STATUS_ACTIVE,
                ];
                foreach (['gender', 'date_of_birth'] as $optional) {
                    if (($input[$optional] ?? null) !== null) {
                        $attributes[$optional] = $input[$optional];
                    }
                }

                $customer = new Customer();
                $customer->forceFill($attributes)->save();

                $this->assertIdentifierAvailable($canonical, (int) $customer->getKey());

                $credential = new WebCustomerCredential();
                $credential->forceFill([
                    'customer_id' => $customer->getKey(),
                    'web_identifier' => $canonical,
                    'web_pin_hash' => Hash::make($input['pin']),
                    'status' => WebCustomerCredential::STATUS_ACTIVE,
                    'failed_login_attempts' => 0,
                    'enrolled_at' => now(),
                    'last_login_at' => now(),
                ])->save();

                $challenge->forceFill([
                    'customer_id' => $customer->getKey(),
                    'consumed_at' => now(),
                ])->save();

                return $this->issueToken($credential, $customer->refresh());
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw $this->msisdnTaken();
            }

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    public function changePin(WebCustomerCredential $credential, string $currentPin, string $newPin): void
    {
        $customer = Customer::query()->whereKey($credential->customer_id)->first();
        if ($customer === null) {
            throw WebCustomerAuthException::inactive();
        }

        if ($credential->isLocked()) {
            throw WebCustomerAuthException::locked($this->secondsUntilUnlocked($credential));
        }

        if (! $this->passcodeMatches($customer, $currentPin)) {
            if ($this->recordFailure($credential)) {
                throw WebCustomerAuthException::locked($this->secondsUntilUnlocked($credential->refresh()));
            }

            throw new WebCustomerAuthException('The current PIN is incorrect.', 422, 'CURRENT_PIN_INVALID');
        }

        if (hash_equals($currentPin, $newPin)) {
            throw new WebCustomerAuthException('Choose a PIN different from the current one.', 422, 'PIN_UNCHANGED');
        }

        DB::transaction(fn () => $this->writePin($customer, $newPin));
    }

    public function requestPinReset(string $canonical): void
    {
        $this->otp->ensureDeliveryAvailable();
        $this->otp->enforceCooldown(WebCustomerOtpChallenge::PURPOSE_PIN_RESET, $canonical);

        $customer = $this->uniqueCustomer($canonical);
        if ($customer === null || ! $this->isEligible($customer)) {
            return;
        }

        $this->otp->issue(WebCustomerOtpChallenge::PURPOSE_PIN_RESET, $canonical, (int) $customer->getKey());
    }

    /**
     * The code is checked and consumed in the same transaction as the PIN
     * write, so a reset code is single use and no intermediate state exists.
     */
    public function resetPin(string $canonical, string $code, string $newPin): void
    {
        $this->otp->verify(
            WebCustomerOtpChallenge::PURPOSE_PIN_RESET,
            $canonical,
            $code,
            function (WebCustomerOtpChallenge $challenge) use ($newPin) {
                $customer = $challenge->customer_id === null
                    ? null
                    : Customer::query()->whereKey($challenge->customer_id)->first();
                if ($customer === null || ! $this->isEligible($customer)) {
                    throw WebCustomerAuthException::inactive();
                }

                $this->writePin($customer, $newPin);
                $challenge->forceFill(['consumed_at' => now()])->save();
            },
        );
    }

    public function presentCustomer(Customer $customer): array
    {
        // Both login and /auth/me use this serializer. Load the account
        // classification without changing the customer's entitlement.
        $customer->loadMissing('entitlement');
        $dateOfBirth = $customer->getAttribute('date_of_birth');

        $entitlement = $customer->entitlement;
        $accountType = $entitlement?->account_type;
        $enabled = (bool) ($entitlement?->bulk_purchase_enabled ?? false);
        $bulkStatus = $entitlement?->bulk_purchase_status;

        return [
            'id' => (int) $customer->getKey(),
            'msisdn' => $customer->getAttribute('msisdn'),
            'first_name' => $customer->getAttribute('first_name'),
            'last_name' => $customer->getAttribute('last_name'),
            'gender' => $customer->getAttribute('gender'),
            'date_of_birth' => $dateOfBirth instanceof DateTimeInterface
                ? $dateOfBirth->format('Y-m-d')
                : $dateOfBirth,
            'status' => $customer->getAttribute('status'),
            'user_type' => $customer->getAttribute('user_type'),
            'bulk_purchase' => [
                'account_type' => $accountType,
                'enabled' => $enabled,
                'status' => $bulkStatus,
                'eligible' => $accountType === 'corporate'
                    && $enabled
                    && $bulkStatus === 'active',
            ],
        ];
    }

    public function isEligible(Customer $customer): bool
    {
        return $customer->getAttribute('user_type') === self::USER_TYPE
            && $customer->getAttribute('status') === self::STATUS_ACTIVE;
    }

    /**
     * Update both credential representations and revoke every Web token.
     * Callers must already be inside a transaction.
     */
    private function writePin(Customer $customer, string $pin): void
    {
        Customer::query()->whereKey($customer->getKey())->update(['passcode' => $pin]);

        $credential = WebCustomerCredential::query()
            ->where('customer_id', $customer->getKey())
            ->lockForUpdate()
            ->first();

        if ($credential === null) {
            $identifier = $this->identifierFor($customer);
            $this->assertIdentifierAvailable($identifier, (int) $customer->getKey());
            $credential = new WebCustomerCredential();
            $credential->forceFill([
                'customer_id' => $customer->getKey(),
                'web_identifier' => $identifier,
                'status' => WebCustomerCredential::STATUS_ACTIVE,
                'enrolled_at' => now(),
            ]);
        }

        $credential->forceFill([
            'web_pin_hash' => Hash::make($pin),
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ])->save();

        $credential->tokens()->delete();
    }

    /**
     * Create the credential on first Web login, or refresh a stale hash.
     */
    private function syncCredential(Customer $customer, string $pin, ?string $canonical): WebCustomerCredential
    {
        $credential = WebCustomerCredential::query()
            ->where('customer_id', $customer->getKey())
            ->lockForUpdate()
            ->first();

        if ($credential === null) {
            $identifier = $canonical ?? $this->identifierFor($customer);
            $this->assertIdentifierAvailable($identifier, (int) $customer->getKey());
            $credential = new WebCustomerCredential();
            $credential->forceFill([
                'customer_id' => $customer->getKey(),
                'web_identifier' => $identifier,
                'status' => WebCustomerCredential::STATUS_ACTIVE,
                'failed_login_attempts' => 0,
                'enrolled_at' => now(),
            ]);
        }

        $hash = (string) $credential->web_pin_hash;
        if ($hash === '' || ! Hash::check($pin, $hash) || Hash::needsRehash($hash)) {
            $credential->web_pin_hash = Hash::make($pin);
        }

        $credential->save();

        return $credential;
    }

    private function issueToken(WebCustomerCredential $credential, Customer $customer): array
    {
        $ttl = (int) config('web_customer_auth.token.ttl_minutes', 10080);
        $expiresAt = $ttl > 0 ? now()->addMinutes($ttl) : null;

        $token = $credential->createToken(
            (string) config('web_customer_auth.token.name', 'web-customer'),
            [(string) config('web_customer_auth.token.ability', 'customer')],
            $expiresAt,
        );

        return [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt?->toIso8601String(),
            'customer' => $this->presentCustomer($customer),
        ];
    }

    /**
     * Compare against the stored legacy passcode exactly as App/USSD do.
     */
    private function passcodeMatches(Customer $customer, string $pin): bool
    {
        $stored = $customer->getRawOriginal('passcode');
        if ($stored === null) {
            return false;
        }

        $stored = trim((string) $stored);

        return $stored !== '' && hash_equals($stored, $pin);
    }

    /**
     * @return bool true when this failure locked the credential
     */
    private function recordFailure(WebCustomerCredential $credential): bool
    {
        return DB::transaction(function () use ($credential) {
            $row = WebCustomerCredential::query()->whereKey($credential->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }

            $failures = $row->failed_login_attempts + 1;
            if ($failures >= (int) config('web_customer_auth.lockout.max_attempts', 5)) {
                $row->forceFill([
                    'failed_login_attempts' => 0,
                    'locked_until' => now()->addMinutes((int) config('web_customer_auth.lockout.minutes', 15)),
                ])->save();

                return true;
            }

            $row->forceFill(['failed_login_attempts' => $failures])->save();

            return false;
        });
    }

    private function assertEligible(Customer $customer): void
    {
        if ($customer->getAttribute('user_type') !== self::USER_TYPE) {
            throw new WebCustomerAuthException('This account cannot sign in to MamboPay Web.', 403, 'ACCOUNT_NOT_ELIGIBLE');
        }

        if ($customer->getAttribute('status') !== self::STATUS_ACTIVE) {
            throw WebCustomerAuthException::inactive();
        }
    }

    private function credentialFor(Customer $customer): ?WebCustomerCredential
    {
        return WebCustomerCredential::query()->where('customer_id', $customer->getKey())->first();
    }

    private function secondsUntilUnlocked(WebCustomerCredential $credential): int
    {
        return $credential->locked_until === null ? 1 : (int) max(1, now()->diffInSeconds($credential->locked_until, false));
    }

    /**
     * @return Collection<int, Customer>
     */
    private function customersMatching(string $canonical): Collection
    {
        return Customer::query()
            ->whereIn('msisdn', WebCustomerMsisdn::variants($canonical))
            ->get()
            ->unique(fn (Customer $customer) => $customer->getKey())
            ->values();
    }

    /**
     * Two rows for one number are ambiguous and never authenticate.
     */
    private function uniqueCustomer(string $canonical): ?Customer
    {
        $matches = $this->customersMatching($canonical);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function identifierFor(Customer $customer): string
    {
        $stored = (string) $customer->getAttribute('msisdn');

        return WebCustomerMsisdn::canonical($stored) ?? $stored;
    }

    /**
     * web_identifier is unique; a clash means another customer row already
     * holds this number's Web credential, which needs manual resolution.
     */
    private function assertIdentifierAvailable(string $identifier, int $customerId): void
    {
        $taken = WebCustomerCredential::query()
            ->where('web_identifier', $identifier)
            ->where('customer_id', '!=', $customerId)
            ->exists();

        if ($taken) {
            throw new WebCustomerAuthException(
                'This phone number is already linked to another Web account. Please contact support.',
                409,
                'WEB_IDENTIFIER_CONFLICT',
            );
        }
    }

    private function msisdnTaken(): WebCustomerAuthException
    {
        return new WebCustomerAuthException('This phone number is already registered.', 409, 'MSISDN_ALREADY_REGISTERED');
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
