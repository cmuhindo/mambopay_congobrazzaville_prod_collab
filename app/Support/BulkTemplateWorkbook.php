<?php

namespace App\Support;

use App\Models\BulkTemplateField;
use App\Models\BulkTemplateVersion;
use App\Models\CustomerVoucher;
use App\Models\Merchant;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

/**
 * A real XLSX workbook for the corporate bulk voucher template.
 *
 * Category, validity, and merchant values come from the caller. They are
 * not hard-coded in this class. Each recipient row carries its own
 * category, validity, and merchant choice.
 */
final class BulkTemplateWorkbook
{
    public const ALL_MERCHANTS = 'Tous les marchands';

    public static function fillableRank(string $fieldKey, int $displayOrder = 0): int
    {
        return match ($fieldKey) {
            'employee_name' => 10,
            'employee_msisdn' => 20,
            'category_id' => 30,
            'merchant_code' => 40,
            'validity_id' => 50,
            'amount' => 60,
            'personal_message' => 70,
            default => 1000 + $displayOrder,
        };
    }

    public static function fillableHeader(BulkTemplateField $field): string
    {
        $label = match ($field->field_key) {
            'category_id' => 'Category',
            'validity_id' => 'Validity',
            'merchant_code' => 'Merchant',
            'employee_name' => 'Employee Name',
            'employee_msisdn' => 'Employee MSISDN',
            'amount' => 'Amount',
            'personal_message' => 'Personal Message',
            default => trim((string) $field->label) !== '' ? trim((string) $field->label) : $field->field_key,
        };
        $required = in_array($field->field_key, ['employee_name', 'employee_msisdn', 'category_id', 'validity_id', 'merchant_code', 'amount'], true)
            || (bool) $field->is_required;

        return $required ? $label.' *' : $label;
    }

    /**
     * Readable catalogue label. A repeated name gains its id so the choice is unambiguous.
     *
     * @param  list<string>  $names
     */
    public static function choiceLabel(string $name, int $id, array $names): string
    {
        $name = trim($name);
        $matches = 0;
        foreach ($names as $candidate) {
            if (strcasecmp(trim($candidate), $name) === 0) {
                $matches++;
            }
        }

        return $matches > 1 ? $name.' ('.$id.')' : $name;
    }

    /**
     * @param  array{merchant_id: int, merchant_code: string, merchant_name: string}  $merchant
     * @param  list<array{merchant_name: string}>  $peers
     */
    public static function merchantChoiceLabel(array $merchant, array $peers): string
    {
        $name = trim((string) $merchant['merchant_name']);
        $names = array_map(
            static fn (array $peer): string => (string) ($peer['merchant_name'] ?? ''),
            $peers
        );
        $matches = 0;
        foreach ($names as $candidate) {
            if (strcasecmp(trim($candidate), $name) === 0) {
                $matches++;
            }
        }
        return $name.' (id:'.(int) $merchant['merchant_id'].')';
    }
    /**
     * @param  Collection<int, BulkTemplateField>  $fields
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     */
    public function build(
        BulkTemplateVersion $version,
        Collection $fields,
        array $categories,
        array $validities,
        array $merchants = [],
        ?string $merchantScopeNote = null,
    ): string {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('XLSX templates require the PHP Zip extension.');
        }

        $active = $fields->where('is_active', true)->sortBy('display_order')->values();
        $columns = $this->columns($active, $categories, $validities, $merchants);
        $lists = $this->merchantLists($categories, $merchants);
        $customLists = $this->customOptionLists($columns);
        $names = array_merge(
            $this->definedNames($lists),
            $this->customDefinedNames($customLists),
        );

        $sheets = [
            'START HERE' => $this->instructions($version, $active, $categories, $validities, $merchants, $merchantScopeNote),
            'Template' => $this->templateSheet($columns, $categories, $validities, $merchants, $customLists),
            'Categories' => $this->categoriesSheet($categories),
            'Validities' => $this->validitiesSheet($validities),
            'Merchants' => $this->merchantsSheet($merchants, $lists),
        ];

        if ($customLists !== []) {
            $sheets['Custom Options'] = $this->customOptionsSheet($customLists);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'bulk-xlsx-');
        if ($tmp === false) {
            throw new RuntimeException('Could not create a temporary workbook.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Could not open the workbook archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes(count($sheets)));
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook(array_keys($sheets), $names));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels(count($sheets)));
        $zip->addFromString('xl/styles.xml', $this->styles());
        $index = 1;
        foreach ($sheets as $rows) {
            $zip->addFromString('xl/worksheets/sheet'.$index.'.xml', $rows);
            $index++;
        }
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);
        if (! is_string($bytes) || ! str_starts_with($bytes, 'PK')) {
            throw new RuntimeException('The workbook was not a valid XLSX package.');
        }

        return $bytes;
    }

    /**
     * @param  Collection<int, BulkTemplateField>  $fields
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     * @return list<array{key: string, label: string, required: bool, examples: list<string>}>
     */
    private function columns(Collection $fields, array $categories, array $validities, array $merchants): array
    {
        $fields = $fields->sortBy(function (BulkTemplateField $field): int {
            return self::fillableRank($field->field_key, (int) $field->display_order);
        })->values();
        $columns = [];
        foreach ($fields as $field) {
            if (in_array($field->field_key, BulkTemplateField::ORDER_LEVEL_KEYS, true)) {
                continue;
            }
            $key = match ($field->field_key) {
                'category_id' => 'category',
                'validity_id' => 'validity',
                'merchant_code' => 'merchant',
                default => $field->field_key,
            };
            $header = self::fillableHeader($field);
            $columns[] = [
                'key' => $key,
                'label' => $header,
                'header' => $header,
                'required' => str_ends_with($header, ' *'),
                'data_type' => (string) $field->data_type,
                'options' => is_array($field->options) ? $field->options : [],
                'examples' => [
                    $this->example($field, $categories, $validities, $merchants),
                ],
            ];
        }

        return $columns;
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     */
    private function specificCode(array $categories, array $merchants): string
    {
        $categoryId = $categories[0]['id'] ?? null;
        if ($categoryId === null) {
            return '';
        }
        foreach ($merchants as $merchant) {
            if (! $this->selectable($merchant, (int) $categoryId)) {
                continue;
            }

            return $merchant['merchant_code'];
        }

        return '';
    }

    /**
     * @param  array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}  $merchant
     */
    private function selectable(array $merchant, int $categoryId): bool
    {
        return (int) $merchant['merchant_id'] > 0
            && $merchant['status'] === 'active'
            && in_array($categoryId, $merchant['eligible_category_ids'], true);
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function example(BulkTemplateField $field, array $categories, array $validities, array $merchants): string
    {
        if ($field->is_system) {
            $categoryNames = array_map(static fn (array $category): string => (string) $category['category_name'], $categories);
            $validityNames = array_map(static fn (array $validity): string => (string) $validity['validity_name'], $validities);

            return match ($field->field_key) {
                'employee_name' => 'EXAMPLE — Amina Kasongo',
                'employee_msisdn' => '+242066000001',
                'category_id' => $categories === [] ? '' : self::choiceLabel((string) $categories[0]['category_name'], (int) $categories[0]['id'], $categoryNames),
                'merchant_code' => self::ALL_MERCHANTS,
                'validity_id' => $validities === [] ? '' : self::choiceLabel((string) $validities[0]['validity_name'], (int) $validities[0]['id'], $validityNames),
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

    /**
     * @param  Collection<int, BulkTemplateField>  $fields
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     */
    private function instructions(
        BulkTemplateVersion $version,
        Collection $fields,
        array $categories,
        array $validities,
        array $merchants,
        ?string $merchantScopeNote,
    ): string {
        $employeeFields = $fields->filter(
            static fn (BulkTemplateField $field): bool => ! in_array($field->field_key, BulkTemplateField::ORDER_LEVEL_KEYS, true)
        );
        $headerFor = static function (BulkTemplateField $field): string {
            return match ($field->field_key) {
                'category_id' => 'category',
                'validity_id' => 'validity',
                'merchant_code' => 'merchant',
                default => $field->field_key,
            };
        };
        $alwaysRequired = ['employee_name', 'employee_msisdn', 'category_id', 'validity_id', 'merchant_code', 'amount'];
        $required = $employeeFields
            ->filter(static fn (BulkTemplateField $field): bool => in_array($field->field_key, $alwaysRequired, true) || (bool) $field->is_required)
            ->map($headerFor)
            ->implode(', ');
        $optional = $employeeFields
            ->filter(static fn (BulkTemplateField $field): bool => ! in_array($field->field_key, $alwaysRequired, true) && ! $field->is_required)
            ->map($headerFor)
            ->implode(', ');
        $custom = $employeeFields->where('is_system', false)->map(function (BulkTemplateField $field): string {
            $state = $field->is_required ? 'required' : 'optional';

            return $field->field_key.' ('.$field->label.', '.$state.')';
        })->implode('; ');

        $rows = [
            ['START HERE', 'MamboPay bulk voucher template', 2],
            ['Template version', (string) $version->version, 0],
            ['How to complete it', 'Use the Template sheet. Row 1 is the only header row. A star marks a mandatory column. Row 2 is an example from the current catalogue. Replace that example or delete it, then enter one recipient per row. Do not rename column headers. Do not type over the lookup sheets.', 0],
            ['Required columns', $required !== '' ? $required : 'none', 3],
            ['Optional columns', ($optional !== '' ? $optional : 'none').'. personal_message may be left blank and must stay within '.CustomerVoucher::PERSONAL_MESSAGE_MAX.' characters.', 4],
            ['Custom fields', $custom !== '' ? $custom : 'None are configured.', 0],
            ['Each recipient', 'Every row needs its own category, validity period, amount, and merchant choice. Choose Tous les marchands or one merchant eligible for that row\'s category. Do not leave merchant blank. Do not type database IDs.', 0],
            ['Merchant choice', 'Tous les marchands is an explicit choice. It means every active merchant eligible for that recipient\'s category. It is not a blank cell and it is not a merchant name. A specific merchant must come from the dropdown for the category on that same row. A duplicated name includes its merchant code. A blank stored code is shown as id:{Merchant ID}.', 0],
            ['Validity period', 'Choose a validity name from the dropdown. voucher_validities has no category, so the list is every active validity in the catalogue. It does not change when the category changes. MamboPay rejects a name that is not in the list.', 0],
            ['Amount', 'Enter the voucher face value as a positive whole number of XAF. Do not enter decimals or a currency symbol.', 0],
            ['Mobile number', 'Enter the recipient number in Congo Brazzaville form, for example +24206XXXXXXX. The server checks the number.', 0],
            ['Lookup sheets', 'Categories, Validities, and Merchants describe the current catalogue. A row may use a different category, validity, and merchant code from another row. The server checks every row. The sheets do not authorize the order.', 0],
            ['Example row', 'The green row under the header is an example. It uses the current catalogue. Replace it or delete it before you upload. Do not add another header row or a Required row.', 5],
            ['Common mistakes', 'Renaming a header, typing a category or validity that is not on the lookup sheets, or inventing a merchant code. Correct the file and upload it again.', 0],
            ['Do not change', 'Do not change system IDs, column headers, or the Categories, Validities, and Merchants sheets. Dropdowns help you enter data. They are not the final check.', 0],
            ['Server check', 'MamboPay validates every row when you upload. A row that fails is reported with its row number. Uploading this file does not mean payment has occurred. It does not issue vouchers and it does not collect mobile money.', 0],
            ['Catalogue in this file', count($categories).' categories, '.count($validities).' validities, '.count($merchants).' merchants.', 0],
        ];
        if ($merchantScopeNote !== null && $merchantScopeNote !== '') {
            $rows[] = ['This download', $merchantScopeNote, 0];
        }

        $body = [$this->styledRow(['Topic', 'Guidance'], 1)];
        foreach ($rows as $row) {
            $body[] = $this->styledRow([$row[0], $row[1]], $row[2]);
        }

        return $this->sheet($body, [], 'A1:B1', 1, [28, 92]);
    }

    /**
     * @param  list<array{key: string, label: string, header: string, required: bool, examples: list<string>}>  $columns
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     */
    private function templateSheet(
        array $columns,
        array $categories,
        array $validities,
        array $merchants,
        array $customLists,
    ): string
    {
        $keys = array_column($columns, 'key');
        $headers = array_column($columns, 'header');
        $rows = [
            $this->styledRow($headers, 1),
        ];
        $values = array_map(
            static fn (array $column): string => $column['examples'][0] ?? '',
            $columns
        );
        $rows[] = $this->styledRow($values, 5);

        $firstDataRow = 2;
        $validations = [];
        $categoryColumn = $this->columnFor($keys, 'category');
        $validityColumn = $this->columnFor($keys, 'validity');
        $merchantColumn = $this->columnFor($keys, 'merchant');
        $amountColumn = $this->columnFor($keys, 'amount');
        $categoryLast = count($categories) + 1;
        $validityLast = count($validities) + 1;

        if ($categoryColumn !== null && $categories !== []) {
            $validations[] = $this->listRule(
                $categoryColumn.$firstDataRow.':'.$categoryColumn.'501',
                'Categories!$B$2:$B$'.$categoryLast,
                'Category',
                'Choose a category name. Do not type an ID.',
                false
            );
        }
        if ($validityColumn !== null && $validities !== []) {
            $validations[] = $this->listRule(
                $validityColumn.$firstDataRow.':'.$validityColumn.'501',
                'Validities!$B$2:$B$'.$validityLast,
                'Validity',
                'Choose a validity name. Validity periods are not limited by category.',
                false
            );
        }
        if ($merchantColumn !== null && $categoryColumn !== null && $categories !== []) {
            $validations[] = $this->listRule(
                $merchantColumn.$firstDataRow.':'.$merchantColumn.'501',
                'INDIRECT(VLOOKUP('.$categoryColumn.$firstDataRow.',Categories!$B$2:$C$'.$categoryLast.',2,FALSE))',
                'Merchant',
                'Choose Tous les marchands or one merchant eligible for the category on this row.',
                false
            );
        }
        if ($amountColumn !== null) {
            $validations[] = [
                'type' => 'whole',
                'operator' => 'greaterThan',
                'sqref' => $amountColumn.$firstDataRow.':'.$amountColumn.'501',
                'formula' => '0',
                'title' => 'Amount',
                'prompt' => 'Enter a positive whole number of XAF.',
            ];
        }

        foreach ($columns as $index => $column) {
            if (($column['data_type'] ?? null) !== BulkTemplateField::TYPE_SELECT) {
                continue;
            }

            $fieldKey = (string) $column['key'];
            $rangeName = $this->customOptionRangeName($fieldKey);

            if (! isset($customLists[$rangeName])) {
                continue;
            }

            $columnLetter = $this->letters((int) $index);

            $validations[] = $this->listRule(
                $columnLetter.$firstDataRow.':'.$columnLetter.'501',
                $rangeName,
                (string) ($column['label'] ?? $fieldKey),
                'Choose a configured option from the dropdown.',
                false,
            );
        }

        $widths = array_map(static function (string $header): int {
            return max(18, min(32, strlen($header) + 4));
        }, $headers);

        $lastHeader = $headers === [] ? 'A' : $this->letters(count($headers) - 1);

        return $this->sheet($rows, $validations, 'A1:'.$lastHeader.'1', 1, $widths);
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     */
    private function categoriesSheet(array $categories): string
    {
        $names = array_map(static fn (array $category): string => (string) $category['category_name'], $categories);
        $rows = [$this->styledRow(['Category ID', 'Category', 'Range name', 'Status'], 1)];
        foreach ($categories as $category) {
            $id = (int) $category['id'];
            $rows[] = $this->styledRow([
                (string) $id,
                self::choiceLabel((string) $category['category_name'], $id, $names),
                'Cat_'.$id,
                $category['status'],
            ], 0);
        }
        if (count($rows) === 1) {
            $rows[] = $this->styledRow(['', 'No categories are currently available.', '', ''], 0);
        }

        $last = count($rows);

        return $this->sheet($rows, [], 'A1:D'.$last, 1, [16, 36, 16, 14]);
    }

    /**
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function validitiesSheet(array $validities): string
    {
        $names = array_map(static fn (array $validity): string => (string) $validity['validity_name'], $validities);
        $rows = [$this->styledRow(['Validity ID', 'Validity', 'Days', 'Status'], 1)];
        foreach ($validities as $validity) {
            $id = (int) $validity['id'];
            $rows[] = $this->styledRow([
                (string) $id,
                self::choiceLabel((string) $validity['validity_name'], $id, $names),
                (string) $validity['no_of_days'],
                $validity['status'],
            ], 0);
        }
        if (count($rows) === 1) {
            $rows[] = $this->styledRow(['', 'No validities are currently available.', '', ''], 0);
        }

        $last = count($rows);

        return $this->sheet($rows, [], 'A1:D'.$last, 1, [16, 28, 12, 14]);
    }

    /**
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     * @param  array{start_row: int, columns: list<array{category_id: int, letter: string, codes: list<string>}>}  $lists
     */
    private function merchantsSheet(array $merchants, array $lists): string
    {
        $rows = [$this->styledRow(['Merchant ID', 'Merchant code', 'Merchant name', 'Status', 'Eligible category IDs'], 1)];
        foreach ($merchants as $merchant) {
            $rows[] = $this->styledRow([
                (string) $merchant['merchant_id'],
                $merchant['merchant_code'],
                $merchant['merchant_name'],
                $merchant['status'],
                implode(', ', $merchant['eligible_category_ids']),
            ], 0);
        }
        if (count($merchants) === 0) {
            $rows[] = $this->styledRow(['', '', 'No merchants are currently available.', '', ''], 0);
        }

        $directoryLast = count($rows);
        $listHeader = array_fill(0, 6, '');
        $listColumns = $lists['columns'];
        foreach ($listColumns as $index => $column) {
            $listHeader[6 + $index] = 'Category '.$column['category_id'];
        }
        while (count($rows) < $lists['start_row'] - 1) {
            $rows[] = $this->styledRow([''], 0);
        }
        $rows[] = $this->styledRow($listHeader, 1);
        $depth = 0;
        foreach ($listColumns as $column) {
            $depth = max($depth, count($column['codes']));
        }
        if ($depth === 0) {
            $depth = 1;
        }
        for ($offset = 0; $offset < $depth; $offset++) {
            $line = array_fill(0, 6, '');
            foreach ($listColumns as $index => $column) {
                $line[6 + $index] = $column['codes'][$offset] ?? '';
            }
            $rows[] = $this->styledRow($line, 0);
        }

        $widths = [14, 18, 32, 14, 28, 3];
        foreach ($listColumns as $column) {
            $widths[] = 18;
        }

        return $this->sheet($rows, [], 'A1:E'.$directoryLast, 1, $widths);
    }

    /**
     * Build one lookup column for every custom select field.
     *
     * @param list<array> $columns
     * @return array<string, array{field_key: string, label: string, letter: string, options: list<string>}>
     */
    private function customOptionLists(array $columns): array
    {
        $lists = [];
        $columnIndex = 0;

        foreach ($columns as $column) {
            if (($column['data_type'] ?? null) !== BulkTemplateField::TYPE_SELECT) {
                continue;
            }

            $fieldKey = (string) ($column['key'] ?? '');
            if ($fieldKey === '') {
                continue;
            }

            $options = array_values(array_unique(array_filter(
                array_map(
                    static fn ($value): string => trim((string) $value),
                    $column['options'] ?? [],
                ),
                static fn (string $value): bool => $value !== '',
            )));

            if ($options === []) {
                continue;
            }

            $rangeName = $this->customOptionRangeName($fieldKey);

            $lists[$rangeName] = [
                'field_key' => $fieldKey,
                'label' => (string) ($column['label'] ?? $fieldKey),
                'letter' => $this->letters($columnIndex),
                'options' => $options,
            ];

            $columnIndex++;
        }

        return $lists;
    }

    private function customOptionRangeName(string $fieldKey): string
    {
        return 'Field_'.preg_replace('/[^A-Za-z0-9_]/', '_', $fieldKey);
    }

    /**
     * @param array<string, array{field_key: string, label: string, letter: string, options: list<string>}> $lists
     * @return list<array{name: string, ref: string}>
     */
    private function customDefinedNames(array $lists): array
    {
        $names = [];

        foreach ($lists as $rangeName => $column) {
            $lastRow = count($column['options']) + 1;

            $names[] = [
                'name' => $rangeName,
                'ref' => "'Custom Options'!$".$column['letter'].'$2:$'.$column['letter'].'$'.$lastRow,
            ];
        }

        return $names;
    }

    /**
     * @param array<string, array{field_key: string, label: string, letter: string, options: list<string>}> $lists
     */
    private function customOptionsSheet(array $lists): string
    {
        $headers = [];
        foreach ($lists as $column) {
            $headers[] = $column['label'];
        }

        $rows = [$this->styledRow($headers, 1)];
        $depth = 0;

        foreach ($lists as $column) {
            $depth = max($depth, count($column['options']));
        }

        for ($rowIndex = 0; $rowIndex < $depth; $rowIndex++) {
            $values = [];

            foreach ($lists as $column) {
                $values[] = $column['options'][$rowIndex] ?? '';
            }

            $rows[] = $this->styledRow($values, 0);
        }

        $widths = array_map(
            static fn (string $header): int => max(18, min(40, strlen($header) + 4)),
            $headers,
        );

        $lastColumn = $this->letters(max(count($headers) - 1, 0));

        return $this->sheet(
            $rows,
            [],
            'A1:'.$lastColumn.'1',
            1,
            $widths,
        );
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{merchant_id: int, merchant_code: string, merchant_name: string, status: string, eligible_category_ids: list<int>}>  $merchants
     * @return array{start_row: int, columns: list<array{category_id: int, letter: string, codes: list<string>}>}
     */
    private function merchantLists(array $categories, array $merchants): array
    {
        $startRow = max(count($merchants), 1) + 4;
        $columns = [];
        foreach ($categories as $index => $category) {
            $peers = [];
            foreach ($merchants as $merchant) {
                if ($this->selectable($merchant, (int) $category['id'])) {
                    $peers[] = $merchant;
                }
            }
            $codes = [self::ALL_MERCHANTS];
            foreach ($peers as $merchant) {
                $codes[] = self::merchantChoiceLabel($merchant, $peers);
            }
            $columns[] = [
                'category_id' => (int) $category['id'],
                'letter' => $this->letters(6 + $index),
                'codes' => $codes,
            ];
        }

        return ['start_row' => $startRow, 'columns' => $columns];
    }

    /**
     * @param  array{start_row: int, columns: list<array{category_id: int, letter: string, codes: list<string>}>}  $lists
     * @return list<array{name: string, ref: string}>
     */
    private function definedNames(array $lists): array
    {
        $names = [];
        $headerRow = $lists['start_row'];
        $firstCodeRow = $headerRow + 1;
        foreach ($lists['columns'] as $column) {
            $last = $firstCodeRow + max(count($column['codes']), 1) - 1;
            $names[] = [
                'name' => 'Cat_'.$column['category_id'],
                'ref' => 'Merchants!$'.$column['letter'].'$'.$firstCodeRow.':$'.$column['letter'].'$'.$last,
            ];
        }

        return $names;
    }

    /**
     * @return array{type: string, operator: string, sqref: string, formula: string, title: string, prompt: string}
     */
    private function listRule(string $sqref, string $formula, string $title, string $prompt, bool $allowBlank = true): array
    {
        return [
            'type' => 'list',
            'operator' => '',
            'sqref' => $sqref,
            'formula' => $formula,
            'title' => $title,
            'prompt' => $prompt,
            'allowBlank' => $allowBlank,
        ];
    }

    /**
     * @param  list<string>  $values
     * @return array{values: list<string>, style: int}
     */
    private function styledRow(array $values, int $style): array
    {
        return ['values' => $values, 'style' => $style];
    }

    /**
     * @param  list<string>  $headers
     */
    private function columnFor(array $headers, string $key): ?string
    {
        $index = array_search($key, $headers, true);
        if ($index === false) {
            return null;
        }

        return $this->letters((int) $index);
    }

    private function letters(int $index): string
    {
        $index++;
        $letters = '';
        while ($index > 0) {
            $index--;
            $letters = chr(65 + ($index % 26)).$letters;
            $index = intdiv($index, 26);
        }

        return $letters;
    }

    /**
     * @param  list<array{values: list<string>, style: int}>  $rows
     * @param  list<array{type: string, operator: string, sqref: string, formula: string, title: string, prompt: string}>  $validations
     * @param  list<int>  $widths
     */
    private function sheet(array $rows, array $validations, string $filterRef, int $freezeRows, array $widths): string
    {
        $lastColumn = 1;
        $body = '';
        foreach ($rows as $rowIndex => $row) {
            $number = $rowIndex + 1;
            $cells = '';
            foreach ($row['values'] as $columnIndex => $value) {
                $lastColumn = max($lastColumn, $columnIndex + 1);
                $style = $row['styles'][$columnIndex] ?? $row['style'];
                $cells .= '<c r="'.$this->letters($columnIndex).$number.'" s="'.$style.'" t="inlineStr"><is><t>'
                    .$this->xml((string) $value)
                    .'</t></is></c>';
            }
            $body .= '<row r="'.$number.'">'.$cells.'</row>';
        }

        $cols = '<cols>';
        foreach ($widths as $index => $width) {
            $column = $index + 1;
            $cols .= '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>';
        }
        if ($widths === []) {
            $cols .= '<col min="1" max="1" width="22" customWidth="1"/>';
        }
        $cols .= '</cols>';

        $rules = '';
        if ($validations !== []) {
            $rules = '<dataValidations count="'.count($validations).'">';
            foreach ($validations as $rule) {
                $operator = $rule['operator'] !== '' ? ' operator="'.$this->xml($rule['operator']).'"' : '';
                $blank = (($rule['allowBlank'] ?? true) === false) ? '0' : '1';
                $rules .= '<dataValidation type="'.$this->xml($rule['type']).'"'.$operator
                    .' allowBlank="'.$blank.'" showErrorMessage="1" showInputMessage="1" sqref="'.$this->xml($rule['sqref']).'"'
                    .' promptTitle="'.$this->xml($rule['title']).'" prompt="'.$this->xml($rule['prompt']).'"'
                    .' errorTitle="'.$this->xml($rule['title']).'" error="'.$this->xml($rule['prompt']).'">'
                    .'<formula1>'.$this->xml($rule['formula']).'</formula1>'
                    .'</dataValidation>';
            }
            $rules .= '</dataValidations>';
        }

        $view = '<sheetViews><sheetView workbookViewId="0"><pane xSplit="0" ySplit="'.$freezeRows
            .'" topLeftCell="A'.($freezeRows + 1).'" activePane="bottomLeft" state="frozen"/>'
            .'<selection pane="bottomLeft" activeCell="A'.($freezeRows + 1).'" sqref="A'.($freezeRows + 1).'"/>'
            .'</sheetView></sheetViews>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$view
            .$cols
            .'<sheetData>'.$body.'</sheetData>'
            .'<autoFilter ref="'.$this->xml($filterRef).'"/>'
            .$rules
            .'</worksheet>';
    }

    private function contentTypes(int $sheets): string
    {
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $sheets; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .$overrides
            .'</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  list<string>  $names
     * @param  list<array{name: string, ref: string}>  $definedNames
     */
    private function workbook(array $names, array $definedNames): string
    {
        $sheets = '';
        foreach ($names as $index => $name) {
            $id = $index + 1;
            $sheets .= '<sheet name="'.$this->xml($name).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
        }

        $namesXml = '';
        if ($definedNames !== []) {
            $namesXml = '<definedNames>';
            foreach ($definedNames as $name) {
                $namesXml .= '<definedName name="'.$this->xml($name['name']).'">'.$this->xml($name['ref']).'</definedName>';
            }
            $namesXml .= '</definedNames>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheets.'</sheets>'
            .$namesXml
            .'</workbook>';
    }

    private function workbookRels(int $sheets): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheets; $i++) {
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }
        $styleId = $sheets + 1;
        $rels .= '<Relationship Id="rId'.$styleId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="4">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="14"/><name val="Calibri"/></font>'
            .'<font><i/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="6">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF4B183"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFE699"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE2EFDA"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="6">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="4" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="5" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
