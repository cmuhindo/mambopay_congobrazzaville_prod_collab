<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class BulkVoucherCategoryMappingTest extends TestCase
{
    private function fulfilmentSource(): string
    {
        $path = dirname(__DIR__, 2)
            . '/app/Services/Bulk/BulkOrderFulfilmentService.php';

        $source = file_get_contents($path);

        $this->assertNotFalse($source);

        return $source;
    }

    public function test_bulk_issuance_persists_category_id_not_catalogue_id(): void
    {
        $source = $this->fulfilmentSource();

        $this->assertStringContainsString(
            "'voucher_id' => \$category->id,",
            $source
        );

        $this->assertStringNotContainsString(
            "'voucher_id' => \$catalog->id,",
            $source
        );
    }

    public function test_bulk_issuance_retains_active_catalogue_validation(): void
    {
        $source = $this->fulfilmentSource();

        $this->assertStringContainsString(
            "->where('category_id', \$category->id)",
            $source
        );

        $this->assertStringContainsString(
            "->where('status', 'active')",
            $source
        );

        $this->assertStringContainsString(
            "->firstOrFail()",
            $source
        );
    }
}
