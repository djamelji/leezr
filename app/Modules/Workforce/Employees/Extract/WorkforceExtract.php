<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use App\Modules\Workforce\Exports\TimeExportService;
use Illuminate\Support\Facades\DB;

/** P1a — workforce data of the historical archive : employees, contracts, time (M7 exports reused, one file per year). */
final class WorkforceExtract implements DataExtractProvider
{
    private const EMPLOYEE_COLUMNS = ['employee_number', 'last_name', 'first_name', 'email', 'phone', 'status', 'hire_date', 'termination_date', 'department', 'job_role'];

    private const CONTRACT_COLUMNS = ['employee_number', 'contract_type', 'start_date', 'end_date', 'weekly_hours', 'status', 'is_current'];

    public function datasets(): array
    {
        return [
            new DatasetDefinition(key: 'workforce:employees', scope: 'company', order: 30, format: 'csv', paths: ['workforce/employees.csv'], columns: self::EMPLOYEE_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employees', 'workforce_departments', 'workforce_job_roles'],
                // P1c-3 (ADR-966.27) : declared types, checked cell by cell against the archive
                columnTypes: ['employee_number' => 'identifier?', 'last_name' => 'text?', 'first_name' => 'text?', 'email' => 'email?', 'phone' => 'text?',
                    'status' => 'identifier', 'hire_date' => 'date?', 'termination_date' => 'date?', 'department' => 'text?', 'job_role' => 'text?'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/employees.csv', 'employees', self::EMPLOYEE_COLUMNS, self::employees($c))),
            new DatasetDefinition(key: 'workforce:contracts', scope: 'company', order: 40, format: 'csv', paths: ['workforce/contracts.csv'], columns: self::CONTRACT_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employment_contracts'], temporal: 'start_date',
                references: ['employee_number' => 'workforce:employees.employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/contracts.csv', 'contracts', self::CONTRACT_COLUMNS, self::contracts($c))),
            new DatasetDefinition(key: 'workforce:time', scope: 'company', order: 50, format: 'csv',
                paths: ['workforce/time/entries_{year}.csv', 'workforce/time/breaks_{year}.csv', 'workforce/time/daily_{year}.csv', 'workforce/time/planning_{year}.csv', 'workforce/time/leaves_{year}.csv'],
                columns: array_merge(...array_values(TimeExportService::COLUMNS)),
                sensitivity: 'personal', tables: ['workforce_time_entries', 'workforce_time_entry_breaks', 'workforce_timesheet_lines', 'workforce_shifts', 'workforce_leave_requests'],
                temporal: 'date', partition: 'year', produce: fn (Company $c, ExtractSink $sink) => self::time($c, $sink)),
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
            ->select('e.employee_number', 'e.last_name', 'e.first_name', 'e.email', 'e.phone', 'e.status', 'e.hire_date', 'e.termination_date', 'd.name as department', 'j.title as job_role')
            ->orderBy('e.last_name')->cursor();
        foreach ($rows as $r) {
            // P1c-3 (ADR-966.27) : a calendar date, YYYY-MM-DD, whatever the storage returns (the declared type is the contract)
            yield ['hire_date' => self::day($r->hire_date), 'termination_date' => self::day($r->termination_date)] + (array) $r;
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
            ->select('e.employee_number', 'c.contract_type', 'c.start_date', 'c.end_date', 'c.weekly_hours', 'c.status', 'c.is_current')
            ->orderBy('c.start_date')->cursor();
        foreach ($rows as $r) {
            yield ['is_current' => $r->is_current ? 'yes' : 'no'] + (array) $r;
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
                $service = new TimeExportService($company, ['from' => "$year-01-01", 'to' => "$year-12-31"], []); // whole company
                $out = fopen('php://temp', 'w+');
                $rows = $service->writeCsv($out, $dataset, array_map(fn ($c) => __("workforceExport.columns.$c"), TimeExportService::COLUMNS[$dataset]));
                rewind($out);
                $sink->content("workforce/time/{$dataset}_{$year}.csv", stream_get_contents($out), ['format' => 'csv', 'rows' => $rows,
                    'period' => ['from' => "$year-01-01", 'to' => "$year-12-31"], 'description' => __("companyExport.files.time_$dataset")]);
                fclose($out);
            }
        }
    }
}
