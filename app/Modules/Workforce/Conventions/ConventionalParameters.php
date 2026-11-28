<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Conventions\ApplicableConvention;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use Illuminate\Support\Carbon;

/**
 * ADR-922 — the operational parameters a company inherits from its VALIDATED convention, read at the date for the
 * contract's population (category) and sub-sector (annex), from the single referential — never copied :
 *   trial period · notice · family-event leave · minimum wage. A provision not validated, of another sub-sector or not
 * resolvable for the population is returned `status != applicable` : the control is not applied and never claimed.
 */
final class ConventionalParameters
{
    /** @return array{status: string, rule: ?ConventionCollectiveRule, reference: ?string} */
    public function provision(Company $company, ?EmploymentContract $contract, string $date, string $ruleKey, ?string $domain = null, bool $prefix = false): array
    {
        $applicable = ApplicableConvention::resolve($company, $contract);
        if (! ($applicable['id'] ?? null)) {
            return ['status' => 'no_convention', 'rule' => null, 'reference' => null];
        }
        $q = ConventionCollectiveRule::where('convention_collective_id', $applicable['id'])->activeAt($date)
            ->when($domain, fn ($x) => $x->where('domain', $domain))
            ->when($prefix, fn ($x) => $x->where('rule_key', 'like', $ruleKey.'%'), fn ($x) => $x->where('rule_key', $ruleKey));
        $scope = $this->scope($company, $contract);
        $rules = $q->get()->filter(fn ($r) => ! $r->annex || Extraction\ArticleContext::slugOf((string) $r->annex) === $scope);
        if ($rules->isEmpty()) {
            return ['status' => $q->exists() ? 'other_sub_sector' : 'none', 'rule' => null, 'reference' => null];
        }
        $sel = ConventionPopulation::selectApplicable($rules, ConventionPopulation::profile($contract));
        if (! $sel['rule']) {
            return ['status' => 'population_'.$sel['verdict'], 'rule' => null, 'reference' => null];
        }

        return ['status' => $sel['rule']->isApplicable() ? 'applicable' : 'to_review', 'rule' => $sel['rule'], 'reference' => $sel['rule']->reference];
    }

    /** the maximum conventional trial period (the longest variant when the text distinguishes jobs) and a default when unambiguous */
    public function trialPeriod(Company $company, ?EmploymentContract $contract, string $date): array
    {
        $p = $this->provision($company, $contract, $date, 'trial_period');
        $variants = collect((array) ($p['rule']?->value['variants'] ?? []))->filter(fn ($v) => is_numeric($v['value'] ?? null) && in_array($v['unit'] ?? null, ['day', 'week', 'month'], true));
        $end = fn ($v) => self::add(Carbon::parse($date), $v);
        $max = $variants->sortByDesc(fn ($v) => $end($v)->timestamp)->first();

        return ['status' => $p['status'], 'max' => $max, 'default' => $variants->count() === 1 ? $max : null, 'ambiguous' => $variants->count() > 1,
            'max_end' => $max ? $end($max)->subDay()->toDateString() : null, 'reference' => $p['reference']];
    }

    /** the conventional notice for a dismissal or a resignation, by seniority */
    public function notice(Company $company, ?EmploymentContract $contract, string $kind, int $seniorityMonths, string $date): array
    {
        $p = $this->provision($company, $contract, $date, 'notice_period');
        $row = collect((array) ($p['rule']?->value[$kind] ?? []))->first(fn ($r) => (int) ($r['seniority_from_months'] ?? 0) <= $seniorityMonths
            && (($r['seniority_to_months'] ?? null) === null || $seniorityMonths < (int) $r['seniority_to_months']));

        return ['status' => $row ? $p['status'] : ($p['status'] === 'applicable' ? 'none' : $p['status']), 'duration' => $row['duration'] ?? null, 'reference' => $p['reference']];
    }

    /** the conventional days of a family event (e.g. a wedding), for the contract's population and seniority */
    public function eventLeave(Company $company, ?EmploymentContract $contract, string $event, int $seniorityMonths, string $date): array
    {
        $p = $this->provision($company, $contract, $date, 'exceptional_leave');
        $e = collect((array) ($p['rule']?->value['events'] ?? []))->first(fn ($x) => ($x['event'] ?? null) === $event);
        if (! $e) {
            return ['status' => $p['status'] === 'applicable' ? 'none' : $p['status'], 'days' => null, 'reference' => $p['reference']];
        }
        $eligible = $seniorityMonths >= (int) ($e['min_seniority_months'] ?? 0);

        return ['status' => $p['status'], 'days' => $eligible ? (int) $e['days'] : 0, 'eligible' => $eligible, 'unit' => $p['rule']->value['unit'] ?? 'days', 'reference' => $p['reference']];
    }

    /**
     * the conventional minimum wage of a coefficient (the base step : seniority steps only raise it), in the unit of the
     * table (hourly / monthly / annual), in cents
     */
    public function minimumWage(Company $company, ?EmploymentContract $contract, ?string $coefficient, string $date): array
    {
        if (! $coefficient) {
            return ['status' => 'no_coefficient'];
        }
        $applicable = ApplicableConvention::resolve($company, $contract);
        if (! ($applicable['id'] ?? null)) {
            return ['status' => 'no_convention'];
        }
        $scope = $this->scope($company, $contract);
        $norm = fn ($c) => mb_strtolower(str_replace([' ', ','], ['', '.'], (string) $c));
        $groups = ConventionCollectiveRule::where('convention_collective_id', $applicable['id'])->where('domain', 'workforce_payroll')->where('rule_key', 'like', 'salary_minimum%')
            ->activeAt($date)->get()->filter(fn ($r) => ! $r->annex || Extraction\ArticleContext::slugOf((string) $r->annex) === $scope)->groupBy('rule_key');
        $found = null;
        foreach ($groups as $versions) {
            $sel = ConventionPopulation::selectApplicable($versions, ConventionPopulation::profile($contract));
            $r = $sel['rule'];
            $row = $r ? collect((array) ($r->value['rows'] ?? []))->first(fn ($x) => $norm($x['coefficient'] ?? '') === $norm($coefficient)) : null;
            if ($row) {
                $found = ['rule' => $r, 'row' => $row];
                if ($r->isApplicable()) {
                    break; // a validated table wins over one still to review
                }
            }
        }
        if (! $found) {
            return ['status' => $groups->isEmpty() ? 'none' : 'coefficient_unknown'];
        }
        $p = ['status' => $found['rule']->isApplicable() ? 'applicable' : 'to_review', 'rule' => $found['rule'], 'reference' => $found['rule']->reference];
        $row = $found['row'];
        $amount = (float) str_replace(',', '.', (string) (($row['amounts'] ?? [])[0] ?? ''));

        return ['status' => $row && $amount ? $p['status'] : ($p['status'] === 'applicable' ? 'coefficient_unknown' : $p['status']),
            'kind' => $p['rule']->value['kind'] ?? null, 'cents' => $amount ? (int) round($amount * 100) : null, 'job' => $row['job'] ?? null, 'reference' => $p['reference']];
    }

    private function scope(Company $company, ?EmploymentContract $contract): ?string
    {
        // tenant-bound : an establishment is read only within the company concerned
        $est = $contract?->establishment_id && $company->id ? Establishment::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $contract->establishment_id)->first() : null;

        return ($est?->convention_scope ?: null) ?? ($company->convention_scope ?: null);
    }

    private static function add(Carbon $from, array $v): Carbon
    {
        return match ($v['unit']) { 'day' => $from->copy()->addDays((int) $v['value']), 'week' => $from->copy()->addWeeks((int) $v['value']), default => $from->copy()->addMonthsNoOverflow((int) $v['value']) };
    }
}
