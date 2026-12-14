<?php

namespace Tests\Unit;

use App\Core\Workforce\DTOs\ContributionResult;
use App\Core\Workforce\DTOs\DeductionResult;
use App\Core\Workforce\DTOs\TaxResult;
use App\Core\Workforce\Services\BenefitCalculator;
use App\Core\Workforce\Services\NetAggregator;
use PHPUnit\Framework\TestCase;

/**
 * M-D.1 (2026-12-14) — benefits : in kind vs cash, contributions vs income tax, net actually paid.
 * Fictitious amounts (no legal value) : they only test the arithmetic of each category.
 */
class MD1BenefitsNetTest extends TestCase
{
    private function net(array $lines, int $basis = 300000)
    {
        $b = BenefitCalculator::compute($lines);
        $gross = $basis + $b->taxableBenefitsCents;
        $net = NetAggregator::aggregate($gross, new ContributionResult([], 60000, 120000, 0), new TaxResult(0, 0, 10000), $b, new DeductionResult(0, []));

        return [$b, $gross, $net];
    }

    public function test_in_kind_subject_benefit_is_in_the_gross_and_not_paid(): void
    {
        [$b, $gross, $net] = $this->net([['code' => 'housing', 'amount_cents' => 20000, 'is_cash' => false, 'subject_to_contributions' => true, 'taxable' => true]]);
        $this->assertSame(320000, $gross);
        $this->assertSame(320000 - 60000 - 20000, $net->netBeforeTaxCents);
        $this->assertSame(0, $b->taxBaseAdjustmentCents);
    }

    public function test_cash_allowance_subject_is_in_the_gross_and_paid(): void
    {
        [, $gross, $net] = $this->net([['code' => 'allowance', 'amount_cents' => 20000, 'is_cash' => true, 'subject_to_contributions' => true, 'taxable' => true]]);
        $this->assertSame(320000, $gross);
        $this->assertSame(320000 - 60000, $net->netBeforeTaxCents);
    }

    public function test_cash_allowance_exempt_is_outside_the_gross_and_paid_on_top(): void
    {
        [$b, $gross, $net] = $this->net([['code' => 'exempt', 'amount_cents' => 5000, 'is_cash' => true, 'subject_to_contributions' => false, 'taxable' => false]]);
        $this->assertSame(300000, $gross);
        $this->assertSame(300000 - 60000 + 5000, $net->netBeforeTaxCents);
        $this->assertSame(300000 + 120000 + 5000, $net->totalCostEmployerCents);
        $this->assertSame(0, $b->taxBaseAdjustmentCents);
    }

    public function test_in_kind_exempt_benefit_changes_nothing_paid(): void
    {
        [, $gross, $net] = $this->net([['code' => 'exempt_kind', 'amount_cents' => 5000, 'is_cash' => false, 'subject_to_contributions' => false, 'taxable' => false]]);
        $this->assertSame(300000, $gross);
        $this->assertSame(300000 - 60000, $net->netBeforeTaxCents);
    }

    public function test_tax_and_contribution_status_are_independent(): void
    {
        $taxableOnly = BenefitCalculator::compute([['code' => 'a', 'amount_cents' => 4000, 'is_cash' => true, 'subject_to_contributions' => false, 'taxable' => true]]);
        $this->assertSame(0, $taxableOnly->taxableBenefitsCents);
        $this->assertSame(4000, $taxableOnly->taxBaseAdjustmentCents);
        $subjectOnly = BenefitCalculator::compute([['code' => 'b', 'amount_cents' => 4000, 'is_cash' => true, 'subject_to_contributions' => true, 'taxable' => false]]);
        $this->assertSame(4000, $subjectOnly->taxableBenefitsCents);
        $this->assertSame(-4000, $subjectOnly->taxBaseAdjustmentCents);
    }

    public function test_a_legacy_line_keeps_its_single_flag_meaning(): void
    {
        $b = BenefitCalculator::compute([['code' => 'car', 'amount_cents' => 15000, 'taxable' => true, 'is_cash' => false]]);
        $this->assertSame(15000, $b->taxableBenefitsCents);
        $this->assertSame(15000, $b->inKindInGrossCents);
        $this->assertSame(0, $b->taxBaseAdjustmentCents);
        $this->assertTrue($b->lines[0]['subject_to_contributions']);
    }

    public function test_no_benefit_leaves_the_net_unchanged(): void
    {
        [, , $net] = $this->net([]);
        $this->assertSame(240000, $net->netBeforeTaxCents);
        $this->assertSame(230000, $net->netPayableCents);
    }
}
