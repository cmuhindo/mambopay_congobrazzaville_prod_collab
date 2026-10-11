<?php

namespace App\Support;

/**
 * Shared corporate profile validation.
 *
 * Registration and tax values are business profile text. They are not a claim
 * that MamboPay has verified a government identifier.
 */
final class CorporateProfileRules
{
    /**
     * @return array<string, mixed>
     */
    public static function business(bool $withMsisdn): array
    {
        $rules = [
            'company_name' => ['required', 'string', 'max:160'],
            'company_email' => ['required', 'email', 'max:160'],
            'company_phone' => ['required', 'string', 'max:32'],
            'registration_number' => ['nullable', 'string', 'max:64'],
            'tax_identifier' => ['nullable', 'string', 'max:64'],
            'business_type' => ['nullable', 'string', 'max:80'],
            'website' => ['nullable', 'url', 'max:200'],
            'primary_contact_name' => ['required', 'string', 'max:120'],
            'primary_contact_email' => ['required', 'email', 'max:160'],
            'primary_contact_phone' => ['required', 'string', 'max:32'],
            'business_address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:80'],
            'country' => ['required', 'string', 'max:80'],
            'postal_address' => ['nullable', 'string', 'max:255'],
            'user_type' => 'prohibited',
            'status' => 'prohibited',
            'account_type' => 'prohibited',
            'bulk_purchase_enabled' => 'prohibited',
            'pin' => 'prohibited',
            'password' => 'prohibited',
            'customer_id' => 'prohibited',
        ];

        if ($withMsisdn) {
            $rules['msisdn'] = ['required', 'string', 'max:32'];
        } else {
            $rules['msisdn'] = 'prohibited';
        }

        return $rules;
    }
}
