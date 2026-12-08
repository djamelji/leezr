<?php

namespace App\Core\Workforce;

use App\Core\Markets\CompanyMarket;
use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use Carbon\Carbon;

/**
 * ADR-957.1 — a payroll document that leaves the company (OFFICIAL payslip, DSN export) may only rest on Market references
 * that are LEGALLY VALIDATED. The preparatory calculation and the indicative / draft payslip stay available (flagged).
 *
 * « Needed » = what the calculation really used : the contribution lines whose final layer is the Market
 * (`calculation_snapshot.rules_applied[].source_level = market_law` — a line replaced by a validated convention provision
 * or by the company's own override does not need the Market rule), plus the social security ceiling and the CSG base,
 * always read from the Market. A calculation older than that snapshot needs every Market contribution of the period.
 * No zero, no default value : the answer is the list of the references still awaiting legal review.
 */
final class PayrollReferenceGate
{
    private const ALWAYS = ['plafond_ss_monthly_cents', 'csg_base_multiplier'];

    /** @return list<string> rule keys used by this calculation and not validated */
    public static function unvalidatedFor(PayrollCalculation $calc, string $marketKey, Carbon $at): array
    {
        $applied = $calc->calculation_snapshot['rules_applied'] ?? null;
        $marketKeys = is_array($applied)
            ? collect($applied)->filter(fn ($r) => ($r['source_level'] ?? 'market_law') === 'market_law')->pluck('rule_key')->all()
            : null; // older calculation : all the Market contributions of the period

        $rules = MarketRuleSet::where('market_key', $marketKey)->where('domain', 'workforce_payroll')
            ->where(fn ($q) => $q->whereIn('rule_key', self::ALWAYS)->orWhere(fn ($c) => $marketKeys === null
                ? $c->where('rule_key', 'like', 'contribution_%')
                : $c->whereIn('rule_key', $marketKeys ?: ['__none__'])))
            ->where('effective_from', '<=', $at->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $at->toDateString()))
            ->get();

        return $rules->filter(fn (MarketRuleSet $r) => $r->effectiveReviewStatus() !== RuleReviewStatus::VALIDATED)
            ->pluck('rule_key')->unique()->sort()->values()->all();
    }

    /** @param  iterable<PayrollCalculation>  $calcs @return list<string> */
    public static function unvalidatedForRun(PayrollRun $run, iterable $calcs): array
    {
        $market = (string) (CompanyMarket::keyOf($run->company_id) ?? '');
        $at = Carbon::parse($run->period_end);
        $keys = [];
        foreach ($calcs as $calc) {
            $keys = array_merge($keys, self::unvalidatedFor($calc, $market, $at));
        }

        return array_values(array_unique($keys));
    }

    /** Refuses with the list (server-side guard shared by the official payslips and the DSN export). */
    public static function assertOfficial(PayrollRun $run, iterable $calcs, string $what): void
    {
        $missing = self::unvalidatedForRun($run, $calcs);
        if ($missing !== []) {
            throw new \DomainException(__('workforce_errors.payroll_references_not_validated', [
                'what' => __('workforce_errors.payroll_document.'.$what), 'count' => count($missing), 'rules' => implode(', ', array_slice($missing, 0, 6)).(count($missing) > 6 ? '…' : ''),
            ]));
        }
    }
}
