<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RequestLeaveUseCase
{
    /**
     * Create a new leave request with status=pending.
     *
     * Guards:
     *  - Employee must be active
     *  - Employee must have an active current contract
     *  - Leave type must be enabled
     *  - No date overlap with approved/consumed requests for this employee
     *  - Sufficient balance (unless allow_negative policy)
     */
    public function execute(
        Employee $employee,
        int $leaveTypeId,
        string $dateFrom,
        string $dateTo,
        int $daysCountHundredths,
        ?string $reason = null,
        bool $allowNegative = false,
        ?string $startTime = null,
        ?string $endTime = null,
        ?int $hoursCountHundredths = null,
    ): LeaveRequest {
        // Guard: employee must be active
        if ($employee->status !== Employee::STATUS_ACTIVE) {
            throw new \DomainException(__('leave.employee_not_active'));
        }

        // Guard: employee must have an active current contract
        $contract = $employee->currentContract;

        if (! $contract || $contract->status !== EmploymentContract::STATUS_ACTIVE) {
            throw new \DomainException(__('leave.no_active_contract'));
        }

        // Guard: leave type must be enabled
        $leaveType = LeaveType::withoutCompanyScope()
            ->where('company_id', $employee->company_id)
            ->where('id', $leaveTypeId)
            ->first();

        if (! $leaveType || ! $leaveType->enabled) {
            throw new \DomainException(__('leave.type_unavailable'));
        }
        // ADR-910 R6 (GA-19) — a balance-based leave (paid leave acquired monthly) belongs to SALARIED people : never
        // requested for an independent, a contractor, or a status still to confirm (an unavailability stays possible)
        if ($leaveType->accrual_mode === LeaveType::ACCRUAL_MONTHLY && ! $employee->isSalaried()) {
            throw new \DomainException(__('leave.not_salaried', ['status' => __('acts.statuses.'.$employee->workerStatus())]));
        }
        // Finalisation 2 (ADR-908) — the type's policy : never an archived type ; only the durations it allows
        if (\App\Core\System\SchemaGate::ready('absences')) {
            if ($leaveType->archived_at !== null) {
                throw new \DomainException(__('absences.archived'));
            }
            $kind = $startTime !== null ? 'partial' : ($dateFrom !== $dateTo ? 'multi' : 'full');
            $allowed = $leaveType->durations ?: ['full', 'partial', 'multi'];
            if (! in_array($kind, $allowed, true)) {
                throw new \DomainException(__('absences.duration_not_allowed', ['kind' => __('absences.durations.'.$kind)]));
            }
        }

        // ADR-922 — a family-event absence of the convention : the VALIDATED conventional right of the employee's population and
        // seniority, read at the date (never a copy) ; beyond it, or below the required seniority, the request is refused
        // (another type — unpaid leave, paid leave — covers the rest). Unvalidated : no control claimed.
        if (str_starts_with((string) $leaveType->code, 'conv_')) {
            $seniority = $contract->start_date ? (int) \Illuminate\Support\Carbon::parse($contract->start_date)->diffInMonths(\Illuminate\Support\Carbon::parse($dateFrom)) : 0;
            $right = app(\App\Modules\Workforce\Conventions\ConventionalParameters::class)
                ->eventLeave(\App\Core\Models\Company::find($employee->company_id), $contract, substr((string) $leaveType->code, 5), $seniority, $dateFrom);
            if ($right['status'] === 'applicable' && $right['days'] !== null && $daysCountHundredths > $right['days'] * 100) {
                throw new \DomainException($right['days'] === 0
                    ? __('leave.convention_seniority', ['reference' => $right['reference']])
                    : __('leave.above_convention', ['days' => $right['days'], 'reference' => $right['reference']]));
            }
        }

        // Guard: no date overlap with approved/consumed requests
        $overlap = LeaveRequest::withoutCompanyScope()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED, LeaveRequest::STATUS_PENDING])
            ->overlapping($dateFrom, $dateTo)
            ->get()
            // C3 (ADR-907) — two absences WITH HOURS that do not intersect may share a day (several partial absences in
            // one day) ; any absence without hours (whole days) still overlaps by date, as before.
            ->contains(fn (LeaveRequest $other) => ! self::disjointHours($other, $dateFrom, $dateTo, $startTime, $endTime));

        if ($overlap) {
            throw new \DomainException(__('leave.overlap'));
        }

        // Finalisation 2 (ADR-908) — a counter is debited in the TYPE's unit, never a wrong amount : a type counted in days /
        // half days refuses an absence at hours (it was recorded with 0 day : the counter was never debited) ; a type
        // counted in hours / minutes debits exactly the hours of the window.
        // C (ADR-909) — a type EXPLICITLY counted in days / half days never receives an absence at hours, counter or not (15
        // minutes are never turned into a day) ; the interface explains it and proposes a type that accepts hours
        if ($startTime !== null && ! $leaveType->consumesBalance() && in_array($leaveType->counting_unit, ['days', 'half_days'], true) && \App\Core\System\SchemaGate::ready('absences')) {
            throw new \DomainException(__('absences.partial_needs_hours_unit'));
        }
        if ($leaveType->consumesBalance() && \App\Core\System\SchemaGate::ready('absences')) {
            $unit = $leaveType->counting_unit ?: 'days';
            if ($startTime !== null && in_array($unit, ['days', 'half_days'], true)) {
                throw new \DomainException(__('absences.partial_needs_hours_unit'));
            }
            if (in_array($unit, ['hours', 'minutes'], true)) {
                if ($startTime === null) {
                    throw new \DomainException(__('absences.hours_unit_needs_hours'));
                }
                $daysCountHundredths = (int) $hoursCountHundredths; // the amount, in the type's unit (hours)
            }
        }

        // ADR-926 — a paid-leave type with a setup is counted by the SERVER, the legal way (ouvrables / ouvrés over the
        // period up to the return) : the submitted figure is kept for the record, never debited when it differs
        $counting = null;
        if ($startTime === null && \App\Modules\Workforce\Leave\PaidLeaveRules::setup($leaveType) && ($contract = $employee->currentContract)) {
            $legal = app(\App\Modules\Workforce\Services\LeaveDeductionCalculator::class)->suggest($contract, $dateFrom, $dateTo, null, null, $leaveType);
            $counting = ['basis' => $legal['basis']['counting_mode'], 'computed' => $legal['days_count_hundredths'], 'submitted' => $daysCountHundredths,
                'first_day' => $legal['basis']['first_day'], 'return_day' => $legal['basis']['return_day']];
            $daysCountHundredths = $legal['days_count_hundredths'];
        }

        // Guard: sufficient balance (unless allow_negative). P0 présence — ONLY for a type that consumes a counter (accrual
        // monthly / annual / custom). A type without accrual (sick leave, maternity, unpaid…) has no balance to check : it
        // was refused « Available: 0 » for everyone. Paid / approval rules of the type are unchanged.
        if (! $allowNegative && $leaveType->consumesBalance()) {
            $balance = LeaveLedger::computeBalance(
                $employee->company_id,
                $employee->id,
                $leaveTypeId,
            );

            if ($balance['available'] < $daysCountHundredths) {
                throw new \DomainException(__('leave.insufficient_balance', ['available' => self::days($balance['available']), 'requested' => self::days($daysCountHundredths)]));
            }
        }

        return DB::transaction(function () use (
            $employee, $leaveTypeId, $dateFrom, $dateTo, $daysCountHundredths, $reason, $leaveType,
            $startTime, $endTime, $hoursCountHundredths, $counting,
        ) {
            $request = LeaveRequest::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveTypeId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'days_count_hundredths' => $daysCountHundredths,
                'hours_count_hundredths' => $hoursCountHundredths,
                'status' => LeaveRequest::STATUS_PENDING,
                'reason' => $reason,
                'metadata' => $counting ? ['paid_leave_counting' => $counting] : null,
            ]);

            app(AuditLogger::class)->logCompany(
                companyId: $employee->company_id,
                action: 'leave_request.created',
                targetType: 'leave_request',
                targetId: (string) $request->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.leave.request',
                        'employee_id' => $employee->id,
                        'leave_type_id' => $leaveTypeId,
                        'leave_type_code' => $leaveType->code,
                        'date_from' => $dateFrom,
                        'date_to' => $dateTo,
                        'days_count_hundredths' => $daysCountHundredths,
                    ],
                ],
            );

            return $request;
        });
    }

    /** Hundredths of a day → « 2,5 » (French decimal comma, as the forms show it). */
    public static function days(int|float $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, ',', ''), '0'), ',');
    }

    /** Both have hours and their [start, end) windows (on the shared span of days) do not intersect. */
    private static function disjointHours(LeaveRequest $other, string $from, string $to, ?string $start, ?string $end): bool
    {
        if (! $start || ! $end || ! $other->start_time || ! $other->end_time) {
            return false;
        }
        $mine = [\Carbon\CarbonImmutable::parse("$from $start"), \Carbon\CarbonImmutable::parse("$to $end")];
        $theirs = [\Carbon\CarbonImmutable::parse($other->date_from->toDateString().' '.substr((string) $other->start_time, 0, 5)),
            \Carbon\CarbonImmutable::parse($other->date_to->toDateString().' '.substr((string) $other->end_time, 0, 5))];

        return $mine[1] <= $theirs[0] || $theirs[1] <= $mine[0];
    }
}
