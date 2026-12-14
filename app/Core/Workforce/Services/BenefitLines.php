<?php

namespace App\Core\Workforce\Services;

/**
 * M-D.2 (2026-12-14) — the benefits of a compensation plan, as the COMPANY states them. Leezr values nothing and proposes
 * nothing : each line carries its monthly amount and the three facts BenefitCalculator reads, each one stated explicitly
 * (a missing fact is refused, never defaulted) :
 *   - is_cash : paid in money (an allowance) or received in kind (car, housing, meals…) ;
 *   - subject_to_contributions : part of the gross pay and of the contribution base ;
 *   - taxable : part of the income-tax base.
 * The amount of a benefit in kind is the company's valuation (no Market scale is applied : none is validated).
 */
final class BenefitLines
{
    public const MAX_LINES = 20;

    public const MAX_AMOUNT_CENTS = 10_000_000;

    public const FACTS = ['is_cash', 'subject_to_contributions', 'taxable'];

    /**
     * @return list<array{code: string, label: string, amount_cents: int, frequency: string, is_cash: bool, subject_to_contributions: bool, taxable: bool}>
     *
     * @throws \InvalidArgumentException with the offending line (1-based) and fact
     */
    public static function normalize(mixed $lines): array
    {
        if ($lines === null || $lines === '' || $lines === []) {
            return [];
        }
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > self::MAX_LINES) {
            throw new \InvalidArgumentException('list');
        }
        $out = [];
        $codes = [];
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            if (! is_array($line)) {
                throw new \InvalidArgumentException("line:$n");
            }
            $label = trim((string) ($line['label'] ?? ''));
            $code = trim((string) ($line['code'] ?? '')) ?: \Illuminate\Support\Str::slug($label, '_');
            if ($label === '' || mb_strlen($label) > 120 || ! preg_match('/^[a-z0-9_]{1,40}$/', $code) || isset($codes[$code])) {
                throw new \InvalidArgumentException("label:$n");
            }
            $amount = $line['amount_cents'] ?? null;
            if (! is_numeric($amount) || (int) $amount != $amount || (int) $amount < 1 || (int) $amount > self::MAX_AMOUNT_CENTS) {
                throw new \InvalidArgumentException("amount:$n");
            }
            foreach (self::FACTS as $fact) {
                if (! array_key_exists($fact, $line) || ! is_bool($line[$fact])) {
                    throw new \InvalidArgumentException("$fact:$n"); // stated by the company, never defaulted
                }
            }
            $codes[$code] = true;
            $out[] = ['code' => $code, 'label' => $label, 'amount_cents' => (int) $amount, 'frequency' => 'monthly',
                'is_cash' => $line['is_cash'], 'subject_to_contributions' => $line['subject_to_contributions'], 'taxable' => $line['taxable']];
        }

        return $out;
    }
}
