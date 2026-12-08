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
        return self::check($calc, $marketKey, $at)['not_validated'];
    }

    /**
     * ADR-957.3 — the references the calculation needs, with their CURRENT state : `not_validated` (awaiting legal review)
     * and `changed` (validated, but the validated version is not the one the calculation used — a reviewer may correct a
     * rate while validating : the calculation must be recomputed before anything official). A calculation without the
     * fingerprint of what it used (`references_used`, older) counts as `changed`.
     *
     * @return array{not_validated: list<string>, changed: list<string>}
     */
    public static function check(PayrollCalculation $calc, string $marketKey, Carbon $at): array
    {
        $rules = self::neededRules($calc, $marketKey, $at);
        $used = $calc->calculation_snapshot['references_used'] ?? null;
        $notValidated = $changed = [];
        foreach ($rules as $r) {
            if ($r->effectiveReviewStatus() !== RuleReviewStatus::VALIDATED) {
                $notValidated[] = $r->rule_key;
            } elseif (! is_array($used) || ($used[$r->rule_key] ?? null) !== self::fingerprint($r)) {
                $changed[] = $r->rule_key;
            }
        }
        $norm = fn ($a) => collect($a)->unique()->sort()->values()->all();

        return ['not_validated' => $norm($notValidated), 'changed' => $norm($changed)];
    }

    /** @return array<string, string> fingerprint of every needed Market reference, as used at compute time */
    public static function referencesUsed(PayrollCalculation $calc, string $marketKey, Carbon $at): array
    {
        return self::neededRules($calc, $marketKey, $at)->mapWithKeys(fn (MarketRuleSet $r) => [$r->rule_key => self::fingerprint($r)])->all();
    }

    public static function fingerprint(MarketRuleSet $r): string
    {
        $canon = function ($v) use (&$canon) {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($canon, $v);
        };

        return $r->id.':'.sha1(json_encode($canon($r->value)));
    }

    private static function neededRules(PayrollCalculation $calc, string $marketKey, Carbon $at)
    {
        $applied = $calc->calculation_snapshot['rules_applied'] ?? null;
        $marketKeys = is_array($applied)
            ? collect($applied)->filter(fn ($r) => ($r['source_level'] ?? 'market_law') === 'market_law')->pluck('rule_key')->all()
            : null; // older calculation : all the Market contributions of the period

        return MarketRuleSet::where('market_key', $marketKey)->where('domain', 'workforce_payroll')
            ->where(fn ($q) => $q->whereIn('rule_key', self::ALWAYS)->orWhere(fn ($c) => $marketKeys === null
                ? $c->where('rule_key', 'like', 'contribution_%')
                : $c->whereIn('rule_key', $marketKeys ?: ['__none__'])))
            ->where('effective_from', '<=', $at->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $at->toDateString()))
            ->get();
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
        $market = (string) (CompanyMarket::keyOf($run->company_id) ?? '');
        $at = Carbon::parse($run->period_end);
        $notValidated = $changed = [];
        foreach ($calcs as $calc) {
            $c = self::check($calc, $market, $at);
            $notValidated = array_merge($notValidated, $c['not_validated']);
            $changed = array_merge($changed, $c['changed']);
        }
        $list = fn (array $k) => implode(', ', array_slice(array_values(array_unique($k)), 0, 6)).(count(array_unique($k)) > 6 ? '…' : '');
        if ($notValidated !== []) {
            throw new \DomainException(__('workforce_errors.payroll_references_not_validated', [
                'what' => __('workforce_errors.payroll_document.'.$what), 'count' => count(array_unique($notValidated)), 'rules' => $list($notValidated),
            ]));
        }
        if ($changed !== []) {
            throw new \DomainException(__('workforce_errors.payroll_references_changed', [
                'what' => __('workforce_errors.payroll_document.'.$what), 'rules' => $list($changed),
            ]));
        }
    }
}
