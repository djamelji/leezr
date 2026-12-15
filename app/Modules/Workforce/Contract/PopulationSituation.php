<?php

namespace App\Modules\Workforce\Contract;

use App\Core\Jobdomains\JobdomainCapabilities;
use App\Core\Models\Company;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\Conventions\PopulationInference;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Carbon\CarbonImmutable;

/**
 * ADR-928 — the person's situation for the convention, in the « Cadre de travail » card : each answer, where it comes
 * from (declared / deduced from the function, the classification, the establishment, the planning) and whether the
 * applicable convention NEEDS it. Only a needed answer that cannot be deduced reliably is asked ; a proposal from the
 * planning (habitual night work) is shown for confirmation, never applied before.
 */
final class PopulationSituation
{
    /*
     * MF-4 (C6) — the dimensions and their values are the ones the company's trade DECLARES (JobdomainCapabilities) plus
     * the universal ones (night work) ; a dimension the applicable convention needs but the trade does not declare is
     * still asked, with the values the convention's provisions use. No sector value is written here.
     */

    /*
     * M-D.3 (K1/K2) — the dimensions the company's JobDomain declares in its population_capability are asked of the
     * company per contract, whatever the convention's validated provisions (status `to_confirm`, never a blocking task).
     * A value read from the function's title or from a module's activity evidence is only a proposal : the provisions
     * targeting it apply once confirmed. No sector is named here ; a JobDomain without the capability asks nothing.
     */

    /** @return list<array{key: string, value: ?string, status: string, source: string, detail: ?string, needed: bool, proposal?: ?string, choices?: list<string>}> */
    public static function of(Company $company, EmploymentContract $contract, string $day): array
    {
        $needed = PopulationInference::neededDimensions($company, $contract, $day);
        $inf = PopulationInference::for($contract, $company);
        $declared = (array) (($contract->metadata ?? [])['population'] ?? []);
        $caps = JobdomainCapabilities::forCompany($company);
        $cap = JobdomainCapabilities::populationCapability($caps);
        $confirm = (array) ($cap['confirm'] ?? []);
        $evidence = $confirm ? self::evidenceProposals($company, $contract, (array) ($cap['activity_evidence'] ?? [])) : [];
        $rows = [];
        foreach (self::dimensionsOf($company, $contract, $needed, $caps) as $dim) {
            $k = $dim['key'];
            $i = $inf[$k] ?? (isset($declared[$k]) ? ['value' => (string) $declared[$k], 'source' => $declared['sources'][$k] ?? 'declared', 'detail' => null]
                : ['value' => null, 'source' => 'unknown', 'detail' => null]);
            // a dimension that depends on another one is needed only once that one has the value it depends on
            $need = in_array($k, $needed, true) && collect((array) ($dim['depends_on'] ?? []))->every(fn ($v, $d) => ($inf[$d]['value'] ?? $declared[$d] ?? null) === $v);
            // MF-4 — a value the company confirmed stays one of its choices even once the trade withdraws it (never degraded)
            $kept = isset($declared[$k]) && ! in_array((string) $declared[$k], array_column($dim['values'], 'key'), true) ? [(string) $declared[$k]] : [];
            $row = ['key' => $k, 'value' => $i['value'], 'source' => $i['source'], 'detail' => $i['detail'], 'needed' => $need, 'choices' => array_merge(array_column($dim['values'], 'key'), $kept),
                'status' => isset($declared[$k]) ? 'confirmed' : ($i['value'] !== null ? 'deduced' : ($need ? 'to_complete' : 'not_needed')),
                'label' => $dim['label'], 'choice_labels' => array_column($dim['values'], 'label', 'key') + array_fill_keys($kept, $kept[0] ?? '')];
            if (in_array($k, $confirm, true) && ! isset($declared[$k])) {
                // a suggestion, never applied before confirmation
                $row['value'] = null;
                $row['proposal'] = $i['value'] ?? ($evidence[$k] ?? null);
                if ($i['value'] === null && $row['proposal'] !== null) {
                    $row['source'] = 'activity';
                }
                $asked = collect((array) ($dim['depends_on'] ?? []))
                    ->every(fn ($v, $d) => ($declared[$d] ?? $inf[$d]['value'] ?? $evidence[$d] ?? null) === $v);
                $row['status'] = $need ? 'to_complete' : ($asked ? 'to_confirm' : 'not_needed');
            }
            if ($k === 'night_work' && ! isset($declared[$k]) && $need) {
                [$row['proposal'], $anyNight] = self::nightFromPlanning($company, $contract, $day);
                // ADR-954.5 (D) — asked only once the published planning really holds night hours ; before that (no
                // planning yet, or no night at all over 8 weeks) it is deferred, not a task
                $row['status'] = $anyNight ? 'to_complete' : 'deferred';
            }
            $rows[] = $row;
        }
        $profile = ConventionPopulation::profile($contract, $company);
        foreach (['sub_sector', 'territory'] as $k) {
            $need = in_array($k, $needed, true);
            // the sub-sector as the convention writes it (its annex label), never the technical key
            $label = $k === 'sub_sector' && $profile[$k] !== null ? self::sectorLabel($company, $contract, (string) $profile[$k]) : null;
            $rows[] = ['key' => $k, 'value' => $profile[$k], 'label' => $label, 'source' => $k === 'sub_sector' ? 'company_or_establishment' : 'establishment', 'detail' => null, 'needed' => $need,
                'status' => $profile[$k] !== null ? 'deduced' : ($need ? 'to_complete' : 'not_needed')];
        }

        return $rows;
    }

    /**
     * the dimensions shown for this person : the trade's and the universal ones, and any dimension the applicable
     * convention needs (with the values its provisions use when the trade declares none)
     *
     * @return list<array{key: string, label: string, values: list<array{key: string, label: string}>, depends_on: ?array}>
     */
    private static function dimensionsOf(Company $company, EmploymentContract $contract, array $needed, array $caps): array
    {
        $dims = collect(JobdomainCapabilities::dimensions($caps))->keyBy('key');
        foreach (array_diff(array_intersect($needed, array_values(ConventionPopulation::DIMENSIONS)), ['sub_sector', 'territory', 'category', 'work_model', 'time_basis'], $dims->keys()->all()) as $k) {
            $values = self::conventionValues($company, $contract, $k);
            $dims[$k] = ['key' => $k, 'label' => $k, 'order' => 100, 'depends_on' => null, 'values' => array_map(fn ($v) => ['key' => $v, 'label' => $v], $values)];
        }

        return $dims->sortBy('order')->values()->all();
    }

    /** the values the applicable convention's provisions use for a dimension (a needed dimension the trade does not declare) */
    public static function conventionValues(Company $company, ?EmploymentContract $contract, string $dimension): array
    {
        $cc = \App\Core\Workforce\Conventions\ApplicableConvention::resolve($company, $contract)['id'] ?? null;
        $plural = array_search($dimension, ConventionPopulation::DIMENSIONS, true);

        return $cc && $plural ? \App\Core\Workforce\ConventionCollectiveRule::where('convention_collective_id', $cc)->whereNotNull('population')->get(['population'])
            ->flatMap(fn ($r) => (array) (((array) $r->population)[$plural] ?? []))->map(fn ($v) => (string) $v)->unique()->sort()->values()->all() : [];
    }

    /** @return list<string> the values a company may confirm for a dimension of a person */
    public static function choices(Company $company, ?EmploymentContract $contract, string $dimension): array
    {
        $values = JobdomainCapabilities::values(JobdomainCapabilities::forCompany($company), $dimension);
        $values = $values !== [] ? $values : self::conventionValues($company, $contract, $dimension);
        // the answer already confirmed on this contract stays valid after the trade withdraws it (MF-4 : never degraded)
        $kept = (($contract?->metadata ?? [])['population'] ?? [])[$dimension] ?? null;

        return $kept !== null && ! in_array((string) $kept, $values, true) ? [...$values, (string) $kept] : $values;
    }

    /**
     * what the modules' activity evidence (e.g. deliveries of the last 90 days, when that module is active) proposes for
     * this person, per the JobDomain's mapping activity tag → dimension value : a hint, never a source
     *
     * @return array<string, string>
     */
    private static function evidenceProposals(Company $company, EmploymentContract $contract, array $mapping): array
    {
        $uid = $mapping ? \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($contract->employee_id)->value('user_id') : null;
        $out = [];
        foreach ($uid ? $mapping : [] as $tag => $values) {
            if (\App\Core\Fields\FunctionActivity::evidenced((int) $company->id, (int) $uid, (string) $tag)) {
                $out += (array) $values;
            }
        }

        return $out;
    }

    private static function sectorLabel(Company $company, EmploymentContract $contract, string $slug): string
    {
        $cc = \App\Core\Workforce\Conventions\ApplicableConvention::resolve($company, $contract)['id'] ?? null;
        $annex = $cc ? \App\Core\Workforce\ConventionCollectiveRule::where('convention_collective_id', $cc)->whereNotNull('annex')->distinct()->pluck('annex')
            ->first(fn ($a) => ConventionPopulation::scopeSlug((string) $a) === $slug) : null;
        $label = $annex ?: str_replace('_', ' ', $slug);

        return mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }

    /**
     * habitual night work in the published planning of the last 8 weeks (≥ 3 h of night at least twice a week, 4 weeks)
     *
     * @return array{0: ?string, 1: bool} the proposal, and whether any night hour was planned at all
     */
    private static function nightFromPlanning(Company $company, EmploymentContract $contract, string $day): array
    {
        $w = app(WorkforceRuleResolver::class)->resolveWorkTimeRules($company, \Illuminate\Support\Carbon::parse($day), $contract);
        [$ns, $ne] = [$w['night_work_start']['value'] ?? null, $w['night_work_end']['value'] ?? null];
        if (! $ns || ! $ne) {
            return [null, true]; // no night window known : cannot tell, keep the question
        }
        $from = CarbonImmutable::parse($day)->subWeeks(8)->toDateString();
        $shifts = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $company->id)->where('employee_id', $contract->employee_id)
            ->whereIn('status', [\App\Core\Workforce\Shift::STATUS_PUBLISHED, \App\Core\Workforce\Shift::STATUS_COMPLETED])->whereBetween('date', [$from, $day])->get(['date', 'start_at', 'end_at']);
        if ($shifts->isEmpty()) {
            return [null, false];
        }
        $night = function ($s) use ($ns, $ne) {
            $start = CarbonImmutable::parse($s->start_at);
            $end = CarbonImmutable::parse($s->end_at);
            $winStart = CarbonImmutable::parse($start->toDateString().' '.$ns);
            $winEnd = CarbonImmutable::parse($start->toDateString().' '.$ne);
            $winEnd = $winEnd->lte($winStart) ? $winEnd->addDay() : $winEnd;
            $overlap = fn ($a, $b) => max(0, min($end->getTimestamp(), $b->getTimestamp()) - max($start->getTimestamp(), $a->getTimestamp()));

            return ($overlap($winStart, $winEnd) + $overlap($winStart->subDay(), $winEnd->subDay())) / 3600;
        };
        $weeks = $shifts->filter(fn ($s) => $night($s) >= 3)->groupBy(fn ($s) => CarbonImmutable::parse($s->date)->startOfWeek()->toDateString())->filter(fn ($g) => $g->count() >= 2)->count();

        $none = $shifts->every(fn ($s) => $night($s) == 0);

        return [$weeks >= 4 ? 'contractual' : ($none ? 'none' : null), ! $none];
    }
}
