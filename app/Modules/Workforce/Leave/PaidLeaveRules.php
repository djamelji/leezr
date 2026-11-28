<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Conventions\ConventionalParameters;

/**
 * ADR-926 — the ONE reader of paid leave : the applicable rule in ONE vocabulary, whatever its source wrote.
 *   basis « ouvrables » : every day but the weekly rest day (Sunday) and the public holidays off — 6 per week ;
 *   basis « ouvres »    : the days the company normally works — usually 5 per week.
 * Equivalence (no right lost) : ouvrés = ouvrables × company work days per week / 6 (30 ouvrables = 25 ouvrés, 5-day week).
 *
 * Sources, in order : a VALIDATED convention provision for the contract's population (it may only be more favourable :
 * never below the law) → the latest VALIDATED Market version at the date (a newer one awaiting review never replaces it).
 * Legacy vocabularies are normalised here only : Market {basis: working_days, amount: 25} = 25 « ouvrés » ; a convention
 * provision extracted from « jours ouvrables » (unit working_days) = « ouvrables ».
 *
 * A leave type carries its setup in metadata.paid_leave {basis, entitlement: inherited|own}. Without it the type is
 * « legacy » : its own figure and its former counting keep applying, nothing is converted silently.
 */
final class PaidLeaveRules
{
    public const BASES = ['ouvrables', 'ouvres'];

    /** @return array{usable: bool, basis: ?string, annual_days: ?float, days_per_month: ?float, layer: ?string, reference: ?string, effective_from: ?string, status: string, pending_review: bool} */
    public static function rule(Company $company, ?EmploymentContract $contract, string $date): array
    {
        $law = self::law((string) $company->market_key, $date);
        $p = app(ConventionalParameters::class)->provision($company, $contract, $date, 'annual_leave');
        if ($p['status'] === 'applicable' && ($cv = self::normalise((array) $p['rule']->value, 'convention'))) {
            // a convention can only be more favourable than the law : compared in the same unit
            if (! $law['usable'] || self::toBasis($cv['annual_days'], $cv['basis'], $law['basis'], self::workDays($company, $contract)) >= $law['annual_days'] - 0.001) {
                return $cv + ['usable' => true, 'layer' => 'convention', 'reference' => $p['reference'], 'effective_from' => $p['rule']->effective_from?->toDateString(), 'status' => 'validated',
                    'pending_review' => false];
            }
        }

        return $law + ['pending_review' => $law['pending_review'] || $p['status'] === 'to_review'];
    }

    private static function law(string $market, string $date): array
    {
        $versions = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $market)->domain('workforce')->forRule('annual_leave_days')
            ->where('scope', MarketRuleSet::NATIONAL)->activeAt($date)->orderByDesc('effective_from')->get();
        $validated = $versions->first(fn ($v) => $v->effectiveReviewStatus() === 'validated');
        $newer = $validated ? $versions->contains(fn ($v) => $v->effective_from->gt($validated->effective_from)) : $versions->isNotEmpty();
        $n = $validated ? self::normalise((array) $validated->value, 'market') : null;

        return $n ? $n + ['usable' => true, 'layer' => 'market', 'reference' => $validated->reference, 'effective_from' => $validated->effective_from?->toDateString(), 'status' => 'validated', 'pending_review' => $newer]
            : ['usable' => false, 'basis' => null, 'annual_days' => null, 'days_per_month' => null, 'layer' => null, 'reference' => null, 'effective_from' => null,
                'status' => $versions->isEmpty() ? 'missing' : 'to_review', 'pending_review' => $newer];
    }

    /** any written shape → {basis, annual_days, days_per_month} ; null when the unit cannot be told (never guessed) */
    public static function normalise(array $v, string $origin): ?array
    {
        $basis = match (true) {
            in_array($v['basis'] ?? null, self::BASES, true) => $v['basis'],
            ($v['unit'] ?? null) === 'ouvrables' || (($v['unit'] ?? null) === 'working_days' && $origin === 'convention') => 'ouvrables', // extracted from « jours ouvrables »
            ($v['basis'] ?? null) === 'working_days' && $origin === 'market' => 'ouvres', // the former Market wording : 25 working days
            default => null,
        };
        $annual = $v['max_days'] ?? $v['amount'] ?? null;
        if ($basis === null || ! is_numeric($annual)) {
            return null;
        }
        $monthly = is_numeric($v['days_per_month'] ?? null) ? (float) $v['days_per_month'] : round((float) $annual / 12, 4);

        return ['basis' => $basis, 'annual_days' => (float) $annual, 'days_per_month' => $monthly];
    }

    /**
     * ADR-926.1 — the COMPANY's normal work (opening) days per week : its organisation, else 5. Never the days a person
     * works : a part-timer's 3 days never turn 30 ouvrables into 15 ouvrés (they acquire and are debited like a full-timer).
     * The contract argument is ignored on purpose (kept for call compatibility).
     */
    public static function workDays(Company $company, ?EmploymentContract $contract = null): int
    {
        $org = app(WorkforceRuleResolver::class)->resolveOrganizationRules($company, null, null);
        $fixed = (array) ($org['fixed_work_days']['value'] ?? []);
        $n = $fixed !== [] ? count($fixed) : (int) ($org['work_days_per_week']['value'] ?? 0);

        return $n >= 1 && $n <= 6 ? $n : 5;
    }

    /** the COMPANY's work (opening) days (0 = Sunday … 6 = Saturday) — never a person's own days */
    public static function companyWeekDays(Company $company, ?EmploymentContract $contract = null): array
    {
        $fixed = (array) (app(WorkforceRuleResolver::class)->resolveOrganizationRules($company, null, null)['fixed_work_days']['value'] ?? []);

        return $fixed !== [] ? array_map('intval', $fixed) : array_slice([1, 2, 3, 4, 5, 6], 0, self::workDays($company, $contract));
    }

    public static function toBasis(float $days, string $from, ?string $to, int $workDays): float
    {
        if ($to === null || $from === $to) {
            return $days;
        }

        return $from === 'ouvrables' ? $days * $workDays / 6 : $days * 6 / $workDays;
    }

    /** @return array{basis: string, entitlement: string, adopted_at?: string}|null — null = legacy type */
    public static function setup(LeaveType $type): ?array
    {
        $s = ($type->metadata ?? [])['paid_leave'] ?? null;

        return is_array($s) && in_array($s['basis'] ?? null, self::BASES, true) ? $s : null;
    }

    /**
     * The annual entitlement of a type at a date, in hundredths of ITS basis : inherited = the rule converted (rounded up :
     * no right lost) ; own = the company's figure, never below the rule (a lower one is said and the rule applies) ;
     * legacy = the type's figure unchanged.
     *
     * @return array{hundredths: int, origin: string, below_rule?: bool, rule?: array}
     */
    public static function annualHundredths(LeaveType $type, Company $company, ?EmploymentContract $contract, string $date): array
    {
        $setup = self::setup($type);
        if (! $setup) {
            return ['hundredths' => (int) $type->annual_entitlement_hundredths, 'origin' => 'legacy'];
        }
        $rule = self::rule($company, $contract, $date);
        $legal = $rule['usable'] ? (int) ceil(round(self::toBasis($rule['annual_days'], $rule['basis'], $setup['basis'], self::workDays($company, $contract)) * 100, 4)) : null;
        if (($setup['entitlement'] ?? 'inherited') === 'own') {
            $own = (int) $type->annual_entitlement_hundredths;

            return $legal !== null && $own < $legal ? ['hundredths' => $legal, 'origin' => 'rule', 'below_rule' => true, 'rule' => $rule] : ['hundredths' => $own, 'origin' => 'own', 'rule' => $rule];
        }

        return $legal === null ? ['hundredths' => 0, 'origin' => 'rule_unavailable', 'rule' => $rule] : ['hundredths' => $legal, 'origin' => 'rule', 'rule' => $rule];
    }

    /** the reduced acquisition of the validated suspension rule (e.g. sickness : 2 ouvrables / month, cap 24), in the type's basis */
    public static function reducedMonthlyHundredths(array $reduced, string $basis, int $workDays): int
    {
        return (int) ceil(round(self::toBasis((float) $reduced['days_per_month'], (string) ($reduced['basis'] ?? 'ouvrables'), $basis, $workDays) * 100, 4));
    }
}
