<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Business details for one corporate customer.
 *
 * Identifiers here are profile data. They are not verified government records.
 */
class CorporateProfile extends Model
{
    protected $fillable = [
        'customer_id',
        'company_name',
        'company_email',
        'company_phone',
        'registration_number',
        'tax_identifier',
        'business_type',
        'website',
        'primary_contact_name',
        'primary_contact_email',
        'primary_contact_phone',
        'business_address',
        'city',
        'country',
        'postal_address',
    ];

    /**
     * Details CorporateProfileRules requires before a profile can be saved.
     *
     * Optional registration, tax, industry, website, and postal values are
     * not part of this count.
     *
     * @var list<string>
     */
    public const REQUIRED_DETAIL_FIELDS = [
        'company_name',
        'company_email',
        'company_phone',
        'primary_contact_name',
        'primary_contact_email',
        'primary_contact_phone',
        'business_address',
        'city',
        'country',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return array{filled: int, total: int}
     */
    public function requiredDetailCompletion(): array
    {
        $filled = 0;
        foreach (self::REQUIRED_DETAIL_FIELDS as $field) {
            $value = $this->getAttribute($field);
            if (is_string($value) && trim($value) !== '') {
                $filled++;
            }
        }

        return [
            'filled' => $filled,
            'total' => count(self::REQUIRED_DETAIL_FIELDS),
        ];
    }
}
