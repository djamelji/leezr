<?php

namespace App\Modules\Workforce\Counting;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Conventions\ApplicableConvention;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\EmploymentContract;

/**
 * C4 (ADR-908 Lot 5) — the ONE reader of the rules the counting needs, with their ORIGIN :
 *   applicable collective text (validated, selected for the contract's population, C2.1) → Market (dated version, its
 *   review status). Only a VALIDATED value is usable ; « to review » or missing = the value is said, never applied
 *   (the calculation that needs it is « unverifiable »). Nothing is coded : no 35 h, no 8 h, no 25 % / 50 %.
 */
final class CountingRules
{
    /** @return array{usable: bool, value: mixed, status: string, layer: ?string, reference: ?string, effective_from: ?string} */
    public static function read(Company $company, ?EmploymentContract $contract, string $date, string $key): array
    {
        $applicable = ApplicableConvention::resolve($company, $contract);
        if ($applicable['id'] ?? null) {
            $rules = ConventionCollectiveRule::where('convention_collective_id', $applicable['id'])->domain('workforce')->forRule($key)->activeAt($date)->get();
            if ($rules->isNotEmpty()) {
                $sel = ConventionPopulation::selectApplicable($rules, ConventionPopulation::profile($contract)); // ADR-916
                if ($sel['rule'] && $sel['rule']->isApplicable()) {
                    return ['usable' => true, 'value' => $sel['rule']->value, 'status' => $sel['pending'] ? 'validated_pending_new_version' : 'validated', 'layer' => 'convention',
                        'reference' => $sel['rule']->reference, 'effective_from' => $sel['rule']->effective_from?->toDateString(), 'pending' => $sel['pending']];
                }
            }
            // ADR-922 — the convention's overtime premiums as extracted from its text (workforce_payroll / overtime_premium,
            // « de la Xe à la Ye heure : n % ») ARE its overtime scale : translated here, once, into the engine's shape
            if ($key === 'overtime_scale' && ($scale = self::conventionOvertimeScale((int) $applicable['id'], $contract, $date))) {
                return $scale;
            }
        }
        $m = $company->market_key ? MarketRuleSet::applicable($company->market_key, 'workforce', $key, $date) : null;
        if (! $m) {
            return ['usable' => false, 'value' => null, 'status' => 'missing', 'layer' => null, 'reference' => null, 'effective_from' => null];
        }
        $status = $m->effectiveReviewStatus();

        return ['usable' => $status === 'validated', 'value' => $m->value, 'status' => $status, 'layer' => 'market', 'reference' => $m->reference,
            'effective_from' => $m->effective_from?->toDateString()];
    }

    /** the hours amount of an `{amount, unit}` rule, or null */
    public static function hours(array $r): ?float
    {
        return $r['usable'] && is_numeric($r['value']['amount'] ?? null) ? (float) $r['value']['amount'] : null;
    }

    /** the validated conventional overtime premiums of the contract's population, as tranches (from / to hours, rate) */
    private static function conventionOvertimeScale(int $conventionId, ?EmploymentContract $contract, string $date): ?array
    {
        $rules = ConventionCollectiveRule::where('convention_collective_id', $conventionId)->domain('workforce_payroll')->forRule('overtime_premium')->activeAt($date)->get();
        if ($rules->isEmpty()) {
            return null;
        }
        $sel = ConventionPopulation::selectApplicable($rules, ConventionPopulation::profile($contract));
        if (! $sel['rule'] || ! $sel['rule']->isApplicable()) {
            return null; // not validated : the scale stays « to review », the overtime « unverifiable » — never valued
        }
        $tranches = collect((array) ($sel['rule']->value['tiers'] ?? []))->filter(fn ($t) => is_numeric($t['from_hour'] ?? null) && is_numeric($t['rate_percent'] ?? null))
            ->sortBy('from_hour')->map(fn ($t) => ['from_hours' => (float) $t['from_hour'] - 1, 'to_hours' => isset($t['to_hour']) && $t['to_hour'] !== null ? (float) $t['to_hour'] : null,
                'rate_bps' => (int) round((float) $t['rate_percent'] * 100)])->values()->all();
        if ($tranches === []) {
            return null;
        }

        return ['usable' => true, 'value' => ['tranches' => $tranches], 'status' => $sel['pending'] ? 'validated_pending_new_version' : 'validated', 'layer' => 'convention',
            'reference' => $sel['rule']->reference, 'effective_from' => $sel['rule']->effective_from?->toDateString(), 'pending' => $sel['pending'], 'derived_from' => 'overtime_premium'];
    }
}
