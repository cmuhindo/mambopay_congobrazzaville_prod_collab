<?php

namespace App\Services;

use App\Models\CorporateProfile;
use App\Models\Customer;
use App\Models\CustomerEntitlement;
use App\Models\User;
use App\Support\CongoMsisdn;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a corporate customer as one business onboarding.
 *
 * Customer, profile, and entitlement are written in one transaction so a
 * failed entitlement cannot leave an individual who looks corporate.
 */
class CorporateCustomerService
{
    public function __construct(private readonly CustomerEntitlementService $entitlements)
    {
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function onboard(User $actor, array $input): Customer
    {
        return DB::transaction(function () use ($actor, $input) {
            [$first, $last] = $this->splitContact((string) $input['primary_contact_name']);
            $customer = Customer::query()->create([
                'msisdn' => CongoMsisdn::canonical((string) $input['msisdn']),
                'first_name' => $first,
                'last_name' => $last,
                'user_type' => 'customer',
                'status' => Customer::STATUS_ACTIVE,
                'registration_date' => now(),
            ]);

            $this->writeProfile($customer, $input);
            $this->entitlements->update($customer, $actor, [
                'account_type' => CustomerEntitlement::ACCOUNT_CORPORATE,
                'bulk_purchase_enabled' => true,
                'bulk_purchase_status' => CustomerEntitlement::BULK_STATUS_ACTIVE,
            ]);

            return $customer->fresh(['corporateProfile', 'entitlement']);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateProfile(Customer $customer, array $input, bool $createIfMissing = false): CorporateProfile
    {
        $profile = $customer->corporateProfile;
        if ($profile === null && ! $createIfMissing) {
            throw ValidationException::withMessages([
                'corporate_profile' => ['This customer does not have a corporate profile.'],
            ]);
        }

        return $this->writeProfile($customer, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function writeProfile(Customer $customer, array $input): CorporateProfile
    {
        $attributes = [
            'company_name' => trim((string) $input['company_name']),
            'company_email' => strtolower(trim((string) $input['company_email'])),
            'company_phone' => CongoMsisdn::canonical((string) $input['company_phone']),
            'registration_number' => $this->nullableString($input['registration_number'] ?? null),
            'tax_identifier' => $this->nullableString($input['tax_identifier'] ?? null),
            'business_type' => $this->nullableString($input['business_type'] ?? null),
            'website' => $this->nullableString($input['website'] ?? null),
            'primary_contact_name' => trim((string) $input['primary_contact_name']),
            'primary_contact_email' => strtolower(trim((string) $input['primary_contact_email'])),
            'primary_contact_phone' => CongoMsisdn::canonical((string) $input['primary_contact_phone']),
            'business_address' => trim((string) $input['business_address']),
            'city' => trim((string) $input['city']),
            'country' => trim((string) ($input['country'] ?? 'Congo')),
            'postal_address' => $this->nullableString($input['postal_address'] ?? null),
        ];

        return CorporateProfile::query()->updateOrCreate(
            ['customer_id' => $customer->id],
            $attributes
        );
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function splitContact(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = (string) ($parts[0] ?? '');
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : null;

        return [$first, $last];
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
