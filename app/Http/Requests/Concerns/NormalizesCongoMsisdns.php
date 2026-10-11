<?php

namespace App\Http\Requests\Concerns;

use App\Rules\CongoMobileNumber;
use App\Support\CongoMsisdn;

/**
 * Shared request boundary for every phone-bearing API form.
 *
 * Models enforce the same rule again on write. Normalising before validation is
 * still necessary so uniqueness checks compare the E.164 value that is
 * actually persisted rather than allowing local and international duplicates.
 */
trait NormalizesCongoMsisdns
{
    /**
     * @return list<string>
     */
    protected function congoMsisdnFields(): array
    {
        return [
            'msisdn',
            'office_msisdn',
            'payout_msisdn',
            'notification_msisdn',
            'sender_msisdn',
            'receiver_msisdn',
            'agent_msisdn',
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach ($this->congoMsisdnFields() as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $value = $this->input($field);
            if ($value === null || trim((string) $value) === '') {
                $normalized[$field] = null;

                continue;
            }

            // Invalid input is left intact so CongoMobileNumber can return its
            // specific validation message instead of converting it to empty.
            $canonical = CongoMsisdn::canonical((string) $value);
            $normalized[$field] = $canonical !== '' ? $canonical : $value;
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return list<mixed>
     */
    protected function congoMobileRules(bool $required = false): array
    {
        return [
            $required ? 'required' : 'nullable',
            'string',
            'max:32',
            new CongoMobileNumber,
        ];
    }
}
