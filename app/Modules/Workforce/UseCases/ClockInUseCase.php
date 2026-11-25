<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;

class ClockInUseCase
{
    public function execute(Employee $employee, string $source = 'manual'): TimeEntry
    {
        if (! in_array($source, TimeEntry::SOURCES, true)) {
            throw new \DomainException("Invalid source '{$source}'. Allowed: " . implode(', ', TimeEntry::SOURCES));
        }

        // ADR-896 — a new period of the day : serialised per person, never while another one is open or overlapping
        return \Illuminate\Support\Facades\DB::transaction(function () use ($employee, $source) {
        \App\Modules\Workforce\Time\TimeEntryOverlapGuard::lockPerson($employee);

        // Guard: no active time entry
        $active = TimeEntry::where('employee_id', $employee->id)
            ->active()
            ->first();

        if ($active) {
            throw new \DomainException(__('time.already_clocked_in'));
        }

        $now = now();
        \App\Modules\Workforce\Time\TimeEntryOverlapGuard::assertFree((int) $employee->company_id, (int) $employee->id, $now, null);

        $entry = TimeEntry::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'date' => \App\Core\Workforce\ShiftTime::localDate($now, \App\Core\Workforce\ShiftTime::employeeZone((int) $employee->company_id, (int) $employee->id)), // ADR-893 ; C3 : the employee's zone (place → establishment → Market) local day
            'clock_in' => $now,
            'status' => TimeEntry::STATUS_WORKING,
            'source' => $source,
        ]);

        app(AuditLogger::class)->logCompany(
            companyId: $employee->company_id,
            action: 'time_entry.clock_in',
            targetType: 'time_entry',
            targetId: (string) $entry->id,
            options: [
                'metadata' => [
                    'category' => 'workforce.time',
                    'source' => $source,
                    'description' => "Clock in for {$employee->full_name}",
                ],
            ],
        );

        return $entry;
        });
    }
}
