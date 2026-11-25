<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimeRegularization;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C3.1 (ADR-907, I6) — corrections made AFTER validation reach payroll preparation as DISTINCT ADJUSTMENTS :
 *  - the locked timesheet of the corrected day is never touched, the run's computed totals are never changed ;
 *  - a regularisation is attached to ONE later, still open payroll period (draft or computed) — never to the period it
 *    corrects, never to two periods (no double counting) — or dismissed with a reason ; reopening is possible while
 *    the period is still open ;
 *  - no amount is computed (the valuation of the minutes belongs to C4 / C6) ; every decision is audited.
 */
final class RegularizationPayrollService
{
    public const OPEN_RUN = [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED];

    public function list(int $companyId, ?string $status = null): array
    {
        $rows = TimeRegularization::withoutGlobalScopes()->where('company_id', $companyId)->when($status, fn ($q) => $q->where('status', $status))
            ->orderByRaw("status = 'to_process' desc")->orderByDesc('id')->limit(200)->get();
        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $rows->pluck('employee_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $users = User::query()->whereIn('id', $rows->pluck('created_by')->merge($rows->pluck('processed_by'))->filter()->unique())->get(['id', 'name', 'first_name', 'last_name'])->keyBy('id');
        $runs = PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)->orderByDesc('period_start')->limit(24)->get(['id', 'period_start', 'period_end', 'status']);
        $periods = TimesheetPeriod::withoutGlobalScopes()->whereIn('id', $rows->pluck('timesheet_period_id')->filter())->get(['id', 'period_start', 'period_end', 'status'])->keyBy('id');

        return ['regularizations' => $rows->map(fn ($r) => $this->present($r, $employees, $users, $runs, $periods))->values(),
            'counts' => TimeRegularization::withoutGlobalScopes()->where('company_id', $companyId)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')];
    }

    /** The adjustments attached to one payroll period (shown apart from its computed lines). */
    public function forRun(int $companyId, int $runId): array
    {
        $rows = TimeRegularization::withoutGlobalScopes()->where('company_id', $companyId)->where('payroll_run_id', $runId)->where('status', TimeRegularization::INCLUDED)->orderBy('local_date')->get();
        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $rows->pluck('employee_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return $rows->map(fn ($r) => ['id' => $r->id, 'employee' => trim(($employees[$r->employee_id]->first_name ?? '').' '.($employees[$r->employee_id]->last_name ?? '')),
            'date' => $r->local_date->toDateString(), 'kind' => $r->kind, 'minutes' => $r->minutes, 'reason' => $r->reason, 'booked_on' => $r->booked_on?->toDateString()])->values()->all();
    }

    public function include(User $actor, int $companyId, int $id, int $runId, ?string $note): TimeRegularization
    {
        return DB::transaction(function () use ($actor, $companyId, $id, $runId, $note) {
            $r = $this->locked($companyId, $id);
            if ($r->status !== TimeRegularization::TO_PROCESS) {
                throw ValidationException::withMessages(['status' => __('payroll_regularization.already_processed')]);
            }
            $run = PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($runId);
            if (! in_array($run->status, self::OPEN_RUN, true)) {
                throw ValidationException::withMessages(['payroll_run_id' => __('payroll_regularization.run_closed')]);
            }
            if ($run->period_start->toDateString() <= $r->local_date->toDateString()) {
                throw ValidationException::withMessages(['payroll_run_id' => __('payroll_regularization.run_not_later')]);
            }
            $r->forceFill(['status' => TimeRegularization::INCLUDED, 'payroll_run_id' => $run->id, 'processed_by' => $actor->id, 'processed_at' => now(), 'processing_note' => $note])->save();
            $this->audit($r, 'workforce.regularization_included', ['payroll_run_id' => $run->id, 'period' => $run->period_start->toDateString().'…'.$run->period_end->toDateString(), 'note' => $note]);

            return $r;
        });
    }

    public function dismiss(User $actor, int $companyId, int $id, string $note): TimeRegularization
    {
        return DB::transaction(function () use ($actor, $companyId, $id, $note) {
            $r = $this->locked($companyId, $id);
            if ($r->status !== TimeRegularization::TO_PROCESS) {
                throw ValidationException::withMessages(['status' => __('payroll_regularization.already_processed')]);
            }
            $r->forceFill(['status' => TimeRegularization::DISMISSED, 'processed_by' => $actor->id, 'processed_at' => now(), 'processing_note' => $note])->save();
            $this->audit($r, 'workforce.regularization_dismissed', ['note' => $note]);

            return $r;
        });
    }

    /** Back to « to process » while the period it was attached to is still open. */
    public function reopen(User $actor, int $companyId, int $id, string $note): TimeRegularization
    {
        return DB::transaction(function () use ($actor, $companyId, $id, $note) {
            $r = $this->locked($companyId, $id);
            $run = $r->payroll_run_id ? PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($r->payroll_run_id)->first() : null; // tenant-bounded
            if ($r->status === TimeRegularization::TO_PROCESS || ($run && ! in_array($run->status, self::OPEN_RUN, true))) {
                throw ValidationException::withMessages(['status' => __('payroll_regularization.cannot_reopen')]);
            }
            $before = ['status' => $r->status, 'payroll_run_id' => $r->payroll_run_id];
            $r->forceFill(['status' => TimeRegularization::TO_PROCESS, 'payroll_run_id' => null, 'processed_by' => $actor->id, 'processed_at' => now(), 'processing_note' => $note])->save();
            $this->audit($r, 'workforce.regularization_reopened', ['before' => $before, 'note' => $note]);

            return $r;
        });
    }

    private function locked(int $companyId, int $id): TimeRegularization
    {
        return TimeRegularization::withoutGlobalScopes()->where('company_id', $companyId)->lockForUpdate()->findOrFail($id);
    }

    private function audit(TimeRegularization $r, string $action, array $after): void
    {
        app(AuditLogger::class)->logCompany((int) $r->company_id, $action, 'time_regularization', (string) $r->id,
            ['diffAfter' => $after + ['employee_id' => $r->employee_id, 'date' => $r->local_date->toDateString(), 'minutes' => $r->minutes]]);
    }

    private function present(TimeRegularization $r, $employees, $users, $runs, $periods): array
    {
        $e = $employees[$r->employee_id] ?? null;
        $p = $r->timesheet_period_id ? ($periods[$r->timesheet_period_id] ?? null) : null;
        $run = $r->payroll_run_id ? $runs->firstWhere('id', $r->payroll_run_id) : null;
        $eligible = $r->status === TimeRegularization::TO_PROCESS
            ? $runs->filter(fn ($x) => in_array($x->status, self::OPEN_RUN, true) && $x->period_start->toDateString() > $r->local_date->toDateString())
                ->map(fn ($x) => ['id' => $x->id, 'period_start' => $x->period_start->toDateString(), 'period_end' => $x->period_end->toDateString(), 'status' => $x->status])->values()
            : [];

        return ['id' => $r->id, 'employee' => ['id' => $r->employee_id, 'name' => $e ? trim($e->first_name.' '.$e->last_name) : null],
            'date' => $r->local_date->toDateString(), 'kind' => $r->kind, 'minutes' => $r->minutes,
            'from' => $r->from_at?->setTimezone($r->timezone ?: 'UTC')->format('H:i'), 'to' => $r->to_at?->setTimezone($r->timezone ?: 'UTC')->format('H:i'),
            'reason' => $r->reason, 'booked_on' => $r->booked_on?->toDateString(), 'author' => isset($users[$r->created_by]) ? $users[$r->created_by]->display_name : null,
            'corrected_period' => $p ? ['id' => $p->id, 'period_start' => $p->period_start->toDateString(), 'period_end' => $p->period_end->toDateString(), 'status' => $p->status] : null,
            'status' => $r->status, 'payroll_run' => $run ? ['id' => $run->id, 'period_start' => $run->period_start->toDateString(), 'period_end' => $run->period_end->toDateString(), 'status' => $run->status] : null,
            'processed_by' => $r->processed_by && isset($users[$r->processed_by]) ? $users[$r->processed_by]->display_name : null, 'processed_at' => $r->processed_at?->toIso8601String(), 'processing_note' => $r->processing_note,
            'eligible_runs' => $eligible];
    }
}
