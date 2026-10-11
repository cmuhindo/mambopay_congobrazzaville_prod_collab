<?php

namespace App\Rules;

use App\Support\CongoMsisdn;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates through the central CongoMsisdn contract.
 *
 * Formatting and operator-range policy must never be copied into requests.
 */
final class CongoMobileNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! CongoMsisdn::isValid($value)) {
            $fail('Enter a valid mobile number for the selected country.');
        }
    }
}
