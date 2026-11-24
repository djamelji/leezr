<?php

namespace App\Modules\Workforce\Time;

use App\Core\Workforce\Employee;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use Carbon\CarbonInterface;

/**
 * ADR-896 (Lot 5.1) — several work periods a day are allowed, never two at the same time : a period (clock-in →
 * clock-out, an open one running until now and beyond) may not intersect any other period of the same person.
 * Instants are compared (UTC), so a period across midnight or a DST change is measured on real time.
 */
final class TimeEntryOverlapGuard
{
    public static function assertFree(int $companyId, int $employeeId, CarbonInterface $start, ?CarbonInterface $end, ?int $exceptId = null): void
    {
        // compared as UTC instants (a value with an offset would otherwise be bound as its wall-clock text)
        $start = \Carbon\Carbon::instance($start)->utc();
        $end = $end ? \Carbon\Carbon::instance($end)->utc() : null;
        $other = TimeEntry::withoutCompanyScope()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->when($end, fn ($q) => $q->where('clock_in', '<', $end))
            ->where(fn ($q) => $q->whereNull('clock_out')->orWhere('clock_out', '>', $start))
            ->orderBy('clock_in')->first();

        if ($other) {
            $zone = ShiftTime::companyZone($companyId);
            throw new \DomainException(__('time.period_overlaps', [
                'from' => $other->clock_in->copy()->setTimezone($zone)->format('H:i'),
                'to' => $other->clock_out ? $other->clock_out->copy()->setTimezone($zone)->format('H:i') : '…',
                'date' => $other->date?->copy()->locale(app()->getLocale())->isoFormat('LL'),
            ]));
        }
    }

    /** Serialises the person's clock operations (two taps, two devices) : the row lock of the employee. */
    public static function lockPerson(Employee $employee): void
    {
        Employee::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)->where('id', $employee->id) // tenant-bound (ADR-733.2)
            ->lockForUpdate()->value('id');
    }
}
