<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Str;

/**
 * Translates a Web purchase into the createVoucherViaApp() argument envelope.
 *
 * Identity is taken from the authenticated Customer. The browser cannot set
 * customer_id or ACCOUNT_HOLDER_MSISDN.
 */
final class WebCustomerPurchaseEnvelope
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function make(Customer $customer, array $input): array
    {
        $arguments = [
            self::pair('ACCOUNT_HOLDER_MSISDN', self::productionMsisdn((string) $customer->msisdn)),
            self::pair('customer_id', (string) $customer->id),
            self::pair('merchant_id', self::merchantToken($input)),
            self::pair('voucher_validity_id', (string) $input['validity_id']),
            self::pair('voucher_amount', (string) $input['amount']),
            self::pair('voucher_beneficiary_phone_number', self::recipientProductionMsisdn((string) $input['receiver_msisdn'])),
            self::pair('voucher_type', 'SINGLE'),
        ];

        $message = $input['personal_message'] ?? null;
        if (is_string($message) && trim($message) !== '') {
            $arguments[] = self::pair('custom_message', trim($message));
        }

        return [
            'arguments' => $arguments,
            'languageCode' => 'fr',
            'sessionIdentifier' => 'web-customer-'.Str::uuid()->toString(),
            'journeyIdentifier' => 'web-customer-'.Str::uuid()->toString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function cancellation(Customer $customer, string $voucherCode): array
    {
        return [
            'arguments' => [
                self::pair('voucher_code', $voucherCode),
                self::pair('ACCOUNT_HOLDER_MSISDN', self::productionMsisdn((string) $customer->msisdn)),
            ],
            'languageCode' => 'fr',
            'sessionIdentifier' => 'web-customer-cancel-'.Str::uuid()->toString(),
            'journeyIdentifier' => 'web-customer-cancel-'.Str::uuid()->toString(),
        ];
    }

    /**
     * Digits form accepted by createVoucherViaApp(): (242)?06 followed by 7 digits.
     */
    public static function productionMsisdn(string $msisdn): string
    {
        $canonical = CongoMsisdn::canonical($msisdn);

        return $canonical === '' ? '' : CongoMsisdn::digits($canonical);
    }

    /**
     * Digits-only recipient form accepted by createVoucherViaApp().
     * This must not be used for ACCOUNT_HOLDER_MSISDN or payment collection.
     */
    public static function recipientProductionMsisdn(string $msisdn): string
    {
        $canonical = CongoVoucherRecipientMsisdn::canonical($msisdn);

        return $canonical === null ? '' : CongoMsisdn::digits($canonical);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function argument(array $payload, string $key): ?string
    {
        foreach ($payload['arguments'] ?? [] as $argument) {
            if (($argument['key']['value'] ?? null) === $key) {
                $value = $argument['value']['value'] ?? null;

                return $value === null ? null : (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private static function merchantToken(array $input): string
    {
        $merchantId = $input['merchant_id'] ?? null;
        if ($merchantId === null || $merchantId === '') {
            return ((int) $input['category_id']).'_TLM';
        }

        return (string) (int) $merchantId;
    }

    /**
     * @return array{key: array{value: string}, value: array{value: string}}
     */
    private static function pair(string $key, string $value): array
    {
        return [
            'key' => ['value' => $key],
            'value' => ['value' => $value],
        ];
    }
}
