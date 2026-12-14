<?php

namespace App\Modules\Workforce\Contract;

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
    public const VALUES = ['staff_group' => ['roulant', 'sedentaire'], 'driving_job' => ['grand_routier', 'courte_distance', 'messagerie', 'autre'], 'night_work' => ['contractual', 'none'],
        'vehicle_class' => ['light', 'heavy']];

    /**
     * M-D.3 (TRM-0) — in a transport company, who drives what is asked of the company whatever the convention's validated
     * provisions : staff group, driving activity (incl. messagerie / parcel delivery) and vehicle class (van ≤ 3.5 t or
     * heavier). A FACT the company confirms per contract (status `to_confirm`, never a blocking task) ; a value read from
     * the function's title or from the deliveries is only a proposal ; nothing here decides which regulation applies.
     */
    private const TRANSPORT_DOMAINS = ['logistique'];

    /** @return list<array{key: string, value: ?string, status: string, source: string, detail: ?string, needed: bool, proposal?: ?string, choices?: list<string>}> */
    public static function of(Company $company, EmploymentContract $contract, string $day): array
    {
        $needed = PopulationInference::neededDimensions($company, $contract, $day);
        $inf = PopulationInference::for($contract, $company);
        $declared = (array) (($contract->metadata ?? [])['population'] ?? []);
        $transport = in_array($company->jobdomain_key, self::TRANSPORT_DOMAINS, true);
        $drives = $transport && ! isset($declared['staff_group']) ? self::drivesNow($company, $contract) : false;
        $rows = [];
        foreach (['staff_group', 'driving_job', 'night_work', 'vehicle_class'] as $k) {
            $i = $inf[$k];
            $need = in_array($k, $needed, true) && ($k !== 'driving_job' || ($inf['staff_group']['value'] ?? null) === 'roulant');
            $row = ['key' => $k, 'value' => $i['value'], 'source' => $i['source'], 'detail' => $i['detail'], 'needed' => $need, 'choices' => self::VALUES[$k],
                'status' => isset($declared[$k]) ? 'confirmed' : ($i['value'] !== null ? 'deduced' : ($need ? 'to_complete' : 'not_needed'))];
            $roulant = ($declared['staff_group'] ?? $inf['staff_group']['value'] ?? ($drives ? 'roulant' : null)) === 'roulant';
            if ($transport && ! isset($declared[$k]) && $row['status'] !== 'to_complete'
                && ($k === 'staff_group' || (in_array($k, ['driving_job', 'vehicle_class'], true) && $roulant))) {
                // shown for confirmation : a title-based value is a proposal, the deliveries propose « roulant »
                $row['status'] = 'to_confirm';
                $row['proposal'] = $i['value'] ?? ($k === 'staff_group' && $drives ? 'roulant' : null);
                if ($i['value'] === null && $row['proposal'] !== null) {
                    $row['source'] = 'deliveries';
                }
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

    /** the module evidence says the person drives (e.g. deliveries assigned in the last 90 days) : a hint, never a source */
    private static function drivesNow(Company $company, EmploymentContract $contract): bool
    {
        $uid = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($contract->employee_id)->value('user_id');

        return $uid && \App\Core\Fields\FunctionActivity::evidenced((int) $company->id, (int) $uid, \App\Core\Fields\TagDictionary::DRIVING);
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
