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
 *                 leaving during the period ; or holding an ACTIVE contract over it while the hiring is not finalised) ;
 *  - calculated : a line without blocking anomaly ;
 *  - blocked    : a line with a blocking anomaly (decide where it lives : presence, absence file, contract…) ;
 *  - excluded   : an exclusion the server can demonstrate NOW (PayrollExclusionPolicy) or the independent status ;
 *  - pending_exclusion : a declared exclusion awaiting the approval of another person (blocks) ;
 *  - missing    : nothing prepared (no locked time over the period, no pay plan, counting unknown…), with the reason
 *                 and what to do.
 * Re-checked by the server at each transition (validation, export) : the population is recomputed from the data.
 */
final class PayrollPopulation
{
    /** Line anomalies that block a validation (beyond `error` severity) — decided where they live, never by a note. */
    public const BLOCKING_LINE_TYPES = ['presence_to_qualify', 'absence_authorization_undecided', 'time_missing_to_qualify'];

    /** R1.1 — hours that no validated rule values : blocking until an explicit decision on the line (never 0 € silently). */
    public const HOURS_TO_DECIDE = ['overtime_unqualified', 'overtime_carried', 'premium_rate_not_established']; // ADR-925 : unknown premium rate = to decide

    /** @return Collection<int, Employee> */
    public static function expected(PayrollRun $run): Collection
    {
        $start = $run->period_start->toDateString();
        $end = $run->period_end->toDateString();

        return Employee::withoutGlobalScopes()->where('company_id', $run->company_id)
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $end))
            ->where(fn ($q) => $q->whereIn('status', [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED])
                ->orWhere(fn ($w) => $w->whereNotNull('termination_date')->whereDate('termination_date', '>=', $start))
                // ADR-959 — an ACTIVE contract over the period makes the person expected even while the hiring file is not
                // finalised (status still « inactive ») : never silently absent from a payroll
                ->orWhereExists(fn ($c) => $c->selectRaw('1')->from('workforce_employment_contracts as ec')->whereColumn('ec.employee_id', 'workforce_employees.id')
                    ->whereColumn('ec.company_id', 'workforce_employees.company_id')->where('ec.status', \App\Core\Workforce\EmploymentContract::STATUS_ACTIVE)
                    ->whereDate('ec.start_date', '<=', $end)->where(fn ($d) => $d->whereNull('ec.end_date')->orWhereDate('ec.end_date', '>=', $start))))
            ->where(fn ($q) => $q->whereNull('termination_date')->orWhereDate('termination_date', '>=', $start))
            ->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** @return array<int, array{reason: string, note: string, by: int, at: string}> */
    public static function exclusions(PayrollRun $run): array
    {
        return (array) (($run->metadata ?? [])['exclusions'] ?? []);
    }

    /** @return array<int, array{decision: string, minutes: int, note: string, by: int, at: string}> */
    public static function hoursDecisions(PayrollRun $run): array
    {
        return (array) (($run->metadata ?? [])['hours_decisions'] ?? []);
    }

    /** Blocking anomalies of a line ; hours to decide stop blocking once a decision covers exactly their quantity. */
    public static function lineBlocking(array $anomalies, ?array $hoursDecision = null): array
    {
        return array_values(array_filter($anomalies, function ($a) use ($anomalies, $hoursDecision) {
            if (in_array($a['type'] ?? null, self::HOURS_TO_DECIDE, true)) {
                return ! $hoursDecision || (int) $hoursDecision['minutes'] !== self::hoursToDecide($anomalies);
            }

            return ($a['severity'] ?? null) === 'error' || in_array($a['type'] ?? null, self::BLOCKING_LINE_TYPES, true);
        }));
    }

    public static function hoursToDecide(array $anomalies): int
    {
        return (int) collect($anomalies)->whereIn('type', self::HOURS_TO_DECIDE)->sum('minutes');
    }

    /**
     * @return array{counts: array<string, int>, people: list<array>, complete: bool}
     */
    public static function summary(PayrollRun $run, bool $includeCarryDetails = true): array
    {
        $lines = $run->lines()->get(['id', 'employee_id', 'anomalies'])->keyBy('employee_id');
        $runAnomalies = collect($run->anomalies ?? [])->groupBy('employee_id');
        $excl = self::exclusions($run);
        $hours = self::hoursDecisions($run);
        $start = $run->period_start->toDateString();
        $people = [];
        foreach (self::expected($run) as $e) {
            $row = ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name), 'reasons' => []];
            $line = $lines->get($e->id);
            $own = $runAnomalies->get($e->id, collect());
            if ($line) {
                $blocking = self::lineBlocking((array) $line->anomalies, $hours[$e->id] ?? null);
                // ADR-910 R6 — re-checked from the CURRENT status : a salary line computed for a person whose status is
                // now to confirm (or not salaried) is never validated nor exported as it stands — recompute the period
                if (\App\Core\System\SchemaGate::ready('acts') && ! $e->isSalaried()) {
                    $blocking[] = ['type' => $e->workerStatus() === 'to_confirm' ? 'worker_status_to_confirm' : 'not_salaried',
                        'severity' => 'error', 'message' => $e->workerStatus() === 'to_confirm' ? __('acts.status_to_confirm') : __('payroll_population.line_not_salaried')];
                }
                $row['state'] = $blocking ? 'blocked' : 'calculated';
                $row['line_id'] = $line->id;
                $row['reasons'] = array_map(fn ($a) => array_intersect_key($a, array_flip(['type', 'message', 'minutes', 'missing_variables'])), $blocking);
                $toDecide = self::hoursToDecide((array) $line->anomalies);
                if ($toDecide > 0) {
                    // never a definitive amount while hours are not valued : the quantity, why, and the decision taken
                    $decision = $hours[$e->id] ?? null;
                    $changed = $decision && (int) $decision['minutes'] !== $toDecide;
                    $row['hours_not_valued'] = ['minutes' => $toDecide, 'decision' => $changed ? null : $decision];
                    if ($changed) {
                        $row['hours_not_valued']['previous_minutes'] = (int) $decision['minutes'];
                    }
                    $row['amount_status'] = 'incomplete';
                }
            } elseif (isset($excl[$e->id])) {
                $ev = PayrollExclusionPolicy::evaluate($run, $e, $excl[$e->id]);
                $row['exclusion'] = $excl[$e->id] + ['status' => $ev['status'], 'evidence' => $ev['evidence'], 'problem' => $ev['problem']];
                $row['state'] = match ($ev['status']) { 'valid' => 'excluded', 'pending_approval' => 'pending_exclusion', default => 'missing' };
                if ($row['state'] === 'missing') {
                    $row['reasons'] = [['type' => 'exclusion_invalid', 'message' => $ev['problem']]];
                }
            } elseif ($own->contains(fn ($a) => ($a['type'] ?? null) === 'not_salaried')) {
                $row['state'] = 'excluded';
                $row['exclusion'] = ['reason' => 'not_salaried', 'note' => __('payroll_population.not_salaried'), 'by' => null, 'at' => null];
            } else {
                $row['state'] = 'missing';
                $row['reasons'] = $own->map(fn ($a) => array_intersect_key($a, array_flip(['type', 'message', 'uncovered', 'pending', 'work_model', 'minutes_beyond_contract'])))->values()->all()
                    ?: [['type' => 'not_prepared', 'message' => __('payroll_population.not_prepared')]];
                if ($e->status === Employee::STATUS_INACTIVE) { // ADR-959 : contract active, hiring file not finalised
                    array_unshift($row['reasons'], ['type' => 'hiring_not_finalized', 'message' => __('payroll_population.hiring_not_finalized')]);
                }
                // hours an earlier period carried forward stay visible even while the person has no line yet
                if ($includeCarryDetails && ($carried = PayrollCarriedHours::for((int) $run->company_id, (int) $e->id, $start))) {
                    $row['reasons'][] = ['type' => 'overtime_carried', 'minutes' => $carried['minutes'],
                        'message' => __('time_policy.payroll_overtime_carried', ['hours' => round($carried['minutes'] / 60, 2), 'period' => $carried['period']])];
                }
            }
            $people[] = $row;
        }
        $counts = ['expected' => count($people)];
        foreach (['calculated', 'blocked', 'excluded', 'pending_exclusion', 'missing'] as $s) {
            $counts[$s] = count(array_filter($people, fn ($p) => $p['state'] === $s));
        }
        $counts['prepared'] = $counts['calculated'] + $counts['blocked'];
        $counts['amount_incomplete'] = count(array_filter($people, fn ($p) => ($p['amount_status'] ?? null) === 'incomplete'));

        return ['counts' => $counts, 'people' => $people,
            'complete' => $counts['expected'] > 0 && $counts['blocked'] === 0 && $counts['missing'] === 0 && $counts['pending_exclusion'] === 0,
            // what an export would contain — shown BEFORE exporting (who is out, why, on what evidence ; what is not valued)
            'consequences' => ['lines' => $counts['calculated'], 'expected' => $counts['expected'], 'excluded' => $counts['excluded'],
                'hours_not_valued_minutes' => (int) array_sum(array_map(fn ($p) => $p['hours_not_valued']['minutes'] ?? 0, $people))]];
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
            'missing' => $c['missing'] + $c['pending_exclusion'], 'blocked' => $c['blocked'],
            'detail' => trim(($c['missing'] ? __('payroll_population.missing_list', ['names' => $names('missing')]).' ' : '')
                .($c['pending_exclusion'] ? __('payroll_population.pending_exclusion_list', ['names' => $names('pending_exclusion')]).' ' : '')
                .($c['blocked'] ? __('payroll_population.blocked_list', ['names' => $names('blocked')]) : '')),
        ]));
    }
}
