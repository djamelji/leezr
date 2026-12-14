<?php

namespace App\Core\Workforce\Services;

use App\Core\Workforce\DTOs\BenefitResult;

class BenefitCalculator
{
    /**
     * Compute benefits from CompensationPlan.benefits JSON.
     * Each line: {code, label, amount_cents, frequency, is_cash, subject_to_contributions, taxable}
     *
     * M-D.1 (2026-12-14) — three independent facts per line, never one flag for all :
     *   - is_cash : paid in money (an allowance) or received in kind (car, housing, meals…) ;
     *   - subject_to_contributions : part of the gross pay and of the contribution base ;
     *   - taxable : part of the income-tax base (PAS).
     * Legacy lines carry only `taxable` : it then stands for both (the former single-flag behaviour, unchanged).
     * No amount is valued here — the amount is the line's (validated Market scale or the company's input).
     * Pure — no DB access.
     */
    public static function compute(array $benefits): BenefitResult
    {
        $subject = 0;
        $nonCash = 0;
        $cash = 0;
        $inKindSubject = 0;
        $cashExempt = 0;
        $taxAdjustment = 0;
        $lines = [];

        foreach ($benefits as $b) {
            $amount = (int) ($b['amount_cents'] ?? 0);
            $legacy = (bool) ($b['taxable'] ?? false);
            $isCash = (bool) ($b['is_cash'] ?? true);
            $isSubject = array_key_exists('subject_to_contributions', $b) ? (bool) $b['subject_to_contributions'] : $legacy;
            $isTaxable = $legacy;

            if ($isSubject) {
                $subject += $amount;
            }
            if ($isCash) {
                $cash += $amount;
                if (! $isSubject) {
                    $cashExempt += $amount; // paid on top of the net, outside the gross
                }
            } else {
                $nonCash += $amount;
                if ($isSubject) {
                    $inKindSubject += $amount; // in the gross, already received : deducted from what is paid
                }
            }
            // the tax base starts from the gross : correct it only where the two facts differ
            if ($isTaxable && ! $isSubject) {
                $taxAdjustment += $amount;
            } elseif ($isSubject && ! $isTaxable) {
                $taxAdjustment -= $amount;
            }

            $lines[] = [
                'code' => $b['code'] ?? 'unknown',
                'label' => $b['label'] ?? $b['code'] ?? 'Unknown',
                'amount_cents' => $amount,
                'is_cash' => $isCash,
                'subject_to_contributions' => $isSubject,
                'taxable' => $isTaxable,
            ];
        }

        return new BenefitResult(
            taxableBenefitsCents: $subject,
            nonCashBenefitsCents: $nonCash,
            cashBenefitsCents: $cash,
            lines: $lines,
            inKindInGrossCents: $inKindSubject,
            cashExemptCents: $cashExempt,
            taxBaseAdjustmentCents: $taxAdjustment,
        );
    }
}
