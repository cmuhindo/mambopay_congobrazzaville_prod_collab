<?php

namespace Tests\Unit;

use App\Models\BulkOrderPayment;
use App\Support\BulkCollectionStatus;
use App\Support\BulkFeePolicy;
use PHPUnit\Framework\TestCase;

class BulkPaymentSafetyTest extends TestCase
{
    public function test_mtn_payer_msisdn_is_digits_only_international_format(): void
    {
        $this->assertSame(
            "242061170237",
            \App\Support\CongoMsisdn::providerDigits("+242061170237")
        );
    }

    public function test_invalid_mtn_payer_msisdn_normalizes_to_empty(): void
    {
        $this->assertSame(
            "",
            \App\Support\CongoMsisdn::providerDigits("not-a-phone-number")
        );
    }

    public function test_mtn_acceptance_is_not_payment_confirmation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            ['status' => 'PENDING'],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(BulkOrderPayment::PENDING, $result);
    }

    public function test_successful_status_with_wrong_amount_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1554',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_successful_status_with_wrong_reference_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '22222222-2222-4222-8222-222222222222',
                'amount' => '1555',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_successful_status_with_wrong_currency_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1555',
                'currency' => 'USD',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_matching_successful_status_can_be_confirmed(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1555',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(BulkOrderPayment::CONFIRMED, $result);
    }

    public function test_bulk_fee_matches_existing_web_purchase_fee_policy(): void
    {
        $this->assertSame(55, BulkFeePolicy::feeForVoucher(1500));
        $this->assertSame(110, BulkFeePolicy::totalFees([1500, 1500]));
        $this->assertSame(1555, BulkFeePolicy::collectionAmount([1500]));
    }

    public function test_successful_status_uses_lookup_context_when_provider_omits_reference(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'amount' => '1555',
                'currency' => 'XAF',
                '_lookup_reference' => '11111111-1111-4111-8111-111111111111',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(BulkOrderPayment::CONFIRMED, $result);
    }

    public function test_mismatched_provider_reference_overrides_matching_lookup_context(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '22222222-2222-4222-8222-222222222222',
                'amount' => '1555',
                'currency' => 'XAF',
                '_lookup_reference' => '11111111-1111-4111-8111-111111111111',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }


    public function test_successful_status_missing_amount_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_successful_status_missing_currency_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1555',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_successful_status_without_reference_or_lookup_requires_reconciliation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESSFUL',
                'amount' => '1555',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_pending_provider_status_remains_pending(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'PENDING',
                'amount' => '1555',
                'currency' => 'XAF',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(BulkOrderPayment::PENDING, $result);
    }

    public function test_exact_failed_status_is_failed(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'FAILED',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(BulkOrderPayment::FAILED, $result);
    }

    public function test_success_status_is_not_treated_as_successful_confirmation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'SUCCESS',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1555',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

    public function test_completed_status_is_not_treated_as_successful_confirmation(): void
    {
        $result = BulkCollectionStatus::fromProvider(
            [
                'status' => 'COMPLETED',
                'reference_id' => '11111111-1111-4111-8111-111111111111',
                'amount' => '1555',
                'currency' => 'XAF',
            ],
            1555,
            'XAF',
            '11111111-1111-4111-8111-111111111111'
        );

        $this->assertSame(
            BulkOrderPayment::RECONCILIATION_REQUIRED,
            $result
        );
    }

}
