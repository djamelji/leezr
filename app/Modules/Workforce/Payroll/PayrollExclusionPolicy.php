<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\Carbon;

/**
 * ADR-910 R1.1 — an exclusion from a payroll period is a SITUATION the server can demonstrate, never a written
 * justification alone. Each exclusion is re-evaluated from the current data at every reading, validation and export :
 *
 *  - unpaid_suspension     : VERIFIED — approved unpaid absences cover every day the person is employed in the period
 *                            (the evidence is the list of absences) ;
 *  - other_payroll_circuit : DECLARED — a verifiable reference (agreement, secondment, other entity's payroll) AND the
 *                            approval of ANOTHER person entitled to validate payroll (four eyes, whatever the count) ;
 *                            refused when Leezr itself records this person's time for the period (contradiction) ;
 *  - independent           : by STATUS (an independent invoices services, never a salary line) — automatic, not an
 *                            operator decision (R6 decides the coherence of the status).
 *
 * Never an exclusion : out of the employment period (fix the dates on the file — the person then leaves the expected
 * population by herself), incomplete data, time or absences still to qualify, no timesheet available : those stay
 * MISSING or BLOCKED with the action to take. Former free-text exclusions (no evidence) are no longer valid.
 */
final class PayrollExclusionPolicy
{
    public const VERIFIED = ['unpaid_suspension'];

    public const DECLARED = ['other_payroll_circuit'];

    /** @return list<string> */
    public static function reasons(): array
    {
        return array_merge(self::VERIFIED, self::DECLARED);
    }

    /**
     * Where an exclusion stands now.
     *
     * @return array{status: 'valid'|'pending_approval'|'invalid', evidence: array, problem: ?string}
     */
    public static function evaluate(PayrollRun $run, Employee $e, array $x): array
    {
        $reason = $x['reason'] ?? null;
        if ($reason === 'unpaid_suspension') {
            $cover = self::unpaidCover($run, $e);

            return $cover['complete']
                ? ['status' => 'valid', 'evidence' => ['leave_request_ids' => $cover['ids']], 'problem' => null]
                : ['status' => 'invalid', 'evidence' => ['leave_request_ids' => $cover['ids'], 'uncovered_days' => $cover['uncovered']],
                    'problem' => __('payroll_population.exclusion.unpaid_not_covered', ['days' => $cover['uncovered']])];
        }
        if ($reason === 'other_payroll_circuit') {
            if (trim((string) ($x['reference'] ?? '')) === '') {
                return ['status' => 'invalid', 'evidence' => [], 'problem' => __('payroll_population.exclusion.reference_required')];
            }
            if ($activity = self::recordedActivity($run, $e)) {
                return ['status' => 'invalid', 'evidence' => $activity, 'problem' => __('payroll_population.exclusion.time_recorded')];
            }

            return empty($x['approved_by'])
                ? ['status' => 'pending_approval', 'evidence' => ['reference' => $x['reference']], 'problem' => __('payroll_population.exclusion.awaiting_approval')]
                : ['status' => 'valid', 'evidence' => ['reference' => $x['reference'], 'approved_by' => $x['approved_by'], 'approved_at' => $x['approved_at'] ?? null], 'problem' => null];
        }

        return ['status' => 'invalid', 'evidence' => [], 'problem' => __('payroll_population.exclusion.legacy')];
    }

    /** Approved unpaid absences over the days the person is employed in the period. */
    public static function unpaidCover(PayrollRun $run, Employee $e): array
    {
        $from = Carbon::parse(max($run->period_start->toDateString(), $e->hire_date?->toDateString() ?? '0000-01-01'));
        $to = Carbon::parse(min($run->period_end->toDateString(), $e->termination_date?->toDateString() ?? '9999-12-31'));
        $leaves = LeaveRequest::withoutGlobalScopes()->where('company_id', $run->company_id)->where('employee_id', $e->id)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])->whereDate('date_from', '<=', $to->toDateString())->whereDate('date_to', '>=', $from->toDateString())
            ->with('leaveType:id,is_paid')->get()->filter(fn ($l) => $l->leaveType && ! $l->leaveType->is_paid && $l->start_time === null && $l->end_time === null);
        $uncovered = 0;
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $day = $d->toDateString();
            if (! $leaves->contains(fn ($l) => $l->date_from->toDateString() <= $day && $l->date_to->toDateString() >= $day)) {
                $uncovered++;
            }
        }

        return ['complete' => $uncovered === 0 && $from->lte($to), 'ids' => $leaves->pluck('id')->values()->all(), 'uncovered' => $uncovered];
    }

    /** Time Leezr records for the person over the period — contradicts « paid by another circuit ». */
    public static function recordedActivity(PayrollRun $run, Employee $e): array
    {
        $from = $run->period_start->toDateString();
        $to = $run->period_end->toDateString();
        $entries = TimeEntry::withoutGlobalScopes()->where('company_id', $run->company_id)->where('employee_id', $e->id)
            ->whereDate('clock_in', '>=', $from)->whereDate('clock_in', '<=', $to)->count();
        $sheets = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $run->company_id)->where('employee_id', $e->id)
            ->whereDate('period_start', '<=', $to)->whereDate('period_end', '>=', $from)->where('total_worked_minutes', '>', 0)->count();

        return ($entries || $sheets) ? ['time_entries' => $entries, 'timesheets_with_time' => $sheets] : [];
    }
}
