<?php

namespace App\Support;

use App\Models\BulkTemplateField;
use App\Models\BulkTemplateVersion;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

/**
 * A real XLSX workbook for the corporate bulk voucher template.
 *
 * Sheets are stored uncompressed so the file is a normal Office Open XML
 * package. Category and validity identifiers come from the caller. They are
 * not hard-coded in this class.
 */
final class BulkTemplateWorkbook
{
    /**
     * @param  Collection<int, BulkTemplateField>  $fields
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    public function build(
        BulkTemplateVersion $version,
        Collection $fields,
        array $categories,
        array $validities,
        ?string $merchantScopeNote = null,
    ): string {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('XLSX templates require the PHP Zip extension.');
        }

        $active = $fields->where('is_active', true)->values();
        $sheets = [
            'Instructions' => $this->instructions($version, $active, $categories, $validities, $merchantScopeNote),
            'Template' => $this->templateSheet($active, $categories, $validities),
            'Categories' => $this->categoriesSheet($categories),
            'Validities' => $this->validitiesSheet($validities),
        ];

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
        $zip->addFromString('xl/workbook.xml', $this->workbook(array_keys($sheets)));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels(count($sheets)));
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
     */
    private function instructions(
        BulkTemplateVersion $version,
        Collection $fields,
        array $categories,
        array $validities,
        ?string $merchantScopeNote = null,
    ): string {
        $required = $fields->where('is_required', true)->pluck('field_key')->implode(', ');
        $optional = $fields->where('is_required', false)->pluck('field_key')->implode(', ');
        $custom = $fields->where('is_system', false)->map(function (BulkTemplateField $field): string {
            $state = $field->is_required ? 'required' : 'optional';

            return $field->field_key.' ('.$field->label.', '.$state.')';
        })->implode('; ');

        $lines = [
            'MamboPay bulk voucher template',
            'Template version: '.$version->version,
            'Purpose: prepare one row for each employee or beneficiary.',
            'Use the Template sheet. Do not rename the column headers.',
            'Required fields: '.($required !== '' ? $required : 'none'),
            'Optional fields: '.($optional !== '' ? $optional : 'none'),
            'Custom fields configured by MamboPay: '.($custom !== '' ? $custom : 'none'),
            'Category ID: copy an identifier from the Categories sheet. The identifier stays visible. Do not invent one.',
            'Validity ID: copy an identifier from the Validities sheet. The identifier stays visible. Do not invent one.',
            'Employee MSISDN: use a mobile number the MamboPay customer account accepts, preferably international form such as +24206XXXXXXX.',
            'Amount: a positive whole number. This is the requested face amount. It is not a payment.',
            'Merchant scope is chosen on the upload screen for the whole order. It is not a column in this template.',
            'All Merchants means the order is not restricted to one merchant.',
            'Specific Merchant means one catalogue merchant is selected for the order. Employee rows do not contain a merchant id.',
            $merchantScopeNote ?? 'Merchant scope: chosen when the order is submitted.',
            'Personal message: optional text for the beneficiary.',
            'The Template sheet includes one example row. Replace it or delete it before you upload.',
            'Validation checks the header, each required value, the MSISDN, the category, the validity, the amount, custom fields, and duplicate rows.',
            'A valid row can be submitted. An invalid row is reported with its row number and field. Invalid rows are not discarded silently.',
            'Correct the file and upload it again, or download the error report from the review screen.',
            'Uploading this file does not mean payment has occurred. It prepares a non-financial bulk order only.',
            'This upload does not issue vouchers and does not collect mobile money.',
            'Categories currently available: '.count($categories),
            'Validities currently available: '.count($validities),
        ];

        return $this->sheet(array_map(static fn (string $line): array => [$line], $lines));
    }

    /**
     * @param  Collection<int, BulkTemplateField>  $fields
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function templateSheet(Collection $fields, array $categories, array $validities): string
    {
        $headers = $fields->pluck('field_key')->all();
        $example = $fields->map(function (BulkTemplateField $field) use ($categories, $validities): string {
            return $this->example($field, $categories, $validities);
        })->all();
        $requirement = $fields->map(function (BulkTemplateField $field): string {
            return $field->is_required ? 'Required' : 'Optional';
        })->all();

        $validations = [];
        $categoryColumn = $this->columnFor($headers, 'category_id');
        $validityColumn = $this->columnFor($headers, 'validity_id');
        if ($categoryColumn !== null && $categories !== []) {
            $last = count($categories) + 1;
            $validations[] = [
                'sqref' => $categoryColumn.'4:'.$categoryColumn.'501',
                'formula' => 'Categories!$A$2:$A$'.$last,
            ];
        }
        if ($validityColumn !== null && $validities !== []) {
            $last = count($validities) + 1;
            $validations[] = [
                'sqref' => $validityColumn.'4:'.$validityColumn.'501',
                'formula' => 'Validities!$A$2:$A$'.$last,
            ];
        }

        return $this->sheet([$headers, $requirement, $example], $validations);
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     */
    private function categoriesSheet(array $categories): string
    {
        $rows = [['Category ID', 'Category Name', 'Status']];
        foreach ($categories as $category) {
            $rows[] = [
                (string) $category['id'],
                $category['category_name'],
                $category['status'],
            ];
        }
        if (count($rows) === 1) {
            $rows[] = ['', 'No categories are currently available for bulk purchase.', ''];
        }

        return $this->sheet($rows);
    }

    /**
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function validitiesSheet(array $validities): string
    {
        $rows = [['Validity ID', 'Validity Name', 'Days', 'Status']];
        foreach ($validities as $validity) {
            $rows[] = [
                (string) $validity['id'],
                $validity['validity_name'],
                $validity['no_of_days'],
                $validity['status'],
            ];
        }
        if (count($rows) === 1) {
            $rows[] = ['', 'No validities are currently available.', '', ''];
        }

        return $this->sheet($rows);
    }

    /**
     * @param  list<array{id: int, category_name: string, status: string}>  $categories
     * @param  list<array{id: int, validity_name: string, no_of_days: string, status: string}>  $validities
     */
    private function example(BulkTemplateField $field, array $categories, array $validities): string
    {
        if ($field->is_system) {
            return match ($field->field_key) {
                'employee_name' => 'Amina Kasongo',
                'employee_msisdn' => '+242066000001',
                'category_id' => $categories === [] ? '' : (string) $categories[0]['id'],
                'validity_id' => $validities === [] ? '' : (string) $validities[0]['id'],
                'amount' => '5000',
                default => 'Thank you',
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
     * @param  list<string>  $headers
     */
    private function columnFor(array $headers, string $key): ?string
    {
        $index = array_search($key, $headers, true);
        if ($index === false) {
            return null;
        }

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
     * @param  list<list<string>>  $rows
     * @param  list<array{sqref: string, formula: string}>  $validations
     */
    private function sheet(array $rows, array $validations = []): string
    {
        $body = '';
        foreach ($rows as $rowIndex => $row) {
            $number = $rowIndex + 1;
            $cells = '';
            foreach ($row as $columnIndex => $value) {
                $cells .= '<c r="'.$this->cellRef($columnIndex, $number).'" t="inlineStr"><is><t>'
                    .$this->xml((string) $value)
                    .'</t></is></c>';
            }
            $body .= '<row r="'.$number.'">'.$cells.'</row>';
        }

        $rules = '';
        if ($validations !== []) {
            $rules = '<dataValidations count="'.count($validations).'">';
            foreach ($validations as $rule) {
                $rules .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="'
                    .$this->xml($rule['sqref'])
                    .'">'
                    .'<formula1>'.$this->xml($rule['formula']).'</formula1>'
                    .'</dataValidation>';
            }
            $rules .= '</dataValidations>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.$body.'</sheetData>'
            .$rules
            .'</worksheet>';
    }

    private function cellRef(int $columnIndex, int $row): string
    {
        $index = $columnIndex + 1;
        $letters = '';
        while ($index > 0) {
            $index--;
            $letters = chr(65 + ($index % 26)).$letters;
            $index = intdiv($index, 26);
        }

        return $letters.$row;
    }

    private function contentTypes(int $sheets): string
    {
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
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
     */
    private function workbook(array $names): string
    {
        $sheets = '';
        foreach ($names as $index => $name) {
            $id = $index + 1;
            $sheets .= '<sheet name="'.$this->xml($name).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheets.'</sheets>'
            .'</workbook>';
    }

    private function workbookRels(int $sheets): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheets; $i++) {
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
