<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Services\ShiftRuleValidator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class UpdateShiftUseCase
{
    public function execute(Shift $shift, array $data, ?string $overstaffingAck = null, ?string $overstaffingReason = null, ?int $actorId = null, ?int $expectedVersion = null): Shift
    {
        // I9: Immutabilité published
        if ($shift->status !== Shift::STATUS_DRAFT) {
            throw new \DomainException(__('workforce_errors.only_draft_shifts_can_be_modified'));
        }

        return DB::transaction(function () use ($shift, $data, $overstaffingAck, $overstaffingReason, $actorId, $expectedVersion) {
            // ADR-868 — optimistic version checked UNDER the row lock: a write from a stale read is refused (409).
            $shift->assertVersion($expectedVersion, $data);
            $startAt = isset($data['start_at']) ? Carbon::parse($data['start_at']) : $shift->start_at;
            $endAt = isset($data['end_at']) ? Carbon::parse($data['end_at']) : $shift->end_at;
            $date = $data['date'] ?? $shift->date->toDateString();
            $employeeId = $data['employee_id'] ?? $shift->employee_id;

            // I6: Cohérence temporelle
            if ($endAt->lte($startAt)) {
                throw new \DomainException(__('workforce_errors.shift_end_at_must_be_after_start'));
            }

            // If employee changed, validate new employee
            if ($employeeId !== $shift->employee_id) {
                $employee = Employee::withoutGlobalScopes()
                    ->where('id', $employeeId)
                    ->where('company_id', $shift->company_id)
                    ->first();

                if (! $employee || $employee->status !== Employee::STATUS_ACTIVE) {
                    throw new \DomainException(__('workforce_errors.employee_must_be_active_to_be_assigned'));
                }

                $contract = $employee->currentContract;
                if (! $contract || $contract->status !== EmploymentContract::STATUS_ACTIVE) {
                    throw new \App\Modules\Workforce\Exceptions\ActiveContractRequired((int) $employee->id); // ADR-950.1
                }
            }

            // I1: Leave check on new date
            $hasLeave = LeaveRequest::withoutGlobalScopes()
                ->where('company_id', $shift->company_id)
                ->where('employee_id', $employeeId)
                ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                ->whereDate('date_from', '<=', $date)
                ->whereDate('date_to', '>=', $date)
                ->exists();

            if ($hasLeave) {
                throw new \DomainException(__('workforce_errors.cannot_assign_shift_employee_has_approved_leave', ['p1' => $date]));
            }

            // I2: Double booking (exclude self)
            $hasOverlap = Shift::withoutGlobalScopes()
                ->where('company_id', $shift->company_id)
                ->where('employee_id', $employeeId)
                ->where('id', '!=', $shift->id)
                ->overlapping($startAt, $endAt)
                ->exists();

            if ($hasOverlap) {
                throw new \DomainException(__('workforce_errors.cannot_assign_shift_employee_already_has_a'));
            }

            // I5: Work location company check
            if (isset($data['work_location_id']) && $data['work_location_id'] !== null) {
                $locationExists = WorkLocation::withoutGlobalScopes()
                    ->where('id', $data['work_location_id'])
                    ->where('company_id', $shift->company_id)
                    ->exists();

                if (! $locationExists) {
                    throw new \DomainException(__('workforce_errors.work_location_does_not_belong_to_this'));
                }
            }

            // LOT F: effective work-time rules, excluding this shift from its own aggregation.
            $contract = Employee::withoutGlobalScopes()->find($employeeId)?->currentContract;
            $breakMinutes = (int) ($shift->template_snapshot['break_duration_minutes'] ?? 0);
            $ruleCheck = app(ShiftRuleValidator::class)->validate(
                companyId: $shift->company_id,
                employeeId: $employeeId,
                contract: $contract,
                startAt: $startAt,
                endAt: $endAt,
                date: $date,
                breakMinutes: $breakMinutes,
                excludeShiftId: $shift->id,
                timezone: $shift->timezone, // C3.1 : the shift's own zone
            );

            // ADR-719 — SUREFFECTIF à la NOUVELLE position (exclut l'ancienne via ignore_shift_id).
            app(\App\Modules\Workforce\Services\OverstaffingGuard::class)->enforce($shift->company_id, [
                'employee_id' => $employeeId, 'date' => $date,
                'start_at' => $startAt->toDateTimeString(), 'end_at' => $endAt->toDateTimeString(),
                'work_location_id' => $data['work_location_id'] ?? $shift->work_location_id,
                'template_snapshot' => $shift->template_snapshot ?? [], 'ignore_shift_id' => $shift->id,
            ], $overstaffingAck, $overstaffingReason, $actorId);

            $before = $shift->only(['employee_id', 'date', 'start_at', 'end_at', 'work_location_id', 'notes']);

            $shift->fill(collect($data)->only([
                'employee_id', 'work_location_id', 'date', 'start_at', 'end_at',
                'timezone', 'notes', 'metadata',
            ])->toArray());

            $shift->metadata = array_merge($shift->metadata ?? [], ['night_work' => $ruleCheck['night_work'], 'rule_warnings' => $ruleCheck['warnings'] ?: null]);

            $shift->save();

            app(AuditLogger::class)->logCompany(
                companyId: $shift->company_id,
                action: 'shift.updated',
                targetType: 'shift',
                targetId: (string) $shift->id,
                options: [
                    'diffBefore' => $before,
                    'diffAfter' => $shift->only(['employee_id', 'date', 'start_at', 'end_at', 'work_location_id', 'notes']),
                    'metadata' => ['category' => 'workforce.planning'],
                ],
            );

            return $shift;
        });
    }
}
