<?php

namespace App\Support;

use App\Models\BulkOrder;
use App\Models\Merchant;
use App\Models\VoucherCategory;
use App\Models\voucherValidity;
use App\Support\CustomerCatalogueQuery;
use App\Support\BulkTemplateWorkbook;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Converts human-readable workbook choices to the existing numeric-ID API shape.
 * Numeric IDs are deliberately passed through unchanged.
 */
class BulkWorkbookRowNormalizer
{
    public function normalizePayload(array $input): array
    {
        if (isset($input['category_id']) && ! $this->isId($input['category_id'])) {
            $resolved = $this->categoryId($input['category_id']);
            if ($resolved !== null) {
                $input['category_id'] = $resolved;
            }
        }

        if (! isset($input['items']) || ! is_array($input['items'])) {
            return $input;
        }

        foreach ($input['items'] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            if (isset($row['category_id']) && ! $this->isId($row['category_id'])) {
                $resolved = $this->categoryId($row['category_id']);
                if ($resolved !== null) {
                    $row['category_id'] = $resolved;
                }
            }

            if (isset($row['validity_id']) && ! $this->isId($row['validity_id'])) {
                $resolved = $this->validityId($row['validity_id']);
                if ($resolved !== null) {
                    $row['validity_id'] = $resolved;
                }
            }

            $merchantChoice = $row['merchant'] ?? $row['merchant_code'] ?? null;
            $merchantId = $row['merchant_id'] ?? null;
            $scope = $row['merchant_scope'] ?? null;

            if (is_string($merchantChoice) && trim($merchantChoice) !== '') {
                $merchantChoice = trim($merchantChoice);

                if (mb_strtolower($merchantChoice) === mb_strtolower(BulkTemplateWorkbook::ALL_MERCHANTS)) {
                    if ($this->isId($merchantId) || $scope === BulkOrder::SCOPE_SPECIFIC) {
                        throw ValidationException::withMessages([
                            "items.{$index}.merchant_id" => ['Choose either a specific merchant or All merchants, not both.'],
                        ]);
                    }

                    $row['merchant_scope'] = BulkOrder::SCOPE_ALL;
                    $row['merchant_id'] = null;
                    $row['merchant_code'] = null;
                } else {
                    $merchant = $this->isId($merchantId)
                        ? Merchant::query()->whereKey((int) $merchantId)->where('status', 'active')->first()
                        : $this->merchant($merchantChoice);

                    if ($merchant === null) {
                        throw ValidationException::withMessages([
                            "items.{$index}.merchant_id" => ['The selected merchant could not be resolved. Download a fresh template and select a listed merchant.'],
                        ]);
                    }

                    $row['merchant_scope'] = BulkOrder::SCOPE_SPECIFIC;
                    $row['merchant_id'] = (int) $merchant->id;
                    $row['merchant_code'] = Schema::hasColumn('merchants', 'merchant_code')
                        ? ($merchant->merchant_code ?? null)
                        : null;
                }
            } elseif ($this->isId($merchantId)) {
                if ($scope === BulkOrder::SCOPE_ALL) {
                    throw ValidationException::withMessages([
                        "items.{$index}.merchant_id" => ['A specific merchant ID cannot be combined with All merchants.'],
                    ]);
                }

                $merchant = Merchant::query()
                    ->whereKey((int) $merchantId)
                    ->where('status', 'active')
                    ->first();

                if ($merchant === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}.merchant_id" => ['The selected merchant is not active or does not exist.'],
                    ]);
                }

                $row['merchant_scope'] = BulkOrder::SCOPE_SPECIFIC;
                $row['merchant_id'] = (int) $merchant->id;
                $row['merchant_code'] = Schema::hasColumn('merchants', 'merchant_code')
                    ? ($merchant->merchant_code ?? null)
                    : null;
            } elseif ($scope === BulkOrder::SCOPE_SPECIFIC) {
                throw ValidationException::withMessages([
                    "items.{$index}.merchant_id" => ['A specific merchant must be selected by ID or from the merchant list.'],
                ]);
            }

            $input['items'][$index] = $row;
        }

        return $input;
    }

    private function isId(mixed $value): bool
    {
        return (is_int($value) || (is_string($value) && ctype_digit(trim($value))))
            && (int) $value > 0;
    }

    private function categoryId(mixed $label): ?int
    {
        if (! is_string($label) || trim($label) === '') {
            return null;
        }

        $matches = VoucherCategory::query()
            ->whereRaw('LOWER(TRIM(category_name)) = ?', [mb_strtolower(trim($label))])
            ->get()
            ->filter(fn ($category) => CustomerCatalogueQuery::issuableCategory((int) $category->id) !== null)
            ->values();

        return $matches->count() === 1 ? (int) $matches->first()->id : null;
    }

    private function validityId(mixed $label): ?int
    {
        if (! is_string($label) || trim($label) === '') {
            return null;
        }

        $matches = voucherValidity::query()
            ->where('status', 'active')
            ->whereRaw('LOWER(TRIM(validity_name)) = ?', [mb_strtolower(trim($label))])
            ->get();

        return $matches->count() === 1 ? (int) $matches->first()->id : null;
    }

    private function merchant(string $label): ?Merchant
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }

        // Stable workbook alias: id:{merchants.id}
        if (preg_match('/^id:(\d+)$/i', $label, $parts) === 1) {
            return Merchant::query()
                ->whereKey((int) $parts[1])
                ->where('status', 'active')
                ->first();
        }

        // Explicit ID in the displayed label: Merchant name (id:74)
        if (preg_match('/^(.*?)\s*\(id:(\d+)\)$/iu', $label, $parts) === 1) {
            return Merchant::query()
                ->whereKey((int) $parts[2])
                ->where('status', 'active')
                ->whereRaw('LOWER(TRIM(merchant_name)) = ?', [mb_strtolower(trim($parts[1]))])
                ->first();
        }

        // Legacy duplicate-name label: Merchant name (74)
        if (preg_match('/^(.*?)\s*\((\d+)\)$/u', $label, $parts) === 1) {
            return Merchant::query()
                ->whereKey((int) $parts[2])
                ->where('status', 'active')
                ->whereRaw('LOWER(TRIM(merchant_name)) = ?', [mb_strtolower(trim($parts[1]))])
                ->first();
        }

        $query = Merchant::query()
            ->where('status', 'active')
            ->whereRaw('LOWER(TRIM(merchant_name)) = ?', [mb_strtolower($label)]);

        if (Schema::hasColumn('merchants', 'merchant_code')) {
            $query->orWhere(function ($q) use ($label): void {
                $q->where('status', 'active')
                    ->whereRaw('LOWER(TRIM(merchant_code)) = ?', [mb_strtolower($label)]);
            });
        }

        $matches = $query->get();

        // Name-only selection is safe only when it resolves uniquely.
        return $matches->count() === 1 ? $matches->first() : null;
    }
}