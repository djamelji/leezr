<?php

namespace App\Modules\Workforce\Planning\Compliance;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Rules\ArticulationMode;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * C2.2 (ADR-907) — PROSPECTIVE compliance of a planning, before (and at) publication.
 *
 * One engine for the board alerts, the publication preview and the publication itself (server authority). It evaluates
 * the planned shifts of each employee over the reference weeks of the range, with the rules resolved by
 * WorkforceRuleResolver for the employee's contract AS IT STANDS at each week (C2 dated contract, C2.1 convention and
 * population, C1 review status) — never a value coded here.
 *
 * Checks : daily rest between two worked days · daily / weekly maximum durations (reference week of the Market) ·
 * weekly rest (an uninterrupted rest of the Market minimum, whose part beyond the daily rest falls inside the reference
 * week) · worked days per reference week and consecutive worked days (legal limits only when published ; company
 * constraints as additional conditions) · rolling average weekly hours when configured.
 *
 * Severity : a breach of an imperative rule (any articulation but company_config, whatever layer gives the binding value)
 * is BLOCKING — no confirmation lifts it ; no legal derogation mechanism is published, so none is offered. A company
 * constraint follows the company's behaviour (inform | warn | block | approve with a written reason). A rule missing,
 * not published, to review, or a conventional provision not applicable as such makes the person « not verifiable »,
 * NEVER « compliant ».
 */
final class PlanningComplianceEngine
{
    public const BLOCKING = 'blocking';
    public const APPROVAL = 'approval';
    public const WARNING = 'warning';
    public const INFO = 'info';

    private const RANK = ['compliant' => 0, 'unverified' => 1, self::INFO => 1, self::WARNING => 2, self::APPROVAL => 3, self::BLOCKING => 4];
    private const FORFAIT = ['forfait_jours', 'forfait_heures'];
    private const DAYS = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 0];

    /**
     * C2.2.1 — the checks every planning must pass to be published safely. One of them that cannot be evaluated
     * (no rule, no reference week, or a reading the legal reviewer must settle) is a CRITICAL unknown : the publication
     * then needs an explicit, recorded acknowledgement — never a derogation, never « compliant ». Any published rule that
     * cannot be evaluated for a reason of interpretation is critical too.
     */
    public const CRITICAL = ['daily_rest', 'daily_max', 'weekly_max', 'weekly_rest'];

    /** Why a check is not verifiable : missing data, no rule, a rule not validated, a reading to settle, the contract regime. */
    public const CAUSES = ['data', 'rule', 'validation', 'interpretation', 'regime'];

    /**
     * M-D.1 — the duration limits of the common law that the road-crew regime (TRM : service time, equivalences, décret
     * 83-40, EU driving times) derogates from. For a road-crew person they are NOT shown as certain infringements while
     * Leezr does not cover that regime (ADR-957.4) : still computed and shown, as warnings whose applicability is not
     * established ; a provision of the convention aimed at its population keeps its full force. Nothing is disabled.
     */
    private const ROAD_CREW_DEROGABLE = ['daily_max', 'weekly_max', 'weekly_hours_avg', 'daily_rest'];

    public function __construct(private WorkforceRuleResolver $resolver) {}

    /**
     * @param  list<int>  $employeeIds
     * @param  array{batch?: list<int>, virtual?: list<array>, exclude?: list<int>, resulting?: bool}  $opts  batch = shifts
     *        being published (only findings touching it block) ; resulting = evaluate the planning AS IT WILL BE PUBLISHED
     *        (published shifts + the batch ; the other drafts stay out until they are published themselves)
     */
    public function evaluate(int $companyId, array $employeeIds, string $from, string $to, array $opts = []): array
    {
        $company = Company::withoutGlobalScopes()->findOrFail($companyId);
        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $employeeIds)->get()->keyBy('id');
        $people = [];
        foreach (array_values(array_unique(array_map('intval', $employeeIds))) as $id) {
            if ($employees->has($id)) {
                $people[] = $this->forEmployee($company, $employees->get($id), $from, $to, $opts);
            }
        }
        $status = 'compliant';
        foreach ($people as $p) {
            $status = self::RANK[$p['status']] > self::RANK[$status] ? $p['status'] : $status;
        }

        $critical = collect($people)->flatMap(fn ($p) => collect($p['unverifiable'])->where('critical', true)
            ->map(fn ($u) => ['employee_id' => $p['employee_id'], 'name' => $p['name'], 'key' => $u['key'], 'cause' => $u['cause'], 'message' => $u['message']]))->values();
        // C2.2.1 — the Market's ESSENTIAL referential is missing (no rule, no reference week) : never lifted by a checkbox ;
        // only the Platform completes it. A reading to settle (interpretation) still needs an explicit acknowledgement.
        $referential = $critical->where('cause', 'rule')->unique('key')->values();
        $critical = $critical->where('cause', '!=', 'rule')->values()->all();

        return [
            'from' => $from, 'to' => $to, 'status' => $people ? $status : 'empty',
            'blocking' => $status === self::BLOCKING,
            'needs_approval' => collect($people)->flatMap(fn ($p) => $p['findings'])->contains(fn ($f) => $f['in_batch'] && $f['severity'] === self::APPROVAL),
            // C2.2.1 — critical checks that could not be evaluated : publishing needs an explicit acknowledgement
            'critical_unverifiable' => $critical,
            'needs_acknowledgement' => $critical !== [],
            'referential_incomplete' => $referential->isNotEmpty(),
            'referential_missing' => $referential->map(fn ($u) => ['key' => $u['key'], 'message' => $u['message']])->all(),
            'market_key' => $company->market_key,
            'counts' => collect($people)->countBy('status')->all(),
            'employees' => $people,
        ];
    }

    /** Anticipated alerts of a draft operation (create, move, drag-and-drop) : the reference weeks around the shift. */
    public static function alertsForShift(Shift $shift): array
    {
        $d = CarbonImmutable::parse($shift->date->toDateString());
        try {
            $e = app(self::class)->evaluate((int) $shift->company_id, [(int) $shift->employee_id], $d->subDay()->toDateString(), $d->addDay()->toDateString())['employees'][0] ?? null;
        } catch (\Throwable $x) { // an alert never makes a draft operation fail ; the publication decides
            report($x);
            $e = null;
        }

        return ['status' => $e['status'] ?? 'empty', 'findings' => $e['findings'] ?? [], 'unverifiable' => $e['unverifiable'] ?? []];
    }

    private function forEmployee(Company $company, Employee $employee, string $from, string $to, array $opts): array
    {
        try {
            $zone = ShiftTime::employeeZone($company->id, $employee->id);
            $zoneMissing = false;
        } catch (\DomainException) { // CU : no zone is assumed — the shifts carry their own ; said
            $zone = Shift::withoutGlobalScopes()->where('company_id', $company->id)->where('employee_id', $employee->id)->whereNotNull('timezone')->latest('date')->value('timezone') ?: 'UTC';
            $zoneMissing = true;
        }
        $fromD = CarbonImmutable::parse($from, $zone)->startOfDay();
        $toD = CarbonImmutable::parse($to, $zone)->startOfDay();
        $batch = array_map('intval', $opts['batch'] ?? []);
        $ctx = new \stdClass;
        $ctx->rules = [];
        $ctx->findings = [];
        $ctx->unverifiable = [];
        $ctx->toReview = [];
        $ctx->checks = [];
        $ctx->calendar = []; // ADR-910 R4 — years without public-holiday calendar
        $ctx->restUsed = []; // gap start => [the reference week that counted it as its weekly rest, that week is in the range]

        if ($zoneMissing) { // instants stay exact (each shift carries its zone) ; the weeks are cut in the fallback zone
            $this->unverifiable($ctx, 'zone', __('shift_rules.zone_not_configured'), [], 'data');
        }
        $at = fn (CarbonImmutable $d) => $this->rulesAt($ctx, $company, $employee, $d);
        $first = $at($fromD);
        $ctx->roadCrewDowngraded = [];
        if ($first['road_crew'] || $at($toD)['road_crew']) { // M-D.1 : the coverage limit is SAID, with or without a finding
            $this->unverifiable($ctx, 'road_crew_regime', __('planning_compliance.road_crew_regime'), [], 'regime');
        }
        $rollWeeks = (int) min(26, max(0, (int) ($first['limits']['weekly_hours_avg_weeks']['value'] ?? 0)));
        $items = $this->items($company->id, $employee->id, $fromD->subDays(7 * max(2, $rollWeeks) + 8), $toD->addDays(8), $opts, $zone);
        $inRange = fn (string $date) => $date >= $fromD->toDateString() && $date <= $toD->toDateString();
        $touch = fn (array $ids) => $batch === [] || array_intersect($ids, $batch) !== [] || in_array(null, $ids, true);
        $add = function (array $f) use ($ctx, $touch, $at, $zone) {
            // M-D.1 : a common-law duration limit for a road-crew person — its applicability is not established
            if (($f['kind'] ?? null) === 'rule' && in_array($f['check'], self::ROAD_CREW_DEROGABLE, true) && ($f['rule']['source'] ?? null) !== 'convention'
                && isset($f['dates'][0]) && ($at(CarbonImmutable::parse($f['dates'][0], $zone))['road_crew'] ?? false)) {
                $f['severity'] = in_array($f['severity'], [self::BLOCKING, self::APPROVAL], true) ? self::WARNING : $f['severity'];
                $f['message'] .= ' '.__('planning_compliance.road_crew_not_established');
                $f['rule']['applicability'] = 'not_established_road_crew';
                $f['rule']['derogation'] = null;
                $ctx->roadCrewDowngraded[$f['check']] = true;
            }
            $f['in_batch'] = $touch($f['shift_ids']);
            $f['shift_ids'] = array_values(array_filter($f['shift_ids'], fn ($id) => $id !== null));
            $ctx->findings[] = $f;
        };

        // ── daily rest + daily maximum (per worked day) ──
        $byStart = collect($items)->sortBy(fn ($i) => $i['start']->getTimestamp())->values();
        for ($k = 1; $k < $byStart->count(); $k++) {
            [$prev, $next] = [$byStart[$k - 1], $byStart[$k]];
            if ($prev['date'] === $next['date'] || ! $inRange($next['date']) && ! $inRange($prev['date'])) {
                continue; // the daily rest separates two worked DAYS (split shifts of one day are not concerned)
            }
            $r = $at(CarbonImmutable::parse($next['date'], $zone))['work']['daily_rest_min_hours'] ?? null;
            if (! $this->has($ctx, 'daily_rest', $r)) {
                continue;
            }
            $min = (int) round($r['value'] * 60);
            $gap = (int) floor(($next['start']->getTimestamp() - $prev['end']->getTimestamp()) / 60);
            if ($gap < $min) {
                $earliest = $prev['end']->addMinutes($min);
                $add($this->finding('daily_rest', $this->severity($r), $r, [$prev['id'], $next['id']], [$prev['date'], $next['date']], $gap, $min,
                    __('planning_compliance.daily_rest', ['from' => $this->when($prev['end'], $prev['tz']), 'to' => $this->when($next['start'], $next['tz']), 'observed' => $this->hm($gap), 'limit' => $this->hm($min)]),
                    __('planning_compliance.daily_rest_action', ['earliest' => $this->when($earliest, $next['tz'])])));
            }
            $this->pass($ctx, 'daily_rest', $gap >= $min);
        }
        foreach (collect($items)->groupBy('date') as $date => $day) {
            if (! $inRange($date)) {
                continue;
            }
            $rules = $at(CarbonImmutable::parse($date, $zone));
            if ($rules['forfait']) {
                $this->daysEligibility($ctx, $rules);
                $this->unverifiable($ctx, 'regime', __('planning_compliance.regime_hours', ['model' => $rules['work_model']]), [], 'regime');

                continue;
            }
            $r = $rules['work']['daily_hours_max'] ?? null;
            if (! $this->has($ctx, 'daily_max', $r)) {
                continue;
            }
            $min = (int) round($r['value'] * 60);
            $sum = (int) $day->sum('work');
            if ($sum > $min) {
                $add($this->finding('daily_max', $this->severity($r), $r, $day->pluck('id')->all(), [$date], $sum, $min,
                    __('planning_compliance.daily_max', ['day' => $this->day($date, $zone), 'observed' => $this->hm($sum), 'limit' => $this->hm($min)]),
                    __('planning_compliance.daily_max_action', ['excess' => $this->hm($sum - $min)])));
            }
            $this->pass($ctx, 'daily_max', $sum <= $min);
        }

        // ── ADR-910 R4 (GA-15) — public holidays : the Market's territorial calendar (national + subdivision of the place),
        // DATA only. A shift on a holiday is SAID ; Leezr derives no rule (closure, premium, solidarity day) from it — the
        // Company decides under its convention. A year without calendar is said too, never read as « no holiday ».
        $subdivision = $first['contract'] ? $this->resolver->subdivisionFor($company, $first['contract']) : null;
        foreach (collect($items)->filter(fn ($i) => $inRange($i['date']))->groupBy('date') as $date => $day) {
            $cal = \App\Core\Markets\PublicHolidays::calendarFor($company->market_key, (int) substr($date, 0, 4), $subdivision);
            if ($cal === null) { // said apart : it changes no compliance status (no holiday rule is applied either way)
                $ctx->calendar[(int) substr($date, 0, 4)] = __('planning_compliance.holidays_missing', ['year' => substr($date, 0, 4)]);

                continue;
            }
            if (isset($cal[$date])) {
                $add(['check' => 'public_holiday', 'severity' => self::INFO, 'kind' => 'calendar', 'dates' => [$date], 'observed' => 0, 'limit' => 0,
                    'shift_ids' => $day->pluck('id')->all(),
                    'rule' => ['label' => __('planning_compliance.checks.public_holiday'), 'value' => null, 'source' => 'calendar', 'reference' => null, 'review_status' => null,
                        'population' => null, 'origin' => __('planning_compliance.origin.calendar'), 'derogation' => null],
                    'message' => __('planning_compliance.public_holiday', ['day' => $this->day($date, $zone), 'name' => $cal[$date]]),
                    'action' => __('planning_compliance.public_holiday_action')]);
            }
        }

        // ── ADR-928 — validated legal rules the planning did not check : a night worker's daily limit, Sunday rest, 1 May ──
        $this->legalDayChecks($ctx, $add, collect($items)->filter(fn ($i) => $inRange($i['date'])), $company, $first['contract'] ?? null, $zone);

        // ── reference weeks : weekly maximum, weekly rest, worked days, rolling average ──
        $ref = $this->referencePeriod($company, $toD, $first['contract']);
        if ($ref === null) {
            $this->unverifiable($ctx, 'reference_period', __('planning_compliance.reference_missing'), [], 'rule', true);
            $ctx->checks['weekly_rest'] = 'not_verifiable';
        } else {
            if (($ref['review_status'] ?? null) !== 'validated') {
                $ctx->toReview['weekly_reference_period'] = true; // the week itself is a Market value to review
            }
            $weekly = [];
            // C2.2.1 — the neighbouring weeks are read too (silently) : a rest shared with them is seen whatever the range
            $prevWs = $this->weekStart($fromD, $ref)->subWeek();
            $lastWs = $this->weekStart($toD, $ref)->addWeek();
            $startWs = $this->weekStart($fromD->subWeeks($rollWeeks), $ref);
            for ($ws = $startWs->lt($prevWs) ? $startWs : $prevWs; $ws->lte($lastWs); $ws = $ws->addWeek()) {
                $we = $ws->addWeek();
                $dates = array_map(fn ($n) => $ws->addDays($n)->toDateString(), range(0, 6));
                $wItems = collect($items)->filter(fn ($i) => in_array($i['date'], $dates, true));
                $weekly[$ws->toDateString()] = ['sum' => (int) $wItems->sum('work'), 'ids' => $wItems->pluck('id')->all()];
                if ($we->lte($fromD) || $ws->gt($toD) || $wItems->isEmpty() || ! $wItems->contains(fn ($i) => $inRange($i['date']))) {
                    if ($wItems->isNotEmpty() && $ws->gte($prevWs)) {
                        $this->weekRest($ctx, $add, $at($ws->startOfDay()), $items, $ws, $we, [], $dates,
                            ['from' => $this->day($dates[0], $zone), 'to' => $this->day($dates[6], $zone)], true);
                    }

                    continue; // padding weeks feed the rolling average and the shared-rest reading only
                }
                $rules = $at($ws->startOfDay());
                $label = ['from' => $this->day($dates[0], $zone), 'to' => $this->day($dates[6], $zone)];
                $ids = $wItems->pluck('id')->all();
                $this->weekMax($ctx, $add, $rules, $weekly[$ws->toDateString()]['sum'], $ids, $dates, $label);
                $this->weekRest($ctx, $add, $rules, $items, $ws, $we, $ids, $dates, $label);
                $this->weekDays($ctx, $add, $rules, $wItems, $dates, $label, $zone);
                $this->rolling($ctx, $add, $rules, $weekly, $ws, $dates, $label);
            }
        }

        // ── consecutive worked days (across weeks) ──
        $this->consecutive($ctx, $add, $items, $fromD, $toD, $zone, $at);

        // a provision of the convention that is not applied as such, a rule to review : never « compliant »
        foreach ($ctx->rules as $rs) {
            foreach (['work', 'org', 'limits'] as $family) {
                foreach ($rs[$family] as $key => $r) {
                    foreach ($r['chain'] ?? [] as $layer) {
                        if (($layer['layer'] ?? null) === 'convention' && ! empty($layer['discarded'])) {
                            $this->unverifiable($ctx, "convention:$key", __('planning_compliance.convention_discarded', [
                                'rule' => __("planning_compliance.rules.$key"), 'reason' => __('planning_compliance.discarded.'.$layer['discarded']),
                                'value' => $this->provisionValue($key, $layer['value'] ?? null), 'population' => $this->populationLabel($layer['population'] ?? null),
                            ]), ['rule' => $key, 'reason' => $layer['discarded'], 'reference' => $layer['reference'] ?? null, 'population' => $this->population($layer['population'] ?? null),
                                'value' => $layer['value'] ?? null, 'applied' => false], 'validation');
                        }
                    }
                }
            }
        }
        if ($ctx->toReview) {
            $this->unverifiable($ctx, 'to_review', __('planning_compliance.to_review', ['rules' => implode(', ', array_map(fn ($k) => __("planning_compliance.rules.$k"), array_keys($ctx->toReview)))]),
                ['rules' => array_keys($ctx->toReview)], 'validation');
        }

        $status = $ctx->unverifiable ? 'unverified' : 'compliant';
        foreach ($ctx->findings as $f) {
            if ($f['in_batch'] && self::RANK[$f['severity']] > self::RANK[$status]) {
                $status = $f['severity'];
            }
        }
        foreach (array_keys($ctx->roadCrewDowngraded) as $check) { // M-D.1 : not a certain violation for road crew
            if (($ctx->checks[$check] ?? null) === 'violation' && ! collect($ctx->findings)->contains(fn ($f) => $f['check'] === $check && ($f['rule']['applicability'] ?? null) === null)) {
                $ctx->checks[$check] = 'not_verifiable';
            }
        }
        usort($ctx->findings, fn ($a, $b) => [self::RANK[$b['severity']], $a['dates'][0] ?? ''] <=> [self::RANK[$a['severity']], $b['dates'][0] ?? '']);

        return [
            'employee_id' => $employee->id, 'name' => trim($employee->first_name.' '.$employee->last_name), 'zone' => $zone,
            // C2.3 — how this person's time is tracked (shown on the planning row) ; the planning stays the same for all
            'tracking' => \App\Modules\Workforce\Time\Policies\TimePolicyResolver::at($employee, $fromD->toDateString())['tracking'] ?? 'clock',
            'work_model' => $first['work_model'], 'status' => $status === self::INFO ? ($ctx->unverifiable ? 'unverified' : 'compliant') : $status,
            'findings' => $ctx->findings, 'unverifiable' => array_values($ctx->unverifiable), 'checks' => $ctx->checks,
            // C2.2.1 — what was really checked and passed (against values whose validation status is said), never a certificate
            'verified' => array_keys(array_filter($ctx->checks, fn ($c) => $c === 'pass')),
            'validated_only' => $ctx->toReview === [] && ! collect($ctx->unverifiable)->contains(fn ($u) => $u['cause'] === 'validation'),
            'calendar_missing' => array_values($ctx->calendar),
        ];
    }

    /** Rules of the employee AS THE CONTRACT STANDS at that date (C2), cached per date. */
    private function rulesAt(\stdClass $ctx, Company $company, Employee $employee, CarbonImmutable $d): array
    {
        $key = $d->toDateString();
        if (! isset($ctx->rules[$key])) {
            $contract = DatedContract::at($employee, $key) ?? $employee->currentContract;
            $at = Carbon::parse($key.' 12:00:00');
            $ctx->rules[$key] = [
                'contract' => $contract,
                'work_model' => $contract?->work_model_key,
                'forfait' => in_array($contract?->work_model_key, self::FORFAIT, true),
                // C2.3.1 — a days package the contract declares but the Market does not establish (eligibility unverifiable)
                'days_unverifiable' => (\App\Modules\Workforce\Time\Policies\TimePolicyResolver::daysEligibility($contract?->work_model_key,
                    \App\Modules\Workforce\Time\Policies\TimePolicyResolver::marketRules((string) $company->market_key, $key))['status'] ?? null) === 'unverifiable',
                'work' => $this->resolver->resolveWorkTimeRules($company, $at, $contract),
                'org' => $this->resolver->resolveOrganizationRules($company, $at, $contract),
                'limits' => $this->resolver->resolvePlanningLimits($company, $at, $contract),
                // M-D.1 — road crew (declared, or deduced from the function) : the TRM regime is not covered
                'road_crew' => $contract !== null && ((\App\Core\Workforce\Conventions\PopulationInference::for($contract, $company)['staff_group']['value'] ?? null) === 'roulant'),
            ];
        }

        return $ctx->rules[$key];
    }

    /** Planned shifts of the employee (drafts + published + completed ; minus excluded ; plus virtual candidates). */
    private function items(int $companyId, int $employeeId, CarbonImmutable $from, CarbonImmutable $to, array $opts, string $zone): array
    {
        $rows = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->where('status', '!=', Shift::STATUS_CANCELLED)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when(! empty($opts['exclude']), fn ($q) => $q->whereNotIn('id', $opts['exclude']))
            ->when(! empty($opts['resulting']), fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', Shift::STATUS_DRAFT)->orWhereIn('id', $opts['batch'] ?? [])))
            ->get();
        $out = $rows->map(fn (Shift $s) => $this->item($s->id, $s->date->toDateString(), $s->start_at, $s->end_at, $s->timezone ?: $zone,
            (int) ($s->template_snapshot['break_duration_minutes'] ?? 0), $s->status, $s->metadata['rule_derogation']['reason'] ?? null))->all();
        foreach ($opts['virtual'] ?? [] as $v) {
            if ((int) ($v['employee_id'] ?? $employeeId) === $employeeId) {
                $out[] = $this->item(null, (string) $v['date'], $v['start_at'], $v['end_at'], ($v['timezone'] ?? null) ?: $zone, (int) ($v['break_minutes'] ?? 0), 'candidate', $v['derogation_reason'] ?? null);
            }
        }

        return $out;
    }

    private function item(?int $id, string $date, mixed $start, mixed $end, string $tz, int $break, string $status, ?string $derogation): array
    {
        $a = ShiftTime::instant($start, $tz);
        $b = ShiftTime::instant($end, $tz);

        return ['id' => $id, 'date' => substr($date, 0, 10), 'start' => $a, 'end' => $b, 'tz' => $tz, 'status' => $status, 'derogation' => $derogation,
            'work' => max(0, (int) floor(($b->getTimestamp() - $a->getTimestamp()) / 60) - max(0, $break))];
    }

    private function weekMax(\stdClass $ctx, \Closure $add, array $rules, int $sum, array $ids, array $dates, array $label): void
    {
        if ($rules['forfait']) {
            $this->daysEligibility($ctx, $rules);
            $this->unverifiable($ctx, 'regime', __('planning_compliance.regime_hours', ['model' => $rules['work_model']]), [], 'regime');

            return;
        }
        $r = $rules['work']['weekly_hours_max'] ?? null;
        if (! $this->has($ctx, 'weekly_max', $r)) {
            return;
        }
        $max = (int) round($r['value'] * 60);
        if ($sum > $max) {
            $add($this->finding('weekly_max', $this->severity($r), $r, $ids, $dates, $sum, $max,
                __('planning_compliance.weekly_max', $label + ['observed' => $this->hm($sum), 'limit' => $this->hm($max)]),
                __('planning_compliance.weekly_max_action', ['excess' => $this->hm($sum - $max)])));
        }
        $this->pass($ctx, 'weekly_max', $sum <= $max);
    }

    /**
     * Weekly rest : an UNINTERRUPTED rest of at least the Market minimum, of which the part beyond the daily rest falls
     * inside the reference week (both values are the Market's ; without a resolved daily rest, the whole rest must fall
     * inside the week). A rest straddling two weeks counts, so a series crossing a week boundary is not blocked
     * arbitrarily ; a week fully worked is.
     */
    private function weekRest(\stdClass $ctx, \Closure $add, array $rules, array $items, CarbonImmutable $ws, CarbonImmutable $we, array $ids, array $dates, array $label, bool $silent = false): void
    {
        $r = $rules['work']['weekly_rest_min_hours'] ?? null;
        if (($r['value'] ?? null) === null || ! is_numeric($r['value'])) {
            $silent || $this->has($ctx, 'weekly_rest', $r);

            return;
        }
        $silent || $this->review($ctx, 'weekly_rest', $r);
        $min = (int) round($r['value'] * 60);
        $daily = $rules['work']['daily_rest_min_hours']['value'] ?? null;
        $inside = $daily !== null && $daily * 60 < $min ? $min - (int) round($daily * 60) : $min;
        $busy = collect($items)->map(fn ($i) => [$i['start']->getTimestamp(), $i['end']->getTimestamp()])->sortBy(0)->values()->all();
        $gaps = [];
        $cursor = PHP_INT_MIN;
        foreach ($busy as [$a, $b]) {
            if ($a > $cursor) {
                $gaps[] = [$cursor, $a];
            }
            $cursor = max($cursor, $b);
        }
        $gaps[] = [$cursor, PHP_INT_MAX];
        [$wa, $wb] = [$ws->getTimestamp(), $we->getTimestamp()];
        $best = 0;
        $ok = false;
        $shared = null;
        $chosen = [];
        foreach ($gaps as [$a, $b]) {
            $overlap = (int) floor((min($b, $wb) - max($a, $wa)) / 60);
            if ($overlap <= 0) {
                continue;
            }
            $length = ($a === PHP_INT_MIN || $b === PHP_INT_MAX) ? PHP_INT_MAX : (int) floor(($b - $a) / 60);
            $best = max($best, $overlap); // shown : the longest continuous rest INSIDE the week
            if ($length < $min || $overlap < $inside) {
                continue;
            }
            // C2.2.1 — one rest already counted for the previous week, too short to give each week its own full rest :
            // whether it may count twice is a reading the legal reviewer must settle (never presumed either way)
            $usedBefore = isset($ctx->restUsed[$a]) && $ctx->restUsed[$a][0] !== $wa;
            if ($usedBefore && $length !== PHP_INT_MAX && $length < 2 * $min) {
                $shared ??= [$a, $b, $length, $ctx->restUsed[$a][1]];

                continue;
            }
            $ok = true;
            $chosen[] = [$a, $b];
        }
        // the rest the week counts : preferably one that does not run into the next week (it stays free for it)
        if ($chosen !== []) {
            $pick = collect($chosen)->first(fn ($g) => $g[1] <= $wb) ?? $chosen[0];
            $ctx->restUsed[$pick[0]] ??= [$wa, ! $silent];
        }
        if ($silent) { // a neighbouring week : only a rest it shares with a week of the range is reported
            if (! $ok && $shared !== null && $shared[3]) {
                $this->unverifiable($ctx, 'interpretation:weekly_rest:'.$ws->toDateString(), __('planning_compliance.weekly_rest_shared', $label + ['length' => $this->hm($shared[2]), 'limit' => $this->hm($min)]),
                    ['check' => 'weekly_rest', 'week' => $ws->toDateString(), 'question' => 'shared_rest'], 'interpretation', true);
                $ctx->checks['weekly_rest'] = ($ctx->checks['weekly_rest'] ?? null) === 'violation' ? 'violation' : 'not_verifiable';
            }

            return;
        }
        if (! $ok && $shared !== null) {
            $this->unverifiable($ctx, 'interpretation:weekly_rest:'.$ws->toDateString(), __('planning_compliance.weekly_rest_shared', $label + ['length' => $this->hm($shared[2]), 'limit' => $this->hm($min)]),
                ['check' => 'weekly_rest', 'week' => $ws->toDateString(), 'question' => 'shared_rest'], 'interpretation', true);
            $ctx->checks['weekly_rest'] = ($ctx->checks['weekly_rest'] ?? null) === 'violation' ? 'violation' : 'not_verifiable';

            return;
        }
        if (! $ok) {
            $add($this->finding('weekly_rest', $this->severity($r), $r, $ids, $dates, $best, $min,
                __('planning_compliance.weekly_rest', $label + ['observed' => $this->hm($best), 'limit' => $this->hm($min)]),
                __('planning_compliance.weekly_rest_action', ['limit' => $this->hm($min)])));
        }
        if (($ctx->checks['weekly_rest'] ?? null) !== 'not_verifiable' || ! $ok) {
            $this->pass($ctx, 'weekly_rest', $ok);
        }
    }

    /** Worked days in the reference week : the legal limit when published ; the company's rest days as an additional condition. */
    private function weekDays(\stdClass $ctx, \Closure $add, array $rules, $wItems, array $dates, array $label, string $zone): void
    {
        $worked = $wItems->pluck('date')->unique()->values()->all();
        $n = count($worked);
        $r = $rules['limits']['work_days_week_max'] ?? null;
        if ($this->has($ctx, 'work_days_week', $r)) {
            $max = (int) $r['value'];
            // C2.2.1 — a worked day is the planned day of a shift ; a night shift also touches the next calendar day.
            // Counted both ways : over the limit only when the night's second day is counted ⇒ a reading to settle.
            $touched = $wItems->flatMap(fn ($i) => $this->calendarDays($i, $zone))->filter(fn ($d) => in_array($d, $dates, true))->unique()->count();
            if ($n > $max) {
                $add($this->finding('work_days_week', $this->severity($r), $r, $wItems->pluck('id')->all(), $dates, $n, $max,
                    __('planning_compliance.work_days_week', $label + ['observed' => $n, 'limit' => $max]), __('planning_compliance.free_days_week_action', ['count' => $n - $max])));
                $this->pass($ctx, 'work_days_week', false);
            } elseif ($touched > $max) {
                $this->unverifiable($ctx, 'interpretation:work_days_week:'.$dates[0], __('planning_compliance.work_days_night', $label + ['observed' => $n, 'touched' => $touched, 'limit' => $max]),
                    ['check' => 'work_days_week', 'week' => $dates[0], 'question' => 'night_second_day'], 'interpretation', true);
                $ctx->checks['work_days_week'] = ($ctx->checks['work_days_week'] ?? null) === 'violation' ? 'violation' : 'not_verifiable';
            } else {
                $this->pass($ctx, 'work_days_week', true);
            }
        }
        $rest = $rules['org']['weekly_rest_days'] ?? null;
        if (($rest['value'] ?? null) === null) {
            return;
        }
        $restDays = (int) $rest['value'];
        $free = array_values(array_diff($dates, $worked));
        $problem = null;
        $action = __('planning_compliance.free_days_week_action', ['count' => max(1, $restDays - count($free))]);
        if (count($free) < $restDays) {
            $problem = __('planning_compliance.company_rest_days', $label + ['observed' => count($free), 'limit' => $restDays]);
        } elseif (! empty($rules['org']['consecutive_rest_days']['value']) && $restDays >= 2 && ! $this->hasRun($free, $restDays)) {
            $problem = __('planning_compliance.company_rest_consecutive', $label + ['limit' => $restDays]);
            $action = __('planning_compliance.company_rest_consecutive_action');
        }
        if ($problem !== null) {
            $add($this->companyFinding('company_rest_days', $rules, $rest, $wItems->all(), $dates, count($free), $restDays, $problem, $action));
        }
    }

    /** Rolling average weekly hours over N reference weeks — only when a value AND a period are configured. */
    private function rolling(\stdClass $ctx, \Closure $add, array $rules, array $weekly, CarbonImmutable $ws, array $dates, array $label): void
    {
        $r = $rules['limits']['weekly_hours_avg_max'] ?? null;
        $weeks = (int) ($rules['limits']['weekly_hours_avg_weeks']['value'] ?? 0);
        if (($r['value'] ?? null) === null || $weeks < 2) {
            return; // not configured : no rolling limit applies (not reported as compliant either — nothing is said)
        }
        $this->review($ctx, 'weekly_hours_avg', $r);
        $sum = 0;
        $ids = [];
        for ($k = 0; $k < $weeks; $k++) {
            $w = $weekly[$ws->subWeeks($k)->toDateString()] ?? ['sum' => 0, 'ids' => []];
            $sum += $w['sum'];
            $ids = [...$ids, ...$w['ids']];
        }
        $avg = (int) round($sum / $weeks);
        $max = (int) round($r['value'] * 60);
        if ($avg > $max) {
            $add($this->finding('weekly_hours_avg', $this->severity($r), $r, $ids, $dates, $avg, $max,
                __('planning_compliance.weekly_hours_avg', $label + ['weeks' => $weeks, 'observed' => $this->hm($avg), 'limit' => $this->hm($max)]),
                __('planning_compliance.weekly_hours_avg_action', ['weeks' => $weeks])));
        }
        $this->pass($ctx, 'weekly_hours_avg', $avg <= $max);
    }

    /** Series of consecutive worked days, across reference weeks : legal limit when published, company limit with its behaviour. */
    private function consecutive(\stdClass $ctx, \Closure $add, array $items, CarbonImmutable $fromD, CarbonImmutable $toD, string $zone, \Closure $at): void
    {
        $byDate = collect($items)->groupBy('date')->sortKeys();
        $runs = [];
        $run = [];
        foreach ($byDate->keys() as $date) {
            if ($run && CarbonImmutable::parse(end($run))->addDay()->toDateString() !== $date) {
                $runs[] = $run;
                $run = [];
            }
            $run[] = $date;
        }
        if ($run) {
            $runs[] = $run;
        }
        foreach ($runs as $run) {
            if (end($run) < $fromD->toDateString() || $run[0] > $toD->toDateString()) {
                continue;
            }
            $len = count($run);
            $rules = $at(CarbonImmutable::parse(end($run), $zone));
            $runItems = collect($run)->flatMap(fn ($d) => $byDate[$d])->all();
            $ids = array_column($runItems, 'id');
            $label = ['from' => $this->day($run[0], $zone), 'to' => $this->day(end($run), $zone), 'observed' => $len];
            $legal = $rules['limits']['consecutive_work_days_max'] ?? null;
            if ($this->has($ctx, 'consecutive_legal', $legal)) {
                $max = (int) $legal['value'];
                if ($len > $max) {
                    $add($this->finding('consecutive_legal', $this->severity($legal), $legal, $ids, $run, $len, $max,
                        __('planning_compliance.consecutive', $label + ['limit' => $max]), __('planning_compliance.free_days_action', ['count' => 1])));
                }
                $this->pass($ctx, 'consecutive_legal', $len <= $max);
            }
            $company = $rules['org']['max_consecutive_work_days'] ?? null;
            if (($company['value'] ?? null) !== null && $len > (int) $company['value']) {
                $add($this->companyFinding('company_consecutive', $rules, $company, $runItems, $run, $len, (int) $company['value'],
                    __('planning_compliance.company_consecutive', $label + ['limit' => (int) $company['value']]), __('planning_compliance.free_days_action', ['count' => 1])));
            }
        }
    }

    // ── helpers ──

    /** C2.2.1 — the value of a provision not applied, as the reader knows it (hours shown as hours). */
    private function provisionValue(string $key, mixed $value): string
    {
        $amount = is_array($value) ? ($value['amount'] ?? null) : $value;
        if (! is_numeric($amount)) {
            return '—';
        }

        return str_contains($key, 'hours') ? $this->hm((int) round($amount * 60)) : (string) $amount;
    }

    /** C2.2.1 — the population a provision targets, in plain words (« personnel_roulant »), or « tous ». */
    private function populationLabel(?array $p): string
    {
        $sel = $this->population($p)['population'] ?? null;

        return $sel ? implode(' · ', array_map(fn ($v) => implode(', ', (array) $v), array_values($sel))) : __('planning_compliance.everyone');
    }

    /** @return list<string> the local calendar days a shift touches (end excluded : a shift ending at midnight stays on its day) */
    private function calendarDays(array $i, string $zone): array
    {
        $out = [];
        $d = $i['start']->setTimezone($zone)->startOfDay();
        $end = $i['end']->setTimezone($zone)->subSecond();
        for (; $d->lte($end); $d = $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /** A rule usable for a check : a value, else reported « not verifiable » (never presumed). Records its review status. */
    /**
     * ADR-928 — warnings only (derogations exist : agreement, prefectoral or mayoral decision, continuous activity) :
     *  - a night worker (contract clause declared / confirmed) planned beyond the validated daily maximum of night workers ;
     *  - a shift on a Sunday when Sunday is the validated weekly rest day ;
     *  - a shift on 1 May, the validated public holiday off.
     * Read with the person's population, territory and date ; a rule not validated says nothing.
     */
    private function legalDayChecks(\stdClass $ctx, \Closure $add, $items, Company $company, $contract, string $zone): void
    {
        $read = fn (string $key, string $date) => \App\Modules\Workforce\Counting\CountingRules::read($company, $contract, $date, $key);
        $rule = fn (array $r, string $label) => ['label' => $label, 'value' => $r['value'], 'source' => $r['layer'] === 'convention' ? 'convention' : 'market_law', 'reference' => $r['reference'],
            'review_status' => $r['status'], 'population' => null, 'origin' => __('planning_compliance.origin.'.($r['layer'] === 'convention' ? 'convention' : 'market_law')), 'derogation' => null];
        $nightWorker = (\App\Core\Workforce\Conventions\ConventionPopulation::profile($contract, $company)['night_work'] ?? null) === 'contractual';
        foreach ($items->groupBy('date') as $date => $day) {
            $d = CarbonImmutable::parse($date, $zone);
            if ($nightWorker && ($r = $read('night_daily_hours_max', $date))['usable']) {
                $limit = (int) round(((float) $r['value']['amount']) * 60);
                $sum = (int) $day->sum('work');
                if ($sum > $limit) {
                    $add(['check' => 'night_daily_max', 'severity' => self::WARNING, 'kind' => 'rule', 'dates' => [$date], 'observed' => $sum, 'limit' => $limit, 'shift_ids' => $day->pluck('id')->all(),
                        'rule' => $rule($r, __('planning_compliance.checks.night_daily_max')), 'message' => __('planning_compliance.night_daily_max', ['day' => $this->day($date, $zone), 'observed' => $this->hm($sum), 'limit' => $this->hm($limit)]),
                        'action' => __('planning_compliance.night_daily_max_action')]);
                }
            }
            if ($d->dayOfWeek === 0 && ($r = $read('sunday_rest', $date))['usable'] && ($r['value']['day'] ?? null) === 'sunday') {
                $add(['check' => 'sunday_work', 'severity' => self::WARNING, 'kind' => 'rule', 'dates' => [$date], 'observed' => (int) $day->sum('work'), 'limit' => 0, 'shift_ids' => $day->pluck('id')->all(),
                    'rule' => $rule($r, __('planning_compliance.checks.sunday_work')), 'message' => __('planning_compliance.sunday_work', ['day' => $this->day($date, $zone)]), 'action' => __('planning_compliance.sunday_work_action')]);
            }
            if (substr($date, 5) === '05-01' && ($r = $read('holiday_may_first_off', $date))['usable']) {
                $add(['check' => 'may_first', 'severity' => self::WARNING, 'kind' => 'rule', 'dates' => [$date], 'observed' => (int) $day->sum('work'), 'limit' => 0, 'shift_ids' => $day->pluck('id')->all(),
                    'rule' => $rule($r, __('planning_compliance.checks.may_first')), 'message' => __('planning_compliance.may_first', ['day' => $this->day($date, $zone)]), 'action' => __('planning_compliance.may_first_action')]);
            }
        }
    }

    private function has(\stdClass $ctx, string $check, ?array $r): bool
    {
        if (($r['value'] ?? null) === null || ! is_numeric($r['value'])) {
            $this->unverifiable($ctx, "missing:$check", __('planning_compliance.rule_missing', ['rule' => __("planning_compliance.checks.$check")]),
                ['check' => $check], 'rule', in_array($check, self::CRITICAL, true));
            $ctx->checks[$check] ??= 'not_verifiable';

            return false;
        }
        $this->review($ctx, $check, $r);

        return true;
    }

    private function review(\stdClass $ctx, string $check, array $r): void
    {
        if ($r['source'] === 'market_law' && ($r['review_status'] ?? null) !== 'validated') {
            $ctx->toReview[$check] = true;
        }
    }

    /** violation wins ; « not verifiable » for one week is not erased by a pass of another week */
    private function pass(\stdClass $ctx, string $check, bool $ok): void
    {
        $was = $ctx->checks[$check] ?? 'pass';
        $ctx->checks[$check] = (! $ok || $was === 'violation') ? 'violation' : ($was === 'not_verifiable' ? 'not_verifiable' : 'pass');
    }

    /**
     * C2.3.1 — whether the hourly maxima apply to a declared days package depends on its eligibility, which only the
     * Market establishes : when it does not, it is a missing ESSENTIAL referential (critical, cause `rule`) — the
     * publication is refused, no checkbox lifts it, the Platform completes the Market data.
     */
    private function daysEligibility(\stdClass $ctx, array $rules): void
    {
        if ($rules['days_unverifiable'] ?? false) {
            $this->unverifiable($ctx, 'days_eligibility', __('planning_compliance.days_eligibility', ['model' => $rules['work_model']]), [], 'rule', true);
        }
    }

    private function unverifiable(\stdClass $ctx, string $key, string $message, array $detail = [], string $cause = 'rule', bool $critical = false): void
    {
        $ctx->unverifiable[$key] ??= ['key' => $key, 'message' => $message, 'cause' => $cause, 'critical' => $critical] + ($detail ? ['detail' => $detail] : []);
    }

    /** Imperative unless the dated Market version says the company configures it (C1 articulation). */
    private function severity(array $r): string
    {
        return ($r['articulation']['mode'] ?? null) === ArticulationMode::COMPANY_CONFIG ? self::WARNING : self::BLOCKING;
    }

    private function finding(string $check, string $severity, array $r, array $ids, array $dates, int $observed, int $limit, string $message, string $action): array
    {
        $conv = collect($r['chain'] ?? [])->first(fn ($l) => ($l['layer'] ?? null) === 'convention' && empty($l['discarded']));

        return [
            'check' => $check, 'severity' => $severity, 'kind' => 'rule', 'message' => $message, 'action' => $action,
            'dates' => array_values($dates), 'observed' => $observed, 'limit' => $limit, 'shift_ids' => array_values(array_unique($ids, SORT_REGULAR)),
            'rule' => [
                'label' => __("planning_compliance.checks.$check"), 'value' => $r['value'], 'source' => $r['source'],
                'reference' => $r['reference'] ?? null, 'review_status' => $r['source'] === 'convention' ? 'validated' : ($r['review_status'] ?? null),
                'population' => $r['source'] === 'convention' ? $this->population($conv['population'] ?? null) : null,
                'origin' => __('planning_compliance.origin.'.$r['source']),
                'derogation' => $severity === self::BLOCKING ? __('planning_compliance.no_derogation') : null,
            ],
        ];
    }

    /** A company constraint (additional condition) : its behaviour decides ; « approve » is satisfied by a recorded reason. */
    private function companyFinding(string $check, array $rules, array $r, array $items, array $dates, int $observed, int $limit, string $message, string $action): array
    {
        $behaviour = $rules['org']['consecutive_days_behavior']['value'] ?? 'warn';
        $reason = collect($items)->pluck('derogation')->filter()->first();
        $severity = match ($behaviour) { 'block' => self::BLOCKING, 'approve' => $reason ? self::INFO : self::APPROVAL, 'inform' => self::INFO, default => self::WARNING };
        $f = $this->finding($check, $severity, $r, array_column($items, 'id'), $dates, $observed, $limit, $message, $action);
        $f['kind'] = 'company';
        $f['rule']['behaviour'] = $behaviour;
        $f['rule']['derogation'] = $reason ? __('planning_compliance.company_reason', ['reason' => $reason]) : null;

        return $f;
    }

    /** C2.1 — the variant retained for the person : its population, annex and where the convention comes from. */
    private function population(?array $p): ?array
    {
        $sel = collect($p['candidates'] ?? [])->firstWhere('selected', true);

        return $sel ? ['population' => $sel['population'], 'annex' => $sel['annex'] ?? null, 'convention_origin' => $p['convention']['origin'] ?? null] : null;
    }

    private function hasRun(array $dates, int $len): bool
    {
        sort($dates);
        $run = 1;
        for ($k = 1; $k < count($dates); $k++) {
            $run = CarbonImmutable::parse($dates[$k - 1])->addDay()->toDateString() === $dates[$k] ? $run + 1 : 1;
            if ($run >= $len) {
                return true;
            }
        }

        return $len <= 1 && $dates !== [];
    }

    /** @return array{day: int, time: string}|null the Market's reference week (data) ; null = not verifiable */
    private function referencePeriod(Company $company, CarbonImmutable $at, ?EmploymentContract $contract): ?array
    {
        $rule = $company->market_key ? MarketRuleSet::applicable($company->market_key, WorkforceRuleResolver::DOMAIN, 'weekly_reference_period',
            Carbon::parse($at->toDateString()), $this->resolver->subdivisionFor($company, $contract)) : null;
        $day = self::DAYS[$rule?->value['start_day'] ?? ''] ?? null;

        return $day === null ? null : ['day' => $day, 'time' => (string) ($rule->value['start_time'] ?? '00:00'), 'review_status' => $rule->effectiveReviewStatus()];
    }

    private function weekStart(CarbonImmutable $d, array $ref): CarbonImmutable
    {
        $s = $d->setTimeFromTimeString($ref['time']);
        while ($s->dayOfWeek !== $ref['day']) {
            $s = $s->subDay();
        }

        return $s->gt($d) ? $s->subWeek() : $s;
    }

    private function when(CarbonImmutable $instant, string $tz): string
    {
        return $instant->setTimezone($tz)->locale(app()->getLocale())->isoFormat('dddd D MMM HH:mm');
    }

    private function day(string $date, string $tz): string
    {
        return CarbonImmutable::parse($date, $tz)->locale(app()->getLocale())->isoFormat('dddd D MMM');
    }

    private function hm(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m ? sprintf('%d h %02d', $h, $m) : "$h h";
    }
}
