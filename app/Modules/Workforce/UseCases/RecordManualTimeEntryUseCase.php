<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use Carbon\Carbon;

/**
 * ADR-848 (Leezr 4.2 M9) — a completed time entry typed by a manager (date, arrival, departure), totals computed by
 * the entry itself. Moved verbatim from TimeEntryController::store (same fields, same `manual` source).
 */
class RecordManualTimeEntryUseCase
{
    public function execute(int $companyId, Employee $employee, string $date, string $clockIn, string $clockOut, ?\App\Core\Models\User $actor = null, ?string $reason = null): TimeEntry
    {
        // ADR-910 R3 (GA-13) — a manual period of WORK (paid time) : who, why, when, audited ; never for oneself (except
        // the owner, traced) ; never inside an approved / locked timesheet (that is a regularisation)
        if ($actor !== null) {
            if (mb_strlen(trim((string) $reason)) < 5) {
                throw new \DomainException(__('time.manual_reason_required'));
            }
            $company = \App\Core\Models\Company::withoutGlobalScopes()->findOrFail($companyId);
            if ((int) $employee->user_id === (int) $actor->id && ! $actor->isOwnerOf($company)) {
                throw new \DomainException(__('time.manual_not_self'));
            }
        }
        if (\App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employee->id)
            ->whereIn('status', [\App\Core\Workforce\TimesheetPeriod::STATUS_APPROVED, \App\Core\Workforce\TimesheetPeriod::STATUS_LOCKED])
            ->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->exists()) {
            throw new \DomainException(__('time.manual_locked'));
        }
        // ADR-910 R3 (GA-37) — a time typed WITHOUT offset is the wall clock of the person's place (the screen sends
        // « Y-m-d H:i » local) : it was stored as UTC, one / two hours off in France ; an explicit offset stays an instant
        $zone = \App\Core\Workforce\ShiftTime::employeeZone($companyId, (int) $employee->id);
        $clockIn = self::instant($clockIn, $zone);
        $clockOut = self::instant($clockOut, $zone);
        // ADR-896 — a manual period is one more period of the day : never overlapping another one
        if (Carbon::parse($clockIn)->gte(Carbon::parse($clockOut))) {
            throw new \DomainException(__('time.clock_in_before_out'));
        }
        \App\Modules\Workforce\Time\TimeEntryOverlapGuard::assertFree($companyId, (int) $employee->id, Carbon::parse($clockIn), Carbon::parse($clockOut));

        $entry = TimeEntry::create([
            'company_id' => $companyId,
            'employee_id' => $employee->id,
            'date' => $date,
            'clock_in' => Carbon::parse($clockIn)->utc(),
            'clock_out' => Carbon::parse($clockOut)->utc(),
            'status' => TimeEntry::STATUS_COMPLETED,
            'source' => 'manual',
            'metadata' => $actor ? ['recorded_by' => $actor->id, 'reason' => trim((string) $reason), 'recorded_at' => now()->toIso8601String()] : null,
        ]);

        $entry->computeTotals();
        $entry->update([
            'total_worked_minutes' => $entry->total_worked_minutes,
            'total_break_minutes' => $entry->total_break_minutes,
        ]);

        if ($actor) {
            app(\App\Core\Audit\AuditLogger::class)->logCompany(companyId: $companyId, action: 'time_entry.manual_recorded', targetType: 'time_entry', targetId: (string) $entry->id,
                options: ['actorId' => $actor->id, 'metadata' => ['category' => 'workforce.time', 'employee_id' => $employee->id, 'date' => $date,
                    'clock_in' => $entry->clock_in?->toIso8601String(), 'clock_out' => $entry->clock_out?->toIso8601String(), 'reason' => trim((string) $reason)]]);
        }

        return $entry;
    }

    private static function instant(string $v, string $zone): string
    {
        return (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', trim($v)) ? Carbon::parse($v) : Carbon::parse($v, $zone))->utc()->toIso8601String();
    }
}
