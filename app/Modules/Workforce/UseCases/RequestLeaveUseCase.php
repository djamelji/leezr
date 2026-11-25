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
            $startTime, $endTime, $hoursCountHundredths,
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
