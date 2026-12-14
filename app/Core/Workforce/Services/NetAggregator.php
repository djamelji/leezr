<?php

namespace App\Core\Workforce\Services;

use App\Core\Workforce\DTOs\BenefitResult;
use App\Core\Workforce\DTOs\ContributionResult;
use App\Core\Workforce\DTOs\DeductionResult;
use App\Core\Workforce\DTOs\NetResult;
use App\Core\Workforce\DTOs\TaxResult;

class NetAggregator
{
    /**
     * Aggregate gross → net payable.
     *
     * Formula (no double-counting):
     *   net_before_tax = gross_total - contributions_employee - deductions - in_kind_in_gross + cash_exempt (M-D.1)
     *   net_payable = net_before_tax - tax
     *   total_cost_employer = gross_total + contributions_employer + cash_exempt
     *
     * Benefits are ALREADY included in gross_total — never re-added here.
     * Pure — no DB access.
     */
    public static function aggregate(
        int $grossTotalCents,
        ContributionResult $contributions,
        TaxResult $tax,
        BenefitResult $benefits,
        DeductionResult $deductions
    ): NetResult {
        // M-D.1 : an in-kind benefit is in the gross (contributions, tax) but already received — it is not paid again ;
        // a cash allowance outside the gross is paid on top. Every other benefit is already in the gross, never re-added.
        $netBeforeTax = $grossTotalCents - $contributions->totalEmployeeCents - $deductions->totalCents
            - $benefits->inKindInGrossCents + $benefits->cashExemptCents;
        $netPayable = $netBeforeTax - $tax->taxCents;
        $totalCostEmployer = $grossTotalCents + $contributions->totalEmployerCents + $benefits->cashExemptCents;

        return new NetResult(
            netBeforeTaxCents: $netBeforeTax,
            netPayableCents: $netPayable,
            totalCostEmployerCents: $totalCostEmployer,
        );
    }
}
