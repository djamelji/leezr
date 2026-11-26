<?php

namespace App\Modules\Workforce\WorkDay;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeRegularization;
use App\Core\Workforce\WorkDay\Intervals;
use App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C3 (ADR-907) — actions on a canonical day, through the EXISTING engines (absences = the leave engine with its
 * hours, its types and its guards ; presence = the incident engine ; punches = the time engine) :
 *  - declareAbsence : the manager records an announced absence (whole day or from–to) without waiting for an incident ;
 *    never on worked time (I1) ; only types that do not consume a balance (a balance is the employee's own request) ;
 *  - absenceForWindow : the typed absence that qualifies a missing window (late, early departure, not arrived) ;
 *  - regularize : a correction after validation is a dated regularisation, the validated day never changes (I6).
 * Nothing here computes a pay amount or an « unjustified » absence on its own. Every write is audited.
 */
final class WorkDayService
{
    public function __construct(private readonly WorkDayBuilder $days) {}

    public function declareAbsence(User $actor, Employee $employee, string $date, int $leaveTypeId, ?string $from, ?string $to, string $reason, ?string $dateTo = null): LeaveRequest
    {
        // Lot 3 — several FULL days at once (a range never mixes with hours) ; refused if any of these days holds worked time
        if ($dateTo !== null && $dateTo !== $date) {
            if ($from || $to || $dateTo < $date || CarbonImmutable::parse($date)->diffInDays(CarbonImmutable::parse($dateTo)) > 62) {
                throw ValidationException::withMessages(['date_to' => __('workday.errors.bad_range')]);
            }
            for ($d = CarbonImmutable::parse($date); $d->toDateString() <= $dateTo; $d = $d->addDay()) {
                if ($this->days->build((int) $employee->company_id, (int) $employee->id, $d->toDateString())['totals']['worked'] > 0) {
                    throw ValidationException::withMessages(['date_to' => __('workday.errors.range_with_work', ['date' => $d->toDateString()])]);
                }
            }
            $leave = $this->absence($actor, $employee, $date, $leaveTypeId, null, 'UTC', $reason, $dateTo);
            app(AuditLogger::class)->logCompany((int) $employee->company_id, 'workforce.absence_declared', 'leave_request', (string) $leave->id,
                ['diffAfter' => ['employee_id' => $employee->id, 'date' => $date, 'date_to' => $dateTo, 'leave_type_id' => $leaveTypeId, 'reason' => $reason]]);

            return $leave;
        }
        $day = $this->days->build((int) $employee->company_id, (int) $employee->id, $date);
        $window = $from && $to ? $this->window($date, $from, $to, $day['timezone']) : null;
        if ($window && Intervals::intersect([$window], $this->worked($day)) !== []) {
            throw ValidationException::withMessages(['from' => __('workday.errors.absence_on_worked_time')]);
        }
        if (! $window && $day['totals']['worked'] > 0) {
            throw ValidationException::withMessages(['from' => __('workday.errors.full_day_with_work')]);
        }
        $leave = $this->absence($actor, $employee, $date, $leaveTypeId, $window, $day['timezone'], $reason);
        app(AuditLogger::class)->logCompany((int) $employee->company_id, 'workforce.absence_declared', 'leave_request', (string) $leave->id,
            ['diffAfter' => ['employee_id' => $employee->id, 'date' => $date, 'from' => $from, 'to' => $to, 'leave_type_id' => $leaveTypeId, 'reason' => $reason]]);

        return $leave;
    }

    /** The typed absence for the exact missing window of an incident (computed from the canonical day). */
    public function absenceForIncident(User $actor, Employee $employee, int $incidentId, string $date, int $leaveTypeId, string $reason): LeaveRequest
    {
        $day = $this->days->build((int) $employee->company_id, (int) $employee->id, $date);
        $missing = collect($day['segments'])->filter(fn ($s) => $s['kind'] === 'missing' && (int) ($s['incident_id'] ?? 0) === $incidentId)->values();
        if ($missing->isEmpty()) {
            throw ValidationException::withMessages(['qualification' => __('workday.errors.no_missing_window')]);
        }
        $window = [CarbonImmutable::parse($missing->first()['from_at']), CarbonImmutable::parse($missing->last()['to_at'])];

        return $this->absence($actor, $employee, $date, $leaveTypeId, $window, $day['timezone'], $reason);
    }

    public function regularize(User $actor, Employee $employee, string $date, string $kind, string $from, string $to, string $reason): TimeRegularization
    {
        if (! in_array($kind, TimeRegularization::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => __('workday.errors.bad_kind')]);
        }
        $day = $this->days->build((int) $employee->company_id, (int) $employee->id, $date);
        if (! $day['validation']['validated']) {
            throw ValidationException::withMessages(['kind' => __('workday.errors.not_validated')]);
        }
        $w = $this->window($date, $from, $to, $day['timezone']);
        $minutes = Intervals::minutes([$w]);
        $r = TimeRegularization::withoutGlobalScopes()->create(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'local_date' => $date,
            'timesheet_period_id' => $day['validation']['timesheet_period_id'], 'kind' => $kind, 'from_at' => $w[0], 'to_at' => $w[1], 'timezone' => $day['timezone'],
            'minutes' => $kind === 'worked_removed' ? -$minutes : $minutes, 'reason' => $reason, 'booked_on' => now()->toDateString(), 'created_by' => $actor->id]);
        app(AuditLogger::class)->logCompany((int) $employee->company_id, 'workforce.time_regularized', 'time_regularization', (string) $r->id,
            ['diffAfter' => ['employee_id' => $employee->id, 'date' => $date, 'kind' => $kind, 'from' => $from, 'to' => $to, 'minutes' => $r->minutes, 'reason' => $reason]]);

        return $r;
    }

    /** [from, to) instants of a local window ; « to » at or before « from » = the next day (night across midnight). */
    private function window(string $date, string $from, string $to, string $zone): array
    {
        $s = ShiftTime::instant("$date $from:00", $zone);
        $e = ShiftTime::instant(($to <= $from ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date)." $to:00", $zone);

        return [$s, $e];
    }

    private function worked(array $day): array
    {
        return collect($day['segments'])->whereIn('kind', ['worked', 'unplanned'])->map(fn ($s) => [CarbonImmutable::parse($s['from_at']), CarbonImmutable::parse($s['to_at'])])->values()->all();
    }

    private function absence(User $actor, Employee $employee, string $date, int $leaveTypeId, ?array $window, string $zone, string $reason, ?string $dateTo = null): LeaveRequest
    {
        $type = LeaveType::withoutCompanyScope()->where('company_id', $employee->company_id)->find($leaveTypeId)
            ?? throw ValidationException::withMessages(['leave_type_id' => __('presence.errors.leave_type_required')]);
        if ($type->consumesBalance()) {
            throw ValidationException::withMessages(['leave_type_id' => __('presence.errors.leave_type_consumes')]);
        }
        // ADR-910 R2 (GA-31) — never for oneself (except the owner) ; the type's « declarable by » ; approved at once only
        // when the declarer also VALIDATES this type, otherwise it waits for its validator (never auto-approved)
        $company = \App\Core\Models\Company::withoutGlobalScopes()->findOrFail($employee->company_id);
        if ((int) $employee->user_id === (int) $actor->id && ! $actor->isOwnerOf($company)) {
            throw ValidationException::withMessages(['leave_type_id' => __('absences.not_self')]);
        }
        if (\App\Core\System\SchemaGate::ready('absences') && ! \App\Modules\Workforce\Absences\AbsenceDecisionPolicy::canDeclare($actor, $company, $type)) {
            throw ValidationException::withMessages(['leave_type_id' => __('absences.declarer_refused', ['who' => collect($type->declarable_by)->map(fn ($r) => __('absences.actors.'.$r))->implode(' / ')])]);
        }
        $validates = ! \App\Core\System\SchemaGate::ready('absences') || \App\Modules\Workforce\Absences\AbsenceDecisionPolicy::canValidateType($actor, $company, $type);

        return DB::transaction(function () use ($actor, $employee, $date, $type, $window, $zone, $reason, $dateTo, $validates) {
            if ($window) {
                $from = $window[0]->setTimezone($zone);
                $to = $window[1]->setTimezone($zone);
                $minutes = Intervals::minutes([$window]);
                $leave = app(RequestLeaveUseCase::class)->execute(employee: $employee, leaveTypeId: $type->id, dateFrom: $from->toDateString(), dateTo: $to->toDateString(),
                    daysCountHundredths: 0, reason: $reason, startTime: $from->format('H:i'), endTime: $to->format('H:i'), hoursCountHundredths: (int) round($minutes * 100 / 60));
            } else {
                $last = $dateTo ?? $date;
                $leave = app(RequestLeaveUseCase::class)->execute(employee: $employee, leaveTypeId: $type->id, dateFrom: $date, dateTo: $last,
                    daysCountHundredths: (CarbonImmutable::parse($date)->diffInDays(CarbonImmutable::parse($last)) + 1) * 100, reason: $reason);
            }

            $leave->forceFill(['metadata' => array_merge($leave->metadata ?? [], ['absence_state' => 'confirmed', 'declared_by' => $actor->id] + ($validates ? [] : ['pending_validation' => true]))])->save(); // Lot 3

            return $validates ? app(ApproveLeaveRequestUseCase::class)->execute(request: $leave->fresh(), reviewerId: $actor->id, reviewNote: $reason) : $leave->fresh();
        });
    }
}
