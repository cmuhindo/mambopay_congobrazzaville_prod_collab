<?php

namespace App\Support;

/**
 * Deterministic bulk hashes.
 *
 * The item fingerprint identifies one employee request inside one order.
 * The request hash identifies one HTTP submission for Idempotency-Key replay.
 * The logical upload fingerprint identifies the business contents of an upload
 * for a customer, independent of the file name, file bytes, and row order.
 *
 * Template version is part of that logical identity. It is the existing
 * bulk_orders.template_version_id from BulkTemplateVersion. A new active
 * template version changes which custom fields are in force, so the same
 * beneficiary rows under another template version are a new logical upload.
 * This does not add a second versioning system.
 */
final class BulkOrderFingerprint
{
    /**
     * @param  array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string}  $item
     */
    public static function item(array $item): string
    {
        return self::hash(self::withRowMerchant([
            'employee_msisdn' => $item['employee_msisdn'],
            'category_id' => $item['category_id'],
            'validity_id' => $item['validity_id'],
            'requested_amount' => $item['requested_amount'],
            'personal_message' => $item['personal_message'],
        ], $item));
    }

    /**
     * @param  list<array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string, item_fingerprint: string}>  $items
     */
    public static function request(
        ?string $clientReference,
        array $items,
        ?string $merchantScope = null,
        ?int $merchantId = null,
        ?int $templateVersionId = null,
    ): string {
        $lines = $items;
        usort($lines, static fn (array $left, array $right): int => $left['item_fingerprint'] <=> $right['item_fingerprint']);

        $payload = [
            'client_reference' => $clientReference ?? '',
            'items' => array_map(static fn (array $item): array => self::withRowMerchant([
                'employee_name' => $item['employee_name'],
                'employee_msisdn' => $item['employee_msisdn'],
                'category_id' => $item['category_id'],
                'validity_id' => $item['validity_id'],
                'requested_amount' => $item['requested_amount'],
                'personal_message' => $item['personal_message'],
                'custom_fields' => $item['custom_fields'] ?? [],
            ], $item), $lines),
        ];
        $payload['merchant_scope'] = $merchantScope === 'SPECIFIC' ? 'SPECIFIC' : 'ALL';
        $payload['merchant_id'] = $merchantScope === 'SPECIFIC' ? $merchantId : null;
        if ($templateVersionId !== null) {
            $payload['template_version'] = $templateVersionId;
        }

        return self::hash($payload);
    }

    /**
     * Business identity of one customer's upload.
     *
     * File name, file size, line endings, workbook metadata, and spreadsheet
     * row order are not part of this hash. Items are normalized and sorted
     * before hashing. customer_id comes from the authenticated customer.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, string>  $customFieldTypes
     */
    public static function logicalUpload(
        int $customerId,
        ?string $merchantScope,
        ?int $merchantId,
        ?int $templateVersionId,
        array $items,
        array $customFieldTypes = [],
    ): string {
        $scope = $merchantScope === 'SPECIFIC' ? 'SPECIFIC' : 'ALL';
        $lines = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $lines[] = self::canonicalItem($item, $customFieldTypes);
        }
        usort($lines, static function (array $left, array $right): int {
            return strcmp(self::encode($left), self::encode($right));
        });

        return self::hash([
            'customer_id' => $customerId,
            'merchant_scope' => $scope,
            'merchant_id' => $scope === 'SPECIFIC' ? $merchantId : null,
            'template_version_id' => $templateVersionId,
            'items' => $lines,
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $customFieldTypes
     * @return array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string, custom_fields: array<string, mixed>}
     */
    public static function canonicalItem(array $item, array $customFieldTypes = []): array
    {
        $rawMsisdn = trim((string) ($item['employee_msisdn'] ?? ''));
        $canonical = CongoMsisdn::canonical($rawMsisdn);
        $amount = $item['requested_amount'] ?? $item['amount'] ?? 0;
        $message = $item['personal_message'] ?? '';
        $custom = $item['custom_fields'] ?? [];
        if (is_string($custom)) {
            $decoded = json_decode($custom, true);
            $custom = is_array($decoded) ? $decoded : [];
        }

        return self::withRowMerchant([
            'employee_name' => trim((string) ($item['employee_name'] ?? '')),
            'employee_msisdn' => $canonical !== '' ? $canonical : $rawMsisdn,
            'category_id' => (int) ($item['category_id'] ?? 0),
            'validity_id' => (int) ($item['validity_id'] ?? 0),
            'requested_amount' => self::canonicalAmount($amount),
            'personal_message' => is_string($message) ? trim($message) : '',
            'custom_fields' => self::canonicalCustomFields(is_array($custom) ? $custom : [], $customFieldTypes),
        ], $item);
    }

    /**
     * Row merchant identity is part of the hash only when the client named a
     * merchant for that row. Inherited order coverage keeps the previous
     * payload so an old upload remains the same logical duplicate.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function withRowMerchant(array $payload, array $item): array
    {
        if (empty($item['merchant_explicit'])) {
            return $payload;
        }

        $scope = ($item['merchant_scope'] ?? '') === 'SPECIFIC' ? 'SPECIFIC' : 'ALL';
        $payload['merchant_scope'] = $scope;
        $payload['merchant_id'] = $scope === 'SPECIFIC' ? (int) ($item['merchant_id'] ?? 0) : null;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $custom
     * @param  array<string, string>  $types
     * @return array<string, mixed>
     */
    public static function canonicalCustomFields(array $custom, array $types = []): array
    {
        $normalized = [];
        foreach ($custom as $key => $value) {
            if ($value === null) {
                continue;
            }
            $field = (string) $key;
            $canonical = self::canonicalCustomValue($value, $types[$field] ?? null);
            if ($canonical === null || $canonical === '') {
                continue;
            }
            $normalized[$field] = $canonical;
        }
        ksort($normalized);

        return $normalized;
    }

    private static function canonicalAmount(mixed $amount): int
    {
        if (is_int($amount)) {
            return $amount;
        }
        if (is_float($amount) || (is_string($amount) && is_numeric($amount))) {
            return (int) round((float) $amount);
        }

        return (int) $amount;
    }

    private static function canonicalCustomValue(mixed $value, ?string $type): mixed
    {
        if ($type === 'number' && is_numeric($value)) {
            $number = (float) $value;

            return floor($number) == $number ? (int) $number : $number;
        }
        if ($type === 'boolean' || is_bool($value)) {
            if (is_bool($value)) {
                return $value;
            }
            if (in_array($value, [1, '1', 'true', 'TRUE'], true)) {
                return true;
            }
            if (in_array($value, [0, '0', 'false', 'FALSE'], true)) {
                return false;
            }
        }
        if (is_string($value)) {
            return trim($value);
        }
        if (is_numeric($value)) {
            $number = (float) $value;

            return floor($number) == $number ? (int) $number : $number;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function hash(array $payload): string
    {
        return hash('sha256', self::encode($payload));
    }
}
