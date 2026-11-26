<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class MultipleVoucherRedemptionTest extends TestCase
{
    private function readProjectFile(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativePath;

        $this->assertFileExists(
            $path,
            "Expected project file does not exist: {$relativePath}"
        );

        return file_get_contents($path);
    }

    public function test_multiple_redemption_uses_database_lock_and_pending_protection(): void
    {
        $controller = $this->readProjectFile(
            'app/Http/Controllers/Api/V1/CustomerVoucherController.php'
        );

        $this->assertStringContainsString(
            "DB::transaction(function ()",
            $controller
        );

        $this->assertStringContainsString(
            "->lockForUpdate()",
            $controller
        );

        $this->assertStringContainsString(
            "'ext_tracking_id'",
            $controller
        );

        $this->assertStringContainsString(
            "->where('status', 'PAYOUT_PENDING')",
            $controller
        );
    }

    public function test_multiple_redemption_checks_voucher_type_state_and_balance(): void
    {
        $controller = $this->readProjectFile(
            'app/Http/Controllers/Api/V1/CustomerVoucherController.php'
        );

        $this->assertStringContainsString(
            '$lockedVoucher->voucher_type !== \'MULTIPLE\'',
            $controller
        );

        $this->assertStringContainsString(
            '$lockedVoucher->status !== \'active\'',
            $controller
        );

        $this->assertStringContainsString(
            '$lockedVoucher->current_state !== \'active\'',
            $controller
        );

        $this->assertStringContainsString(
            '(float) $amount > (float) $lockedVoucher->amount',
            $controller
        );
    }

    public function test_multiple_redemption_dispatches_existing_payout_and_status_jobs(): void
    {
        $controller = $this->readProjectFile(
            'app/Http/Controllers/Api/V1/CustomerVoucherController.php'
        );

        $this->assertStringContainsString(
            'MakeMobileMoneyDeposit::dispatch(',
            $controller
        );

        $this->assertStringContainsString(
            'CheckMobileMoneyDepositStatus::dispatch(',
            $controller
        );

        $this->assertStringContainsString(
            "'status' => 'PAYOUT_PENDING'",
            $controller
        );
    }

    public function test_multiple_success_handler_cannot_fall_through_to_single_handler(): void
    {
        $job = $this->readProjectFile(
            'app/Jobs/CheckMobileMoneyDepositStatus.php'
        );

        $multipleGuard = strpos(
            $job,
            "if (\$originalVoucher->voucher_type === 'MULTIPLE')"
        );

        $singleHandler = strpos(
            $job,
            "// === Validate voucher category exists (safety) ==="
        );

        $this->assertNotFalse(
            $multipleGuard,
            'MULTIPLE voucher guard is missing.'
        );

        $this->assertNotFalse(
            $singleHandler,
            'Legacy SINGLE handler boundary was not found.'
        );

        $this->assertLessThan(
            $singleHandler,
            $multipleGuard,
            'MULTIPLE guard must appear before the legacy SINGLE handler.'
        );

        $guardSection = substr(
            $job,
            $multipleGuard,
            $singleHandler - $multipleGuard
        );

        $this->assertStringContainsString(
            "if (\$redemption->status === 'PAYOUT_PENDING')",
            $guardSection
        );

        $this->assertStringContainsString(
            '$this->handleMultipleVoucherSuccess($data);',
            $guardSection
        );

        $this->assertStringContainsString(
            'return;',
            $guardSection
        );
    }

    public function test_multiple_success_handler_uses_transaction_and_row_locks(): void
    {
        $job = $this->readProjectFile(
            'app/Jobs/CheckMobileMoneyDepositStatus.php'
        );

        $this->assertStringContainsString(
            'private function handleMultipleVoucherSuccess($data)',
            $job
        );

        $this->assertStringContainsString(
            '\DB::transaction(function () use ($data)',
            $job
        );

        $this->assertStringContainsString(
            'VoucherRedemption::where(\'ext_id\', $this->xReferenceId)',
            $job
        );

        $this->assertStringContainsString(
            '->lockForUpdate()',
            $job
        );

        $this->assertStringContainsString(
            "'status' => 'PAYOUT SUCCESSFUL'",
            $job
        );
    }

    public function test_multiple_full_and_partial_redemption_states_are_handled(): void
    {
        $job = $this->readProjectFile(
            'app/Jobs/CheckMobileMoneyDepositStatus.php'
        );

        $this->assertStringContainsString(
            "'status' => 'fully_redeemed'",
            $job
        );

        $this->assertStringContainsString(
            "'current_state' => 'fully_redeemed'",
            $job
        );

        $this->assertStringContainsString(
            "'status' => 'partially_redeemed'",
            $job
        );

        $this->assertStringContainsString(
            "'current_state' => 'partially_redeemed'",
            $job
        );
    }

    public function test_multiple_remainder_initializes_a_new_topup_ledger(): void
    {
        $job = $this->readProjectFile(
            'app/Jobs/CheckMobileMoneyDepositStatus.php'
        );

        $this->assertStringContainsString(
            '\'initial_amount\' => $remaining',
            $job
        );

        $this->assertStringContainsString(
            "'topup_total_amount' => 0",
            $job
        );

        $this->assertStringContainsString(
            "'topup_count' => 0",
            $job
        );

        $this->assertStringContainsString(
            "'last_topup_at' => null",
            $job
        );

        $this->assertStringContainsString(
            "'balance_version' => 1",
            $job
        );
    }

    public function test_multiple_remainder_preserves_category_mappings(): void
    {
        $job = $this->readProjectFile(
            'app/Jobs/CheckMobileMoneyDepositStatus.php'
        );

        $this->assertStringContainsString(
            '$originalVoucher->categories()->get()',
            $job
        );

        $this->assertStringContainsString(
            '\'customer_voucher_id\' => $remainderVoucher->id',
            $job
        );

        $this->assertStringContainsString(
            '\'category_id\' => $category->category_id',
            $job
        );

        $this->assertStringContainsString(
            '\'merchant_id\' => $category->merchant_id',
            $job
        );
    }
}
