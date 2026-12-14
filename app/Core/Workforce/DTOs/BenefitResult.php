<?php

namespace App\Core\Workforce\DTOs;

readonly class BenefitResult
{
    /**
     * @param  int  $taxableBenefitsCents  benefits SUBJECT TO CONTRIBUTIONS = the part added to the gross (name kept : snapshots' `benefits_cents`)
     * @param  int  $inKindInGrossCents  in-kind benefits in the gross : already received, deducted from the net paid (M-D.1)
     * @param  int  $cashExemptCents  cash allowances outside the gross : paid on top of the net (M-D.1)
     * @param  int  $taxBaseAdjustmentCents  taxable-but-not-subject minus subject-but-not-taxable (M-D.1)
     */
    public function __construct(
        public int $taxableBenefitsCents,
        public int $nonCashBenefitsCents,
        public int $cashBenefitsCents,
        public array $lines,
        public int $inKindInGrossCents = 0,
        public int $cashExemptCents = 0,
        public int $taxBaseAdjustmentCents = 0,
    ) {}

    public function toArray(): array
    {
        return [
            'taxable_benefits_cents' => $this->taxableBenefitsCents,
            'non_cash_benefits_cents' => $this->nonCashBenefitsCents,
            'cash_benefits_cents' => $this->cashBenefitsCents,
            'in_kind_in_gross_cents' => $this->inKindInGrossCents,
            'cash_exempt_cents' => $this->cashExemptCents,
            'tax_base_adjustment_cents' => $this->taxBaseAdjustmentCents,
            'lines' => $this->lines,
        ];
    }
}
