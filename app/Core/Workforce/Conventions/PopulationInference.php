<?php

namespace App\Core\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;

/**
 * ADR-928 — what Leezr can DEDUCE reliably about who a person is for the convention, from what the company already
 * entered (the function, the convention's classification, the contract), and where each answer comes from. Nothing is
 * guessed : an answer that cannot be told reliably is null (the company is asked — only when a provision needs it).
 *   staff_group  : « roulant » when the function names a driving job ; « sedentaire » when it is a non-driving job of the
 *                  convention's own classification ; otherwise unknown ;
 *   driving_job  : « grand_routier » / « courte_distance » when the function's title says so ; otherwise unknown.
 * A value the company declared (contract metadata.population) always wins over a deduction.
 */
final class PopulationInference
{
    /** M-D.3 (K1) — the title patterns are the JobDomain's (population_capability.title_hints), never a sector list in Core */
    private static function hints(?Company $company): array
    {
        return (array) (\App\Core\Jobdomains\JobdomainRegistry::capability($company?->jobdomain_key, 'population_capability')['title_hints'] ?? []);
    }

    private static function hinted(array $hints, string $dim, string $title): ?string
    {
        foreach ((array) ($hints[$dim] ?? []) as $value => $pattern) {
            if ($title !== '' && @preg_match($pattern, $title)) {
                return (string) $value;
            }
        }

        return null;
    }

    /** @return array<string, array{value: ?string, source: string, detail: ?string}> */
    private static array $memo = [];

    public static function flush(): void
    {
        self::$memo = [];
    }

    public static function for(?EmploymentContract $contract, ?Company $company = null): array
    {
        // read for every rule of every day of a planning : memoised per contract version (a confirmation saves the contract)
        // flushed by any change of a person, a function, a contract or a provision (AppServiceProvider) ; 30 s at most otherwise
        $key = $contract?->id ? $contract->id.'|'.$contract->updated_at?->getTimestamp().'|'.md5(json_encode(($contract->metadata ?? [])['population'] ?? [])) : null;
        if ($key && isset(self::$memo[$key]) && self::$memo[$key]['at'] > microtime(true) - 30) {
            return self::$memo[$key]['value'];
        }
        if (count(self::$memo) > 500) {
            self::$memo = [];
        }

        $value = self::compute($contract, $company);
        if ($key) {
            self::$memo[$key] = ['value' => $value, 'at' => microtime(true)];
        }

        return $value;
    }

    private static function compute(?EmploymentContract $contract, ?Company $company): array
    {
        $declared = (array) (($contract?->metadata ?? [])['population'] ?? []);
        $employee = $contract?->employee_id ? Employee::withoutGlobalScopes()->where('company_id', $contract->company_id)->with('jobRole:id,title')->find($contract->employee_id) : null;
        $title = trim((string) $employee?->jobRole?->title);
        $company ??= $contract?->company_id ? Company::withoutGlobalScopes()->find($contract->company_id) : null;
        $hints = self::hints($company);
        $out = [];
        foreach (['staff_group', 'driving_job', 'night_work', 'vehicle_class'] as $k) {
            if (isset($declared[$k]) && $declared[$k] !== '') {
                $out[$k] = ['value' => (string) $declared[$k], 'source' => ($declared['sources'][$k] ?? 'declared'), 'detail' => null];
            }
        }
        if (! isset($out['staff_group'])) {
            $fromTitle = self::hinted($hints, 'staff_group', $title);
            $out['staff_group'] = match (true) {
                $fromTitle !== null => ['value' => $fromTitle, 'source' => 'function', 'detail' => $title],
                $title !== '' && self::isClassifiedNonDriving($title, $contract, $company, $hints) => ['value' => 'sedentaire', 'source' => 'classification', 'detail' => $title],
                default => ['value' => null, 'source' => 'unknown', 'detail' => $title ?: null],
            };
        }
        if (! isset($out['driving_job'])) {
            $job = ($out['staff_group']['value'] ?? null) === 'roulant' ? self::hinted($hints, 'driving_job', $title) : null;
            $out['driving_job'] = $job !== null ? ['value' => $job, 'source' => 'function', 'detail' => $title] : ['value' => null, 'source' => 'unknown', 'detail' => null];
        }
        $out['night_work'] ??= ['value' => null, 'source' => 'unknown', 'detail' => null]; // a contract clause : declared, or proposed from the planning
        // M-D.3 (TRM-0) — the vehicle actually driven (van up to 3.5 t / heavier) : only the company knows it, never deduced
        $out['vehicle_class'] ??= ['value' => null, 'source' => 'unknown', 'detail' => null];

        return $out;
    }

    /** the title is one of the convention's classified jobs, and not a driving one */
    private static function isClassifiedNonDriving(string $title, ?EmploymentContract $contract, ?Company $company, array $hints = []): bool
    {
        $company ??= $contract?->company_id ? Company::withoutGlobalScopes()->find($contract->company_id) : null;
        $cc = $company ? (ApplicableConvention::resolve($company, $contract)['id'] ?? null) : null;
        if (! $cc) {
            return false;
        }
        $needle = mb_strtolower($title);

        return ConventionCollectiveRule::where('convention_collective_id', $cc)->where('rule_type', 'classification')->get(['value'])
            ->flatMap(fn ($r) => collect((array) ($r->value['levels'] ?? []))->flatMap(fn ($l) => (array) ($l['jobs'] ?? [])))
            ->contains(fn ($job) => mb_strtolower((string) $job) === $needle && self::hinted($hints, 'staff_group', (string) $job) !== 'roulant');
    }

    /**
     * The population dimensions the applicable convention's provisions actually target (active at the date) : the only
     * ones worth asking about. `staff_group` / `driving_job` are also needed when an equivalence regime targets them.
     *
     * @return list<string> profile keys
     */
    public static function neededDimensions(?Company $company, ?EmploymentContract $contract, string $date): array
    {
        $cc = $company ? (ApplicableConvention::resolve($company, $contract)['id'] ?? null) : null;
        // only the unknown dimensions of provisions that MAY concern the person : a provision another known answer already
        // excludes (e.g. an ambulance rule for a logistics company) asks nothing
        $profile = ConventionPopulation::profile($contract, $company);
        // ADR-954 (S) — only a VALIDATED provision may ask the Company something : a rule still in legal review applies to
        // nobody, so it must not turn into « À préciser » tasks (it stays Platform's work)
        $dims = $cc ? ConventionCollectiveRule::where('convention_collective_id', $cc)->activeAt($date)->whereNotNull('population')->get()
            ->filter(fn (ConventionCollectiveRule $r) => $r->isApplicable())
            ->flatMap(function ($r) use ($profile) {
                $unknown = [];
                foreach ((array) $r->population as $dim => $values) {
                    $have = $profile[ConventionPopulation::DIMENSIONS[$dim] ?? $dim] ?? null;
                    if ($have === null) {
                        $unknown[] = $dim;
                    } elseif (! in_array(mb_strtolower((string) $have), (array) $values, true)) {
                        return []; // excluded by a known answer
                    }
                }

                return $unknown;
            })->unique()->values()->all() : [];
        $eq = $company?->market_key ? \App\Core\Markets\MarketRuleSet::applicable($company->market_key, 'workforce', 'weekly_hours_equivalence', $date) : null;
        if ($eq) {
            $dims = array_merge($dims, ['staff_groups', 'driving_jobs']);
        }

        return array_values(array_unique(array_map(fn ($d) => ConventionPopulation::DIMENSIONS[$d] ?? $d, $dims)));
    }
}
