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
        // ADR-928 — an equivalence regime (e.g. driving staff of road transport) replaces the legal duration as the overtime
        // threshold for the population it covers ; a person it MAY cover whose job is unknown : unknown (never 35 h assumed)
        if ($key === 'weekly_hours_legal' && ($eq = self::equivalence($company, $contract, $date)) !== null) {
            return $eq;
        }
        $applicable = ApplicableConvention::resolve($company, $contract);
        if ($applicable['id'] ?? null) {
            $rules = ConventionPopulation::inScope(ConventionCollectiveRule::where('convention_collective_id', $applicable['id'])->domain('workforce')->forRule($key)->activeAt($date)->get(), $company, $contract); // ADR-927
            if ($rules->isNotEmpty()) {
                $sel = ConventionPopulation::selectApplicable($rules, ConventionPopulation::profile($contract, $company)); // ADR-916
                if ($sel['rule'] && $sel['rule']->isApplicable()) {
                    return ['usable' => true, 'value' => $sel['rule']->value, 'status' => $sel['pending'] ? 'validated_pending_new_version' : 'validated', 'layer' => 'convention',
                        'reference' => $sel['rule']->reference, 'effective_from' => $sel['rule']->effective_from?->toDateString(), 'pending' => $sel['pending']];
                }
                if ($sel['rule']) { // ADR-925 : the convention HAS a provision, not validated : the rate is unknown — never the law instead
                    return self::unknown($sel['rule']);
                }
                if (in_array($sel['verdict'], ['unverifiable', 'conflict'], true)) { // ADR-927 : a provision may concern this person
                    return self::population($sel['verdict']);
                }
            }
            // ADR-922 — the convention's overtime premiums as extracted from its text (workforce_payroll / overtime_premium,
            // « de la Xe à la Ye heure : n % ») ARE its overtime scale : translated here, once, into the engine's shape
            if ($key === 'overtime_scale' && ($scale = self::conventionOvertimeScale((int) $applicable['id'], $contract, $date, $company))) {
                return $scale['usable'] ? self::withLegalFloor($company, $date, $scale) : $scale;
            }
        }
        $m = $company->market_key ? MarketRuleSet::applicable($company->market_key, 'workforce', $key, $date) : null;
        if (! $m) {
            return ['usable' => false, 'value' => null, 'status' => 'missing', 'layer' => null, 'reference' => null, 'effective_from' => null];
        }
        $status = $m->effectiveReviewStatus();

        return ['usable' => $status === 'validated', 'value' => $m->value, 'status' => $status, 'layer' => 'market', 'reference' => $m->reference,
            'effective_from' => $m->effective_from?->toDateString(), 'source' => $m->source]; // ADR-943 : a recipe fixture is shown as such
    }

    private static function equivalence(Company $company, ?EmploymentContract $contract, string $date): ?array
    {
        $m = $company->market_key ? MarketRuleSet::applicable($company->market_key, 'workforce', 'weekly_hours_equivalence', $date) : null;
        if (! $m) {
            return null;
        }
        $profile = ConventionPopulation::profile($contract, $company);
        $dims = ['sub_sectors' => 'sub_sector', 'staff_groups' => 'staff_group', 'driving_jobs' => 'driving_job'];
        $unknown = false;
        $idcc = ($id = ApplicableConvention::resolve($company, $contract)['id'] ?? null) ? \App\Core\Workforce\ConventionCollective::whereKey($id)->value('idcc') : null;
        foreach ((array) ($m->value['regimes'] ?? []) as $regime) {
            // a regime limited to conventions (e.g. road transport, IDCC 16) never concerns the others — not even « unknown »
            if (isset($regime['conventions']) && ! in_array((string) $idcc, array_map('strval', (array) $regime['conventions']), true)) {
                continue;
            }
            $match = true;
            foreach ($dims as $dim => $pk) {
                if (! isset($regime[$dim])) {
                    continue;
                }
                $have = $profile[$pk] ?? null;
                if ($have === null) {
                    $unknown = $unknown || self::mayConcern($regime, $profile, $dims);
                    $match = false;
                    break;
                }
                if (! in_array(mb_strtolower((string) $have), array_map('mb_strtolower', (array) $regime[$dim]), true)) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                $ok = $m->effectiveReviewStatus() === 'validated';

                return ['usable' => $ok, 'value' => $ok ? ['amount' => (float) $regime['weekly_hours'], 'unit' => 'hours'] : null, 'status' => $ok ? 'validated' : $m->effectiveReviewStatus(),
                    'layer' => 'market', 'reference' => $m->reference, 'effective_from' => $m->effective_from?->toDateString(), 'derived_from' => 'equivalence'];
            }
        }

        return $unknown ? ['usable' => false, 'value' => null, 'status' => 'equivalence_regime_unknown', 'layer' => 'market', 'reference' => $m->reference, 'effective_from' => $m->effective_from?->toDateString()] : null;
    }

    /** every KNOWN dimension of the person matches the regime (so the unknown one decides) */
    private static function mayConcern(array $regime, array $profile, array $dims): bool
    {
        foreach ($dims as $dim => $pk) {
            if (isset($regime[$dim]) && ($profile[$pk] ?? null) !== null && ! in_array(mb_strtolower((string) $profile[$pk]), array_map('mb_strtolower', (array) $regime[$dim]), true)) {
                return false;
            }
        }

        return true;
    }

    /** ADR-927 — the person's population cannot be told (or two provisions conflict) : unknown, said with its reason. */
    private static function population(string $verdict): array
    {
        return ['usable' => false, 'value' => null, 'status' => 'convention_population_'.$verdict, 'layer' => 'convention', 'reference' => null, 'effective_from' => null];
    }

    /** ADR-925 — a convention provision exists for this population but is not validated : the value is unknown. */
    private static function unknown(ConventionCollectiveRule $rule): array
    {
        return ['usable' => false, 'value' => null, 'status' => 'convention_to_review', 'layer' => 'convention', 'reference' => $rule->reference,
            'effective_from' => $rule->effective_from?->toDateString()];
    }

    /** ADR-925 — an agreement may set other overtime rates, never below the validated legal floor (L3121-33 : 10 %). */
    private static function withLegalFloor(Company $company, string $date, array $scale): array
    {
        $m = $company->market_key ? MarketRuleSet::applicable($company->market_key, 'workforce', 'overtime_scale', $date) : null;
        $floor = $m && $m->effectiveReviewStatus() === 'validated' ? ($m->value['floor_rate_bps'] ?? null) : null;
        if ($floor !== null && collect($scale['value']['tranches'])->contains(fn ($t) => $t['rate_bps'] < (int) $floor)) {
            return ['usable' => false, 'value' => $scale['value'], 'status' => 'below_legal_floor', 'layer' => 'convention', 'reference' => $scale['reference'], 'effective_from' => $scale['effective_from']];
        }

        return $scale;
    }

    /** the hours amount of an `{amount, unit}` rule, or null */
    public static function hours(array $r): ?float
    {
        return $r['usable'] && is_numeric($r['value']['amount'] ?? null) ? (float) $r['value']['amount'] : null;
    }

    /** the validated conventional overtime premiums of the contract's population, as tranches (from / to hours, rate) */
    private static function conventionOvertimeScale(int $conventionId, ?EmploymentContract $contract, string $date, ?Company $company = null): ?array
    {
        $rules = ConventionPopulation::inScope(ConventionCollectiveRule::where('convention_collective_id', $conventionId)->domain('workforce_payroll')->forRule('overtime_premium')->activeAt($date)->get(),
            $company, $contract); // ADR-927
        if ($rules->isEmpty()) {
            return null;
        }
        $sel = ConventionPopulation::selectApplicable($rules, ConventionPopulation::profile($contract, $company));
        if (! $sel['rule']) {
            // ADR-927 : a provision whose population cannot be verified (territory, staff, sub-sector unknown) or two
            // conflicting ones : unknown — the law is used only when NO provision concerns this person
            return in_array($sel['verdict'], ['unverifiable', 'conflict'], true) ? self::population($sel['verdict']) : null;
        }
        if (! $sel['rule']->isApplicable()) {
            return self::unknown($sel['rule']); // ADR-925 : provided by the convention, not validated : unknown, never the law instead
        }
        // ADR-927 — tranches written relative to the legal (or equivalent) duration : « the first 8 overtime hours »
        if (($sel['rule']->value['relative_to'] ?? null) === 'legal_duration') {
            $base = $company ? self::hours(self::read($company, $contract, $date, 'weekly_hours_legal')) : null;
            if ($base === null) {
                return ['usable' => false, 'value' => null, 'status' => 'legal_duration_unknown', 'layer' => 'convention', 'reference' => $sel['rule']->reference, 'effective_from' => $sel['rule']->effective_from?->toDateString()];
            }
            $tranches = [];
            $from = $base;
            foreach ((array) $sel['rule']->value['tiers'] as $t) {
                $to = isset($t['first_hours']) ? $from + (float) $t['first_hours'] : null;
                $tranches[] = ['from_hours' => $from, 'to_hours' => $to, 'rate_bps' => (int) round((float) $t['rate_percent'] * 100)];
                if ($to === null) {
                    break;
                }
                $from = $to;
            }

            return ['usable' => true, 'value' => ['tranches' => $tranches], 'status' => $sel['pending'] ? 'validated_pending_new_version' : 'validated', 'layer' => 'convention',
                'reference' => $sel['rule']->reference, 'effective_from' => $sel['rule']->effective_from?->toDateString(), 'pending' => $sel['pending'], 'derived_from' => 'overtime_premium'];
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
