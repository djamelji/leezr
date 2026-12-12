<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryBreak;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Exports\TimeExportService;
use Illuminate\Support\Facades\DB;

/** P1a — workforce data of the historical archive : employees, contracts, time (M7 exports reused, one file per year). */
final class WorkforceExtract implements DataExtractProvider
{
    private const EMPLOYEE_COLUMNS = ['employee_number', 'last_name', 'first_name', 'email', 'phone', 'status', 'hire_date', 'termination_date', 'department', 'job_role'];

    private const CONTRACT_COLUMNS = ['employee_number', 'contract_type', 'start_date', 'end_date', 'weekly_hours', 'status', 'is_current', 'contract_id'];

    public function datasets(): array
    {
        return [
            new DatasetDefinition(key: 'workforce:employees', scope: 'company', order: 30, format: 'csv', paths: ['workforce/employees.csv'], columns: self::EMPLOYEE_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employees', 'workforce_departments', 'workforce_job_roles'],
                // P1c-3 (ADR-966.27) : declared types, checked cell by cell against the archive
                columnTypes: ['employee_number' => 'identifier', 'last_name,first_name,phone,department,job_role' => 'text?', 'email' => 'email?',
                    'status' => 'enum:'.implode('|', [Employee::STATUS_ACTIVE, Employee::STATUS_INACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED, Employee::STATUS_TERMINATED]),
                    'hire_date,termination_date' => 'date?'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/employees.csv', 'employees', self::EMPLOYEE_COLUMNS, self::employees($c))),
            new DatasetDefinition(key: 'workforce:contracts', scope: 'company', order: 40, format: 'csv', paths: ['workforce/contracts.csv'], columns: self::CONTRACT_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employment_contracts'], temporal: 'start_date',
                // P1c-3 bis — schema 2 : contract_id appended (last column) : the key amendments and compensation plans refer to
                schemaVersion: 2,
                columnTypes: ['contract_id' => 'integer', 'employee_number' => 'identifier', 'contract_type' => 'code', 'start_date' => 'date', 'end_date' => 'date?', 'weekly_hours' => 'decimal?',
                    'status' => 'enum:'.implode('|', EmploymentContract::STATUSES), 'is_current' => 'boolean'], // P1c-3 (ADR-966.27)
                references: ['employee_number' => 'workforce/employees.csv#employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/contracts.csv', 'contracts', self::CONTRACT_COLUMNS, self::contracts($c))),
            new DatasetDefinition(key: 'workforce:time', scope: 'company', order: 50, format: 'csv',
                paths: ['workforce/time/entries_{year}.csv', 'workforce/time/breaks_{year}.csv', 'workforce/time/daily_{year}.csv', 'workforce/time/planning_{year}.csv', 'workforce/time/leaves_{year}.csv'],
                columns: array_merge(...array_values(TimeExportService::COLUMNS)),
                sensitivity: 'personal', tables: ['workforce_time_entries', 'workforce_time_entry_breaks', 'workforce_timesheet_lines', 'workforce_shifts', 'workforce_leave_requests'],
                temporal: 'date', partition: 'year',
                // P1c-3 (ADR-966.27) — schema 2 : statuses and yes / no are stable CODES (they followed the interface language).
                // Clock times in the company time zone ; a planned shift in its own « timezone » (wall clock, as stored).
                schemaVersion: 2,
                columnTypes: ['date' => 'date', 'employee_number' => 'identifier', 'last_name,first_name,department,site,holiday' => 'text?', 'leave_type' => 'code?',
                    'leaves_{year}.csv#leave_type' => 'text?', 'clock_in' => 'datetime_local', 'clock_out' => 'datetime_local?',
                    'breaks_{year}.csv#start' => 'datetime_local?', 'breaks_{year}.csv#end' => 'datetime_local?', 'planning_{year}.csv#start' => 'datetime_zoned?', 'planning_{year}.csv#end' => 'datetime_zoned?',
                    'timezone' => 'timezone', 'break_minutes,worked_minutes,duration_minutes,planned_minutes,difference_minutes,overtime_identified_minutes' => 'minutes',
                    'sunday_minutes,holiday_minutes,leave_minutes,shift_minutes' => 'minutes', 'night_minutes' => 'minutes?', 'worked_hhmm' => 'duration_hhmm',
                    'entries_{year}.csv#status' => 'enum:'.implode('|', TimeEntry::STATUSES), 'planning_{year}.csv#status' => 'enum:'.implode('|', [Shift::STATUS_DRAFT, Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED, Shift::STATUS_CANCELLED]),
                    'leaves_{year}.csv#status' => 'enum:'.implode('|', LeaveRequest::STATUSES), 'status' => 'code', 'source' => 'code?', 'type' => 'enum:'.implode('|', TimeEntryBreak::TYPES),
                    'rest_day,validated' => 'boolean', 'anomalies' => 'integer',
                    'timesheet_status' => 'enum:'.implode('|', [TimesheetPeriod::STATUS_DRAFT, TimesheetPeriod::STATUS_SUBMITTED, TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_REJECTED, TimesheetPeriod::STATUS_LOCKED]).'?',
                    'from,to' => 'date', 'start_time,end_time' => 'time?', 'days' => 'decimal_comma?', 'hours' => 'decimal_comma?', 'reviewed_at' => 'datetime_local?', 'days_basis' => 'code?'],
                references: ['employee_number' => 'workforce/employees.csv#employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => self::time($c, $sink)),
            ...WorkforceOrganisationExtract::datasets(),
            ...TimeDetailsExtract::datasets(),
            ...TimePositionsExtract::datasets(),
            ...WorkforceHrExtract::datasets(),
            ...ConventionsActsExtract::datasets(),
            ...ActsExitPayExtract::datasets(),
        ];
    }

    private static function employees(Company $company): \Generator
    {
        $rows = DB::table('workforce_employees as e')->leftJoin('workforce_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('workforce_job_roles as j', 'j.id', '=', 'e.job_role_id')
            ->where('e.company_id', $company->id)
            ->select('e.employee_number', 'e.last_name', 'e.first_name', 'e.email', 'e.phone', 'e.status', 'e.hire_date', 'e.termination_date', 'd.name as department', 'j.title as job_role', 'e.id')
            ->orderBy('e.last_name')->cursor();
        foreach ($rows as $r) {
            // P1c-3 (ADR-966.27) : a calendar date, YYYY-MM-DD, whatever the storage returns (the declared type is the contract)
            // P1c-3 bis : the employee KEY (number, or « #id » without one) — the key every other file refers to
            yield ['hire_date' => self::day($r->hire_date), 'termination_date' => self::day($r->termination_date), 'employee_number' => EmployeeKey::of($r->employee_number, $r->id)] + (array) $r;
        }
    }

    private static function day(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : substr((string) $v, 0, 10);
    }

    private static function contracts(Company $company): \Generator
    {
        $rows = DB::table('workforce_employment_contracts as c')->join('workforce_employees as e', 'e.id', '=', 'c.employee_id')
            ->where('c.company_id', $company->id)
            ->select('e.employee_number', 'c.contract_type', 'c.start_date', 'c.end_date', 'c.weekly_hours', 'c.status', 'c.is_current', 'c.id as contract_id', 'e.id as eid')
            ->orderBy('c.start_date')->orderBy('c.id')->cursor();
        foreach ($rows as $r) {
            yield ['is_current' => $r->is_current ? 'yes' : 'no', 'employee_number' => EmployeeKey::of($r->employee_number, $r->eid)] + (array) $r;
        }
    }

    /** M7 exports reused, whole history, one file per dataset and year (same columns as the period export). */
    private static function time(Company $company, ExtractSink $sink): void
    {
        $bounds = [
            'entries' => ['workforce_time_entries', 'date'], 'daily' => ['workforce_timesheet_lines', 'date'],
            'planning' => ['workforce_shifts', 'date'], 'leaves' => ['workforce_leave_requests', 'date_from'],
        ];
        foreach (['entries', 'breaks', 'daily', 'planning', 'leaves'] as $dataset) {
            [$table, $col] = $bounds[$dataset === 'breaks' ? 'entries' : $dataset];
            $min = DB::table($table)->where('company_id', $company->id)->min($col);
            $max = DB::table($table)->where('company_id', $company->id)->max($dataset === 'leaves' ? 'date_to' : $col);
            if (! $min) {
                continue;
            }
            for ($year = (int) substr($min, 0, 4); $year <= (int) substr($max, 0, 4); $year++) {
                $service = new TimeExportService($company, ['from' => "$year-01-01", 'to' => "$year-12-31"], [], codes: true); // whole company, stable codes (P1c-3)
                $out = fopen('php://temp', 'w+');
                $rows = $service->writeCsv($out, $dataset, array_map(fn ($c) => __("workforceExport.columns.$c"), TimeExportService::COLUMNS[$dataset]));
                rewind($out);
                $sink->content("workforce/time/{$dataset}_{$year}.csv", stream_get_contents($out), ['format' => 'csv', 'rows' => $rows,
                    'period' => ['from' => "$year-01-01", 'to' => "$year-12-31"], 'description' => __("companyExport.files.time_$dataset")], TimeExportService::COLUMNS[$dataset]);
                fclose($out);
            }
        }
    }
}
