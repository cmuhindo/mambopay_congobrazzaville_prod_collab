<?php

namespace App\Services;

use App\Models\BulkTemplateField;
use App\Models\BulkTemplateVersion;
use App\Models\Merchant;
use App\Support\BulkMerchantEligibility;
use App\Support\BulkTemplateWorkbook;
use App\Support\CustomerCatalogueQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Admin-configured bulk CSV template.
 *
 * System columns stay fixed. Custom fields are metadata and never replace
 * amount, category, validity, or the beneficiary MSISDN.
 */
class BulkTemplateService
{
    /**
     * @var list<array{field_key: string, label: string, description: string, data_type: string, is_required: bool, display_order: int}>
     */
    private const SYSTEM = [
        ['field_key' => 'employee_name', 'label' => 'Employee Name', 'description' => 'Beneficiary name.', 'data_type' => 'text', 'is_required' => true, 'display_order' => 10],
        ['field_key' => 'employee_msisdn', 'label' => 'Employee MSISDN', 'description' => 'Beneficiary mobile number.', 'data_type' => 'text', 'is_required' => true, 'display_order' => 20],
        ['field_key' => 'category_id', 'label' => 'Category', 'description' => 'Voucher category for this recipient. Choose the category name from the dropdown.', 'data_type' => 'text', 'is_required' => true, 'display_order' => 30],
        ['field_key' => 'merchant_code', 'label' => 'Merchant', 'description' => 'Required merchant choice for this recipient. Choose Tous les marchands or one merchant eligible for the category on the same row.', 'data_type' => 'text', 'is_required' => true, 'display_order' => 40],
        ['field_key' => 'validity_id', 'label' => 'Validity', 'description' => 'Validity for this recipient. Choose the validity name from the dropdown.', 'data_type' => 'text', 'is_required' => true, 'display_order' => 50],
        ['field_key' => 'amount', 'label' => 'Amount', 'description' => 'Face amount in whole XAF. Staging minimum is not verified.', 'data_type' => 'number', 'is_required' => true, 'display_order' => 60],
        ['field_key' => 'personal_message', 'label' => 'Personal Message', 'description' => 'Optional note. Staging acceptance is not verified.', 'data_type' => 'text', 'is_required' => false, 'display_order' => 70],
    ];

    public function active(): BulkTemplateVersion
    {
        $active = BulkTemplateVersion::query()->where('is_active', true)->with('fields')->first();
        if ($active !== null) {
            return $active;
        }

        return DB::transaction(function () {
            $existing = BulkTemplateVersion::query()->where('is_active', true)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing->load('fields');
            }

            $version = BulkTemplateVersion::query()->create([
                'version' => ((int) BulkTemplateVersion::query()->max('version')) + 1,
                'is_active' => true,
            ]);
            foreach (self::SYSTEM as $field) {
                $version->fields()->create($field + [
                    'is_system' => true,
                    'is_active' => true,
                    'options' => null,
                ]);
            }

            return $version->load('fields');
        });
    }

    public function csv(): string
    {
        $version = $this->active();
        $fields = $version->fields
            ->where('is_active', true)
            ->filter(static fn (BulkTemplateField $field): bool => ! in_array($field->field_key, BulkTemplateField::ORDER_LEVEL_KEYS, true))
            ->sortBy(static fn (BulkTemplateField $field): int => BulkTemplateWorkbook::fillableRank($field->field_key, (int) $field->display_order))
            ->values();
        [$categories, $validities] = $this->catalogue();
        $header = $fields->map(fn (BulkTemplateField $field): string => $this->csvCell(BulkTemplateWorkbook::fillableHeader($field)))->implode(',');
        $example = $fields->map(fn (BulkTemplateField $field) => $this->csvCell($this->example($field, $categories, $validities)))->implode(',');

        return $header."\n".$example."\n";
    }

    public function xlsx(?string $merchantScopeNote = null): string
    {
        $version = $this->active();
        [$categories, $validities] = $this->catalogue();

        return (new BulkTemplateWorkbook())->build(
            $version,
            $version->fields,
            $categories,
            $validities,
            $this->merchantCatalogue($categories),
            $merchantScopeNote,
        );
    }

    /**
     * Catalogue rows the customer may choose. Empty when those tables are absent.
     *
     * @return array{0: list<array{id: int, category_name: string, status: string}>, 1: list<array{id: int, validity_name: string, no_of_days: string, status: string}>}
     */
    public function catalogue(): array
    {
        $categories = [];
        if (Schema::hasTable('voucher_categories') && Schema::hasTable('vouchers')) {
            $categories = CustomerCatalogueQuery::issuableCategories()
                ->orderBy('id')
                ->get(['id', 'category_name', 'status'])
                ->map(static fn ($category): array => [
                    'id' => (int) $category->id,
                    'category_name' => (string) $category->category_name,
                    'status' => (string) $category->status,
                ])
                ->all();
        }

        $validities = [];
        if (Schema::hasTable('voucher_validities')) {
            $validities = CustomerCatalogueQuery::activeValidities()
                ->orderBy('id')
                ->get(['id', 'validity_name', 'no_of_days', 'status'])
                ->map(static fn ($validity): array => [
                    'id' => (int) $validity->id,
                    'validity_name' => (string) $validity->validity_name,
                    'no_of_days' => (string) $validity->no_of_days,
                    'status' => (string) $validity->status,
                ])
                ->all();
        }

        return [$categories, $validities];
    }

    /**
     * Merchants for the workbook lookup. Eligibility uses Merchant::hasVoucherCategory
     * when the membership table exists, and the merchant's own category otherwise.
     *
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @return list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>
     */
    public function merchantCatalogue(array $categories): array
    {
        if (! Schema::hasTable('merchants')) {
            return [];
        }

        $hasCode = Schema::hasColumn('merchants', 'merchant_code');
        $categoryIds = array_map(static fn (array $category): int => (int) $category['id'], $categories);
        $pivot = Schema::hasTable('merchant_voucher_categories');
        $rows = [];

        foreach (Merchant::query()->orderBy('merchant_name')->orderBy('id')->get() as $merchant) {
            $eligible = [];
            foreach ($categoryIds as $categoryId) {
                if ($this->merchantServesCategory($merchant, $categoryId, $pivot)) {
                    $eligible[] = $categoryId;
                }
            }
            $merchantId = (int) $merchant->id;
            $rows[] = [
                'merchant_id' => $merchantId,
                'merchant_code' => self::workbookMerchantCode(
                    $merchantId,
                    $hasCode ? $merchant->merchant_code : null
                ),
                'merchant_name' => (string) $merchant->merchant_name,
                'status' => (string) $merchant->status,
                'eligible_category_ids' => $eligible,
            ];
        }

        return $rows;
    }

    /**
     * Workbook-only merchant code. Never written back to merchants.
     *
     * Admin create/update prohibit assigning merchant_code, so many rows are
     * blank. Use the persisted value when it is non-empty. Otherwise use the
     * deterministic alias id:{merchants.id}, which always resolves to that
     * primary key and does not invent a random or name-based code.
     */
    public static function workbookMerchantCode(int $merchantId, mixed $persistedCode): string
    {
        $code = trim((string) ($persistedCode ?? ''));
        if ($code !== '') {
            return $code;
        }

        return 'id:'.$merchantId;
    }

    private function merchantServesCategory(Merchant $merchant, int $categoryId, bool $pivot): bool
    {
        return BulkMerchantEligibility::serves($merchant, $categoryId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addCustomField(array $attributes): BulkTemplateVersion
    {
        $key = (string) $attributes['field_key'];
        if (in_array($key, BulkTemplateField::SYSTEM_KEYS, true)) {
            throw ValidationException::withMessages([
                'field_key' => ['That name is reserved for a system field.'],
            ]);
        }

        return $this->revise(function (BulkTemplateVersion $version) use ($attributes) {
            $version->fields()->create([
                'field_key' => $attributes['field_key'],
                'label' => $attributes['label'],
                'description' => $attributes['description'] ?? null,
                'data_type' => $attributes['data_type'],
                'is_required' => (bool) $attributes['is_required'],
                'display_order' => (int) ($attributes['display_order'] ?? 100),
                'is_system' => false,
                'is_active' => true,
                'options' => $attributes['data_type'] === BulkTemplateField::TYPE_SELECT
                    ? array_values($attributes['options'] ?? [])
                    : null,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateCustomField(int $fieldId, array $attributes): BulkTemplateVersion
    {
        $current = $this->active();
        $field = $current->fields->firstWhere('id', $fieldId);
        if ($field === null) {
            throw ValidationException::withMessages([
                'field' => ['That field is not on the active template.'],
            ]);
        }
        if ($field->is_system) {
            throw ValidationException::withMessages([
                'field' => ['System fields cannot be redefined.'],
            ]);
        }

        return $this->revise(function (BulkTemplateVersion $version) use ($field, $attributes) {
            $copy = $version->fields()->where('field_key', $field->field_key)->first();
            $copy?->update([
                'label' => $attributes['label'] ?? $copy->label,
                'description' => array_key_exists('description', $attributes) ? $attributes['description'] : $copy->description,
                'data_type' => $attributes['data_type'] ?? $copy->data_type,
                'is_required' => array_key_exists('is_required', $attributes) ? (bool) $attributes['is_required'] : $copy->is_required,
                'display_order' => array_key_exists('display_order', $attributes) ? (int) $attributes['display_order'] : $copy->display_order,
                'is_active' => array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : $copy->is_active,
                'options' => ($attributes['data_type'] ?? $copy->data_type) === BulkTemplateField::TYPE_SELECT
                    ? array_values($attributes['options'] ?? $copy->options ?? [])
                    : null,
            ]);
        });
    }

    /**
     * @param  list<string>  $keys
     */
    public function reorder(array $keys): BulkTemplateVersion
    {
        return $this->revise(function (BulkTemplateVersion $version) use ($keys) {
            $order = 10;
            foreach ($keys as $key) {
                $version->fields()->where('field_key', $key)->update(['display_order' => $order]);
                $order += 10;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $custom
     */
    public function customFieldError(array $custom): ?string
    {
        $fields = $this->active()->fields->where('is_system', false)->keyBy('field_key');
        foreach ($custom as $key => $value) {
            if (in_array((string) $key, BulkTemplateField::SYSTEM_KEYS, true) || ! $fields->has($key)) {
                return 'unknown_custom_field';
            }
        }

        foreach ($fields as $field) {
            if (! $field->is_active) {
                continue;
            }
            $present = array_key_exists($field->field_key, $custom)
                && $custom[$field->field_key] !== null
                && $custom[$field->field_key] !== '';
            if ($field->is_required && ! $present) {
                return 'invalid_custom_field';
            }
            if (! $present) {
                continue;
            }
            if (! $this->valueMatches($field, $custom[$field->field_key])) {
                return 'invalid_custom_field';
            }
        }

        return null;
    }

    private function valueMatches(BulkTemplateField $field, mixed $value): bool
    {
        return match ($field->data_type) {
            BulkTemplateField::TYPE_NUMBER => is_numeric($value),
            BulkTemplateField::TYPE_BOOLEAN => is_bool($value) || in_array($value, ['true', 'false', '1', '0', 1, 0], true),
            BulkTemplateField::TYPE_DATE => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
            BulkTemplateField::TYPE_SELECT => is_string($value) && in_array($value, $field->options ?? [], true),
            default => is_string($value) && strlen($value) <= 120,
        };
    }

    /**
     * @param  callable(BulkTemplateVersion): void  $mutate
     */
    private function revise(callable $mutate): BulkTemplateVersion
    {
        return DB::transaction(function () use ($mutate) {
            $current = $this->active();
            $current->is_active = false;
            $current->save();

            $next = BulkTemplateVersion::query()->create([
                'version' => $current->version + 1,
                'is_active' => true,
            ]);
            foreach ($current->fields as $field) {
                $next->fields()->create([
                    'field_key' => $field->field_key,
                    'label' => $field->label,
                    'description' => $field->description,
                    'data_type' => $field->data_type,
                    'is_required' => $field->is_required,
                    'display_order' => $field->display_order,
                    'is_system' => $field->is_system,
                    'is_active' => $field->is_active,
                    'options' => $field->options,
                ]);
            }
            $mutate($next->fresh('fields'));

            return $next->fresh('fields');
        });
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function example(BulkTemplateField $field, array $categories = [], array $validities = []): string
    {
        if ($field->is_system) {
            return match ($field->field_key) {
                'employee_name' => 'Amina Kasongo',
                'employee_msisdn' => '+242066000001',
                'category_id' => $categories === [] ? '' : BulkTemplateWorkbook::choiceLabel((string) $categories[0]['category_name'], (int) $categories[0]['id'], array_map(static fn (array $category): string => (string) $category['category_name'], $categories)),
                'merchant_code' => BulkTemplateWorkbook::ALL_MERCHANTS,
                'validity_id' => $validities === [] ? '' : BulkTemplateWorkbook::choiceLabel((string) $validities[0]['validity_name'], (int) $validities[0]['id'], array_map(static fn (array $validity): string => (string) $validity['validity_name'], $validities)),
                'amount' => '5000',
                'personal_message' => 'Thank you',
                default => '',
            };
        }

        return match ($field->data_type) {
            BulkTemplateField::TYPE_NUMBER => '1',
            BulkTemplateField::TYPE_DATE => '2026-01-15',
            BulkTemplateField::TYPE_BOOLEAN => 'true',
            BulkTemplateField::TYPE_SELECT => (string) (($field->options ?? ['example'])[0] ?? 'example'),
            default => 'example',
        };
    }

    private function csvCell(string $value): string
    {
        if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}
