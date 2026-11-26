<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Collection;

/**
 * ADR-910 R0 (GA-01) — WHO a payroll period must cover and where each person stands. A period is complete only when
 * every expected person is either prepared without a blocking anomaly, or excluded by a named decision with a reason
 * (or by status : an independent invoices services, never a salary line). A free note never replaces that decision.
 *
 *  - expected   : employees whose employment overlaps the period (hire / termination dates ; active, on leave, or
 *                 leaving during the period) ;
 *  - calculated : a line without blocking anomaly ;
 *  - blocked    : a line with a blocking anomaly (decide where it lives : presence, absence file, contract…) ;
 *  - excluded   : a recorded exclusion decision (reason, author, date) or the independent status ;
 *  - missing    : nothing prepared (no locked time over the period, no pay plan, counting unknown…), with the reason
 *                 and what to do.
 * Re-checked by the server at each transition (validation, export) : the population is recomputed from the data.
 */
final class PayrollPopulation
{
    public const EXCLUSION_REASONS = ['left_before_period', 'unpaid_suspension', 'paid_elsewhere', 'no_activity', 'other'];

    /** Line anomalies that block a validation (beyond `error` severity) — decided where they live, never by a note. */
    public const BLOCKING_LINE_TYPES = ['presence_to_qualify', 'absence_authorization_undecided', 'time_missing_to_qualify'];

    /** @return Collection<int, Employee> */
    public static function expected(PayrollRun $run): Collection
    {
        $start = $run->period_start->toDateString();
        $end = $run->period_end->toDateString();

        return Employee::withoutGlobalScopes()->where('company_id', $run->company_id)
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $end))
            ->where(fn ($q) => $q->whereIn('status', [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED])
                ->orWhere(fn ($w) => $w->whereNotNull('termination_date')->whereDate('termination_date', '>=', $start)))
            ->where(fn ($q) => $q->whereNull('termination_date')->orWhereDate('termination_date', '>=', $start))
            ->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** @return array<int, array{reason: string, note: string, by: int, at: string}> */
    public static function exclusions(PayrollRun $run): array
    {
        return (array) (($run->metadata ?? [])['exclusions'] ?? []);
    }

    public static function lineBlocking(array $anomalies): array
    {
        return array_values(array_filter($anomalies, fn ($a) => ($a['severity'] ?? null) === 'error' || in_array($a['type'] ?? null, self::BLOCKING_LINE_TYPES, true)));
    }

    /**
     * @return array{counts: array<string, int>, people: list<array>, complete: bool}
     */
    public static function summary(PayrollRun $run): array
    {
        $lines = $run->lines()->get(['id', 'employee_id', 'anomalies'])->keyBy('employee_id');
        $runAnomalies = collect($run->anomalies ?? [])->groupBy('employee_id');
        $excl = self::exclusions($run);
        $people = [];
        foreach (self::expected($run) as $e) {
            $row = ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name), 'reasons' => []];
            $line = $lines->get($e->id);
            $own = $runAnomalies->get($e->id, collect());
            if ($line) {
                $blocking = self::lineBlocking((array) $line->anomalies);
                $row['state'] = $blocking ? 'blocked' : 'calculated';
                $row['line_id'] = $line->id;
                $row['reasons'] = array_map(fn ($a) => ['type' => $a['type'] ?? null, 'message' => $a['message'] ?? null], $blocking);
            } elseif (isset($excl[$e->id])) {
                $row['state'] = 'excluded';
                $row['exclusion'] = $excl[$e->id];
            } elseif ($own->contains(fn ($a) => ($a['type'] ?? null) === 'not_salaried')) {
                $row['state'] = 'excluded';
                $row['exclusion'] = ['reason' => 'not_salaried', 'note' => __('payroll_population.not_salaried'), 'by' => null, 'at' => null];
            } else {
                $row['state'] = 'missing';
                $row['reasons'] = $own->map(fn ($a) => array_intersect_key($a, array_flip(['type', 'message', 'uncovered', 'pending', 'work_model'])))->values()->all()
                    ?: [['type' => 'not_prepared', 'message' => __('payroll_population.not_prepared')]];
            }
            $people[] = $row;
        }
        $counts = ['expected' => count($people)];
        foreach (['calculated', 'blocked', 'excluded', 'missing'] as $s) {
            $counts[$s] = count(array_filter($people, fn ($p) => $p['state'] === $s));
        }
        $counts['prepared'] = $counts['calculated'] + $counts['blocked'];

        return ['counts' => $counts, 'people' => $people, 'complete' => $counts['expected'] > 0 && $counts['blocked'] === 0 && $counts['missing'] === 0];
    }

    /** Throws with the exact counts and what to do when the period is not complete (validation, export). */
    public static function assertComplete(PayrollRun $run, string $transition): void
    {
        $s = self::summary($run);
        if ($s['complete']) {
            return;
        }
        $c = $s['counts'];
        if ($c['expected'] === 0) {
            throw new \DomainException(__('payroll_population.nobody'));
        }
        $names = fn (string $state) => collect($s['people'])->where('state', $state)->pluck('name')->take(5)->implode(', ');
        throw new \DomainException(__('payroll_population.incomplete', [
            'transition' => __('payroll_population.transitions.'.$transition),
            'expected' => $c['expected'], 'calculated' => $c['calculated'], 'excluded' => $c['excluded'],
            'missing' => $c['missing'], 'blocked' => $c['blocked'],
            'detail' => trim(($c['missing'] ? __('payroll_population.missing_list', ['names' => $names('missing')]).' ' : '').($c['blocked'] ? __('payroll_population.blocked_list', ['names' => $names('blocked')]) : '')),
        ]));
    }
}
