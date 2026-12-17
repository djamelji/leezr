<?php

namespace App\Modules\Workforce\Counting;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimesheetLine;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use Carbon\CarbonImmutable;

/**
 * C4 (ADR-908 Lot 5) — the UNIVERSAL counting of a period, deterministic and explained (no sector, no country) :
 *  - the reference week comes from the Market (`weekly_reference_period`) ; a week cut by the period or by a regime
 *    change is said (« unverifiable »), never prorated by guess (D06 is a legal decision) ;
 *  - strategy by the CONTRACT regime at the week (C2) : hourly full time → period threshold (`weekly_hours_legal`) and
 *    `overtime_scale` ; part time → contractual hours, `complementary_hours_scale`, beyond the threshold = overtime ;
 *    hours package → the contractual volume (Lot 4) ; days package → days only, never hours ;
 *  - night / Sunday / public-holiday minutes are MEASURED (timesheet), valued only by a validated premium rule ;
 *  - every figure carries its status (computed | unverifiable | not_applicable) and its origin (rule, layer, review).
 * The input is the timesheet (lines) ; regularisations are reported apart (C3.1, counted once by the payroll).
 */
final class TimeCountingEngine
{
    public function forPeriod(Employee $employee, string $from, string $to): array
    {
        $company = Company::withoutGlobalScopes()->where('id', $employee->company_id)->first();
        $lines = TimesheetLine::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('date', [$from, $to])->orderBy('date')->get()->unique(fn ($l) => $l->date->toDateString())->keyBy(fn ($l) => $l->date->toDateString());
        $contract = DatedContract::at($employee, $to);
        $refRule = CountingRules::read($company, $contract, $to, 'weekly_reference_period');
        $startDay = $refRule['usable'] ? strtolower((string) ($refRule['value']['start_day'] ?? 'monday')) : 'monday';
        $dayIdx = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7][$startDay] ?? 1;
        $reasons = $refRule['usable'] ? [] : ['reference_week_'.$refRule['status']];

        $weeks = [];
        $cursor = CarbonImmutable::parse($from);
        while ($cursor->dayOfWeekIso !== $dayIdx) {
            $cursor = $cursor->subDay();
        }
        for (; $cursor->toDateString() <= $to; $cursor = $cursor->addWeek()) {
            $weeks[] = $this->week($employee, $company, $cursor, $cursor->addDays(6), $from, $to, $lines);
        }

        $sum = fn (string $k) => array_sum(array_map(fn ($w) => (int) ($w[$k] ?? 0), $weeks));
        $byRate = function (string $k) use ($weeks) {
            $out = [];
            foreach ($weeks as $w) {
                foreach (($w[$k]['tranches'] ?? []) as $t) {
                    $key = $t['rate_bps'] === null ? 'unrated' : (string) $t['rate_bps'];
                    $out[$key] = ($out[$key] ?? 0) + $t['minutes'];
                }
            }

            return $out;
        };
        $measured = fn (string $m) => (int) $lines->sum(fn ($l) => (int) ($l->metadata[$m] ?? 0));
        // ADR-925 — a premium has three honest outcomes : `computed` (a validated rate, possibly 0 % on ordinary days with
        // dated exceptions — e.g. 1st of May), `none` (a validated rule says NO premium applies, and no applicable
        // convention may say otherwise), `unverifiable` (rate unknown : no validated rule, or the law says none while an
        // applicable convention may provide one). Never a rate assumed, never the contract's single rate.
        $premium = function (string $key, int $minutes, string $measure) use ($company, $contract, $to, $lines) {
            if ($minutes <= 0) {
                return ['minutes' => 0, 'rate_bps' => null, 'status' => 'not_applicable', 'origin' => null];
            }
            $r = CountingRules::read($company, $contract, $to, $key);
            if (! $r['usable']) {
                return ['minutes' => $minutes, 'rate_bps' => null, 'status' => 'unverifiable', 'origin' => self::origin($key, $r)];
            }
            $v = (array) $r['value'];
            // ADR-927 — a conventional counterpart is valued only when Leezr can apply it as written : paid (never a rest
            // or a choice turned into pay), on the same window as the measured night, without a continuity condition the
            // aggregated minutes cannot prove. Otherwise : to decide, with the precise reason.
            // ADR-928 — a counterpart in REST is a right to rest, not an amount : computed (minutes due), never paid, never blocking
            if (($v['form'] ?? 'pay') === 'rest' && ! isset($v['min_continuous_minutes']) && ! (isset($v['window']) && $measure === 'night_minutes' && $this->nightWindowDiffers($company, $contract, $to, (array) $v['window']))) {
                return ['minutes' => $minutes, 'rate_bps' => (int) ($v['rate_bps'] ?? 0), 'status' => 'rest_due', 'rest_minutes' => (int) round($minutes * ((int) ($v['rate_bps'] ?? 0)) / 10000), 'origin' => self::origin($key, $r)];
            }
            $reason = match (true) {
                in_array($v['form'] ?? 'pay', ['rest', 'pay_or_rest'], true) => 'counterpart_form_'.$v['form'],
                isset($v['min_continuous_minutes']) => 'continuity_unverifiable',
                isset($v['window']) && $measure === 'night_minutes' && $this->nightWindowDiffers($company, $contract, $to, (array) $v['window']) => 'premium_window_differs',
                default => null,
            };
            if ($reason !== null) {
                return ['minutes' => $minutes, 'rate_bps' => null, 'status' => 'unverifiable', 'reason' => $reason, 'origin' => self::origin($key, $r)];
            }
            $byDate = collect((array) ($v['exceptions'] ?? []))->filter(fn ($e) => isset($e['date'], $e['rate_bps']))->keyBy('date');
            $parts = [];
            foreach ($lines as $date => $l) {
                $m = (int) ($l->metadata[$measure] ?? 0);
                if ($m > 0) {
                    $rate = (int) ($byDate[substr((string) $date, 5)]['rate_bps'] ?? ($v['rate_bps'] ?? 0));
                    $parts[$rate] = ($parts[$rate] ?? 0) + $m;
                }
            }
            krsort($parts);
            $tranches = collect($parts)->map(fn ($m, $rate) => ['rate_bps' => (int) $rate, 'minutes' => $m])->values()->all();
            $none = ($v['applicable'] ?? true) === false && collect($tranches)->every(fn ($t) => $t['rate_bps'] === 0);
            $ordinary = ($v['applicable'] ?? true) === false && collect($tranches)->contains(fn ($t) => $t['rate_bps'] === (int) ($v['rate_bps'] ?? 0));
            // with an applicable convention, minutes the law leaves without premium (ordinary days) are unknown ; the dated
            // legal exceptions (1 May) stay computed as the legal minimum
            if ($ordinary && $r['layer'] === 'market' && (\App\Core\Workforce\Conventions\ApplicableConvention::resolve($company, $contract)['id'] ?? null)) {
                // the law gives no premium, but the applicable convention may : unknown until its provision is validated
                return ['minutes' => $minutes, 'rate_bps' => null, 'status' => 'unverifiable', 'reason' => 'convention_provision_unknown', 'origin' => self::origin($key, $r)];
            }

            return ['minutes' => $minutes, 'rate_bps' => count($tranches) === 1 ? $tranches[0]['rate_bps'] : null, 'tranches' => $tranches,
                'status' => $none ? 'none' : 'computed', 'origin' => self::origin($key, $r)];
        };
        $statuses = array_column($weeks, 'status');
        $status = in_array('unverifiable', $statuses, true) || $reasons ? (in_array('computed', $statuses, true) ? 'partial' : 'unverifiable') : (in_array('computed', $statuses, true) ? 'computed' : 'not_applicable');

        return [
            'employee_id' => $employee->id, 'from' => $from, 'to' => $to, 'regime' => $contract?->work_model_key, 'status' => $status,
            'reasons' => array_values(array_unique(array_merge($reasons, ...array_map(fn ($w) => $w['reasons'], $weeks)))),
            'origins' => ['weekly_reference_period' => self::origin('weekly_reference_period', $refRule)],
            'totals' => [
                'worked_minutes' => $sum('worked_minutes'), 'normal_minutes' => $sum('normal_minutes'),
                'overtime_minutes' => $sum('overtime_minutes'), 'overtime_by_rate' => $byRate('overtime'),
                'complementary_minutes' => $sum('complementary_minutes'), 'complementary_by_rate' => $byRate('complementary'),
                'contractual_minutes' => $sum('contractual_minutes'),
                'worked_days' => round((float) $lines->sum(fn ($l) => (float) ($l->day_fraction ?? 0)), 2),
                'night' => $premium('night_work_premium', $measured('night_minutes'), 'night_minutes'),
                'sunday' => $premium('sunday_work_premium', $measured('sunday_minutes'), 'sunday_minutes'),
                'holiday' => $premium('holiday_work_premium', $measured('holiday_minutes'), 'holiday_minutes'),
            ],
            'weeks' => $weeks,
        ];
    }

    private function week(Employee $e, Company $company, CarbonImmutable $ws, CarbonImmutable $we, string $from, string $to, $lines): array
    {
        $in = [];
        for ($d = $ws; $d->lte($we); $d = $d->addDay()) {
            $in[$d->toDateString()] = $lines->get($d->toDateString());
        }
        $worked = (int) collect($in)->filter()->sum(fn ($l) => (int) $l->worked_minutes);
        $contract = DatedContract::at($e, $ws->max(CarbonImmutable::parse($from))->toDateString());
        $model = $contract?->work_model_key;
        $base = ['from' => $ws->toDateString(), 'to' => $we->toDateString(), 'regime' => $model, 'worked_minutes' => $worked, 'normal_minutes' => 0,
            'overtime_minutes' => 0, 'complementary_minutes' => 0, 'contractual_minutes' => 0, 'overtime' => null, 'complementary' => null, 'reasons' => [], 'origins' => []];
        if ($ws->toDateString() < $from || $we->toDateString() > $to) {
            return ['status' => 'unverifiable', 'reasons' => ['week_cut_by_period']] + $base;
        }
        if (DatedContract::regimeChanges($e, $ws->toDateString(), $we->toDateString()) !== []) {
            return ['status' => 'unverifiable', 'reasons' => ['regime_changed_in_week']] + $base; // D06 : a legal decision, never prorated here
        }
        if ($model === 'forfait_jours') {
            return ['status' => 'not_applicable', 'reasons' => ['days_package']] + $base; // days only, never hours
        }
        if ($model === 'forfait_heures') {
            return ['status' => 'unverifiable', 'reasons' => ['hours_package_overrun_to_qualify']] + $base; // Lot 4 counter, qualification C4 rule
        }
        $legal = CountingRules::read($company, $contract, $we->toDateString(), 'weekly_hours_legal');
        $threshold = CountingRules::hours($legal);
        $contractual = (int) round(((float) ($contract?->weekly_hours ?? 0)) * 60);
        $base['contractual_minutes'] = $contractual;
        $base['origins']['weekly_hours_legal'] = self::origin('weekly_hours_legal', $legal);
        if ($threshold === null) {
            // ADR-928 — the threshold is unknown (e.g. an equivalence regime whose job is not known) : the hours beyond the
            // Market's legal duration are kept apart, WITHOUT rate (to decide) — never silently counted as normal hours
            $mr = \App\Core\Markets\MarketRuleSet::applicable((string) $company->market_key, 'workforce', 'weekly_hours_legal', $we->toDateString());
            $market = $mr && $mr->effectiveReviewStatus() === 'validated' ? CountingRules::hours(['usable' => true, 'value' => $mr->value]) : null; // never a value to review
            $beyond = $market !== null ? max(0, $worked - (int) round($market * 60)) : 0;

            return ['status' => 'unverifiable', 'reasons' => ['weekly_hours_legal_'.$legal['status']], 'normal_minutes' => $worked - $beyond, 'overtime_minutes' => $beyond,
                'overtime' => ['minutes' => $beyond, 'tranches' => $beyond > 0 ? [['from' => 0, 'to' => null, 'minutes' => $beyond, 'rate_bps' => null]] : [], 'status' => 'unverifiable']] + $base;
        }
        $thresholdMin = (int) round($threshold * 60);
        // ADR-928 : part time is what the CONTRACT says (a full time under an equivalence regime is not part time)
        $partTime = $contract?->time_basis === 'part_time' || ($contract?->time_basis === null && $contractual > 0 && $contractual < $thresholdMin && ($legal['derived_from'] ?? null) !== 'equivalence');
        $overtime = max(0, $worked - $thresholdMin);
        $out = ['status' => 'computed', 'reasons' => [], 'normal_minutes' => $worked - $overtime, 'overtime_minutes' => $overtime] + $base;
        $scale = CountingRules::read($company, $contract, $we->toDateString(), 'overtime_scale');
        // ADR-928 — the legal scale counts « beyond the legal duration OR the duration considered equivalent » (L3121-36) :
        // under an equivalence regime its tranches start at the equivalent duration (an agreement scale is read as written)
        if (($legal['derived_from'] ?? null) === 'equivalence' && $scale['usable'] && $scale['layer'] === 'market') {
            $base = CountingRules::hours(['usable' => true, 'value' => \App\Core\Markets\MarketRuleSet::applicable($company->market_key, 'workforce', 'weekly_hours_legal', $we->toDateString())?->value]);
            if ($base !== null) {
                $shift = $threshold - $base;
                $scale['value']['tranches'] = array_map(fn ($t) => ['from_hours' => $t['from_hours'] + $shift, 'to_hours' => $t['to_hours'] === null ? null : $t['to_hours'] + $shift] + $t, (array) $scale['value']['tranches']);
            }
        }
        $out['origins']['overtime_scale'] = self::origin('overtime_scale', $scale);
        $out['overtime'] = $this->split($overtime, $scale, fn ($t) => [(int) round(((float) $t['from_hours'] - $threshold) * 60), isset($t['to_hours']) && $t['to_hours'] !== null ? (int) round(((float) $t['to_hours'] - $threshold) * 60) : null]);
        // PAY-FIX-B2 — a FULL-TIME contract above the threshold (e.g. 39 h for 35 h) : the hours between the threshold and the
        // contractual duration are STRUCTURAL overtime. They stay overtime (same scale, same rate) but the contract already
        // schedules them : they are marked so that the payroll does not pay their hours a second time on top of a monthly
        // salary computed on the contractual duration (only their premium is then due).
        $structural = ! $partTime && $contractual > $thresholdMin ? max(0, min($worked, $contractual) - $thresholdMin) : 0;
        $out['structural_minutes'] = $structural;
        if ($structural > 0) {
            $left = $structural;
            $marked = [];
            foreach ($out['overtime']['tranches'] as $t) {
                if ($left > 0) {
                    $take = min($left, $t['minutes']);
                    $marked[] = ['minutes' => $take, 'structural' => true] + $t;
                    if ($t['minutes'] > $take) {
                        $marked[] = ['minutes' => $t['minutes'] - $take, 'from' => $t['from'] + $take] + $t;
                    }
                    $left -= $take;
                } else {
                    $marked[] = $t;
                }
            }
            $out['overtime']['tranches'] = $marked;
        }
        if ($overtime > 0 && $out['overtime']['status'] !== 'computed') {
            $out['status'] = 'unverifiable';
            $out['reasons'][] = 'overtime_scale_'.$scale['status'];
        }
        if ($partTime) {
            $complementary = max(0, min($worked, $thresholdMin) - $contractual);
            $out['complementary_minutes'] = $complementary;
            $out['normal_minutes'] = $worked - $overtime - $complementary;
            $cs = CountingRules::read($company, $contract, $we->toDateString(), 'complementary_hours_scale');
            $out['origins']['complementary_hours_scale'] = self::origin('complementary_hours_scale', $cs);
            $out['complementary'] = $this->split($complementary, $cs, fn ($t) => [null, (int) round($contractual * ((float) $t['up_to_percent']) / 100)], true);
            if ($complementary > 0 && $out['complementary']['status'] !== 'computed') {
                $out['status'] = 'unverifiable';
                $out['reasons'][] = 'complementary_hours_scale_'.$cs['status'];
            }
        }

        return $out;
    }

    /** split minutes into the tranches of a validated scale ; no scale = one unrated tranche, status unverifiable */
    private function split(int $minutes, array $rule, \Closure $bounds, bool $cumulativeUpTo = false): array
    {
        if ($minutes <= 0) {
            return ['minutes' => 0, 'tranches' => [], 'status' => 'computed'];
        }
        $tranches = $rule['usable'] ? (array) ($rule['value']['tranches'] ?? []) : [];
        if ($tranches === []) {
            return ['minutes' => $minutes, 'tranches' => [['from' => 0, 'to' => null, 'minutes' => $minutes, 'rate_bps' => null]], 'status' => 'unverifiable'];
        }
        $out = [];
        $left = $minutes;
        $prev = 0;
        $pos = 0; // minutes already placed, from the threshold
        foreach ($tranches as $t) {
            [$lo, $hi] = $bounds($t);
            $lo = $cumulativeUpTo ? $prev : max(0, (int) $lo);
            // ADR-925 — a scale starting ABOVE the threshold (e.g. an agreement's tranches from the 40th hour) leaves the
            // hours in between WITHOUT a rate : they are said (unrated, to decide), never valued at the first tranche's rate
            if (! $cumulativeUpTo && $lo > $pos) {
                $gap = min($left, $lo - $pos);
                $out[] = ['from' => $pos, 'to' => $lo, 'minutes' => $gap, 'rate_bps' => null];
                $left -= $gap;
                $pos += $gap;
            }
            $start = $cumulativeUpTo ? $lo : max($lo, $pos);
            $size = $hi === null ? $left : max(0, min($left, $hi - $start));
            if ($size > 0 && $left > 0) {
                $out[] = ['from' => $start, 'to' => $hi, 'minutes' => $size, 'rate_bps' => (int) ($t['rate_bps'] ?? 0)];
                $left -= $size;
                $pos = $start + $size;
            }
            $prev = $hi ?? $prev;
            if ($left <= 0) {
                break;
            }
        }
        if ($left > 0) {
            $out[] = ['from' => $prev, 'to' => null, 'minutes' => $left, 'rate_bps' => null]; // beyond the published scale
        }

        return ['minutes' => $minutes, 'tranches' => $out, 'status' => ($left > 0 || collect($out)->contains(fn ($t) => $t['rate_bps'] === null)) ? 'unverifiable' : 'computed'];
    }

    /** ADR-927 — the measured night window (the one the timesheet used) vs the premium's own window */
    private function nightWindowDiffers(Company $company, $contract, string $date, array $window): bool
    {
        $w = app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->resolveWorkTimeRules($company, \Illuminate\Support\Carbon::parse($date), $contract);

        return ($w['night_work_start']['value'] ?? null) !== ($window['start'] ?? null) || ($w['night_work_end']['value'] ?? null) !== ($window['end'] ?? null);
    }

    public static function origin(string $key, array $r): array
    {
        return ['rule' => $key, 'layer' => $r['layer'], 'status' => $r['status'], 'reference' => $r['reference'], 'effective_from' => $r['effective_from']];
    }
}
