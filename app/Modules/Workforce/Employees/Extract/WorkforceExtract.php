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
    // P1c-4 (ADR-966.30) — schema 2 (employees) / 3 (contracts) : the columns below the historical ones are APPENDED (the historical
    // order is kept). employee_id is the stable technical key of the person employed : the employee number (the visible key) may change.
    private const EMPLOYEE_COLUMNS = ['employee_number', 'last_name', 'first_name', 'email', 'phone', 'status', 'hire_date', 'termination_date', 'department', 'job_role',
        'employee_id', 'member', 'worker_status', 'preparatory_at', 'manager', 'metadata', 'created_at', 'updated_at'];

    private const CONTRACT_COLUMNS = ['employee_number', 'contract_type', 'start_date', 'end_date', 'weekly_hours', 'status', 'is_current', 'contract_id',
        'convention_idcc', 'convention_exception_reason', 'establishment', 'work_model', 'time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume',
        'forfait_hours_period', 'professional_category', 'classification_coefficient', 'category', 'probation_end_date', 'custom_compliance_rules', 'metadata', 'created_at', 'updated_at'];

    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    /**
     * P1c-4 — employee metadata, key by key : the departure (ADR-940/941 : scheduled or applied end, its kind, reason, notice,
     * the dated facts of the motif, the access decision) and the cancelled departures. Never the internal id of an actor or a
     * successor, nor the validations (derived from the facts).
     */
    private const DEPARTURE = ['termination_date', 'end_kind', 'reason', 'notified_at', 'notice_decision', 'notice', 'access_policy', 'access_until', 'details', 'cancel_future_shifts',
        'status', 'scheduled_at', 'corrected_at', 'applied_at'];

    /** @return list<string> */
    private static function employeeMetadataKeys(): array
    {
        return [...array_map(fn ($k) => "departure.$k", self::DEPARTURE), ...array_map(fn ($k) => "departures_cancelled.*.$k", [...self::DEPARTURE, 'cancelled_at', 'cancel_reason'])];
    }

    private const EMPLOYEE_METADATA_EXCLUDED = ['departure.scheduled_by', 'departure.corrected_by', 'departure.owner_successor_user_id', 'departure.validations',
        'departures_cancelled.*.scheduled_by', 'departures_cancelled.*.corrected_by', 'departures_cancelled.*.cancelled_by', 'departures_cancelled.*.owner_successor_user_id', 'departures_cancelled.*.validations'];

    /** P1c-4 — every column of the three tables workforce:employees reads (departments and job roles are detailed by workforce:organisation) */
    private const EMPLOYEE_ACCOUNTING = [
        'sources' => [
            'workforce_employees' => ['id', 'company_id', 'user_id', 'employee_number', 'first_name', 'last_name', 'email', 'phone', 'hire_date', 'termination_date', 'status', 'worker_status',
                'preparatory_at', 'metadata', 'department_id', 'job_role_id', 'manager_id', 'created_at', 'updated_at'],
            'workforce_departments' => ['id', 'name'],
            'workforce_job_roles' => ['id', 'title'],
        ],
        'excluded' => [
            'workforce_employees' => ['lock_version' => 'technical optimistic-lock counter'],
            'workforce_departments' => ['company_id' => 'decided by workforce:organisation (workforce/organisation/departments.csv)', 'parent_id' => 'decided by workforce:organisation (workforce/organisation/departments.csv)',
                'manager_id' => 'decided by workforce:organisation (workforce/organisation/departments.csv)', 'sort_order' => 'decided by workforce:organisation (workforce/organisation/departments.csv)',
                'metadata' => 'decided by workforce:organisation (workforce/organisation/departments.csv)', 'created_at' => 'decided by workforce:organisation (workforce/organisation/departments.csv)',
                'updated_at' => 'decided by workforce:organisation (workforce/organisation/departments.csv)', 'source' => 'decided by workforce:organisation (workforce/organisation/departments.csv)',
                'preset_item_key' => 'decided by workforce:organisation (workforce/organisation/departments.csv)'],
            'workforce_job_roles' => ['company_id' => 'decided by workforce:organisation', 'department_id' => 'decided by workforce:organisation', 'level' => 'decided by workforce:organisation',
                'description' => 'decided by workforce:organisation', 'default_hourly_rate_cents' => 'decided by workforce:pay_references', 'metadata' => 'decided by workforce:organisation',
                'created_at' => 'decided by workforce:organisation', 'updated_at' => 'decided by workforce:organisation', 'source' => 'decided by workforce:organisation',
                'preset_item_key' => 'decided by workforce:organisation', 'contract_template_code' => 'decided by workforce:organisation'],
        ],
    ];

    public function datasets(): array
    {
        return [
            new DatasetDefinition(key: 'workforce:employees', scope: 'business_perimeter', order: 30, format: 'csv', paths: ['workforce/employees.csv'], columns: self::EMPLOYEE_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employees', 'workforce_departments', 'workforce_job_roles'], schemaVersion: 2,
                // ADR-982 (O1) : the employees screen (workforce.view, whole company only : employee perimeter) ; the « member » column is the
                // login e-mail the screen shows with members.view only — required too : never wider than the application
                permission: 'workforce.view&members.view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
                sourceColumns: self::EMPLOYEE_ACCOUNTING['sources'], excludedColumns: self::EMPLOYEE_ACCOUNTING['excluded'],
                references: ['manager' => 'workforce/employees.csv#employee_number', 'member' => 'members.csv#email'],
                // P1c-3 (ADR-966.27) : declared types, checked cell by cell against the archive
                columnTypes: ['employee_number' => 'identifier', 'last_name,first_name,phone,department,job_role' => 'text?', 'email' => 'email?',
                    'status' => 'enum:'.implode('|', [Employee::STATUS_ACTIVE, Employee::STATUS_INACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED, Employee::STATUS_TERMINATED]),
                    'hire_date,termination_date' => 'date?', 'employee_id' => 'integer', 'member' => 'email?', 'worker_status' => 'code?', 'preparatory_at,created_at,updated_at' => 'datetime_utc?',
                    'manager' => 'identifier?', 'metadata' => 'json?'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/employees.csv', 'employees', self::EMPLOYEE_COLUMNS, self::employees($c, $sink))),
            new DatasetDefinition(key: 'workforce:contracts', scope: 'business_perimeter', order: 40, format: 'csv', paths: ['workforce/contracts.csv'], columns: self::CONTRACT_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_employment_contracts'], temporal: 'start_date',
                // ADR-982 (O1) : the contracts register (workforce.view + workforce.contracts, whole company only) ; no pay (compensation is its own dataset)
                permission: 'workforce.view&workforce.contracts', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
                // P1c-3 bis — schema 2 : contract_id appended (last column) : the key amendments and compensation plans refer to.
                // P1c-4 — schema 3 : the whole contract (agreement, establishment, working-time model, forfait, classification, trial period)
                schemaVersion: 3,
                sourceColumns: ['workforce_employment_contracts' => ['id', 'company_id', 'employee_id', 'contract_type', 'start_date', 'end_date', 'weekly_hours', 'status', 'is_current',
                    'convention_collective_id', 'convention_exception_reason', 'establishment_id', 'work_model_key', 'time_basis', 'forfait_days', 'forfait_reference_start',
                    'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'category_ref_id', 'probation_end_date',
                    'custom_compliance_rules', 'metadata', 'created_at', 'updated_at']],
                excludedColumns: ['workforce_employment_contracts' => ['current_employee_key' => 'derived : generated column (the employee when is_current), a uniqueness guard']],
                columnTypes: ['contract_id' => 'integer', 'employee_number' => 'identifier', 'contract_type' => 'code', 'start_date' => 'date', 'end_date' => 'date?', 'weekly_hours' => 'decimal?',
                    'status' => 'enum:'.implode('|', EmploymentContract::STATUSES), 'is_current' => 'boolean', // P1c-3 (ADR-966.27)
                    'convention_idcc' => 'identifier?', 'convention_exception_reason,professional_category,classification_coefficient' => 'text?', 'establishment' => 'text?',
                    'work_model,time_basis,forfait_hours_period,category' => 'code?', 'forfait_days' => 'integer?', 'forfait_hours_volume' => 'decimal?',
                    'forfait_reference_start,probation_end_date' => 'date?', 'custom_compliance_rules,metadata' => 'json?', 'created_at,updated_at' => 'datetime_utc?'],
                references: ['employee_number' => 'workforce/employees.csv#employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/contracts.csv', 'contracts', self::CONTRACT_COLUMNS, self::contracts($c, $sink))),
            new DatasetDefinition(key: 'workforce:time', scope: 'company', order: 50, format: 'csv',
                paths: ['workforce/time/entries_{year}.csv', 'workforce/time/breaks_{year}.csv', 'workforce/time/daily_{year}.csv', 'workforce/time/planning_{year}.csv', 'workforce/time/leaves_{year}.csv'],
                columns: array_merge(...array_values(TimeExportService::COLUMNS)),
                sensitivity: 'personal', tables: ['workforce_time_entries', 'workforce_time_entry_breaks', 'workforce_timesheet_lines', 'workforce_shifts', 'workforce_leave_requests'],
                temporal: 'date', partition: 'year',
                // P1c-4 (ADR-966.30) — the M7 export columns are kept ; every other column is decided by the v2 datasets that carry the rows in full
                sourceColumns: [
                    'workforce_time_entries' => ['company_id', 'employee_id', 'date', 'clock_in', 'clock_out', 'status', 'total_worked_minutes', 'total_break_minutes', 'source'],
                    'workforce_time_entry_breaks' => ['company_id', 'time_entry_id', 'start_at', 'end_at', 'type', 'duration_minutes'],
                    'workforce_timesheet_lines' => ['company_id', 'timesheet_period_id', 'employee_id', 'date', 'worked_minutes', 'break_minutes', 'daily_overtime_minutes', 'planned_minutes',
                        'leave_minutes', 'leave_type_code', 'is_rest_day', 'anomalies', 'metadata'],
                    'workforce_shifts' => ['company_id', 'employee_id', 'work_location_id', 'date', 'start_at', 'end_at', 'timezone', 'status'],
                    'workforce_leave_requests' => ['company_id', 'employee_id', 'leave_type_id', 'date_from', 'date_to', 'start_time', 'end_time', 'days_count_hundredths', 'hours_count_hundredths',
                        'status', 'reviewed_at', 'metadata'],
                ],
                excludedColumns: [
                    'workforce_time_entries' => array_fill_keys(['id', 'metadata', 'created_at', 'updated_at'], 'decided by workforce:time_details (workforce/time/details/entries.csv)'),
                    'workforce_time_entry_breaks' => array_fill_keys(['id', 'created_at', 'updated_at'], 'decided by workforce:time_details (workforce/time/details/breaks.csv)'),
                    'workforce_timesheet_lines' => array_fill_keys(['id', 'is_leave_day', 'source_snapshot', 'created_at', 'updated_at', 'tracking_mode', 'day_fraction'],
                        'decided by workforce:time_details (workforce/time/details/day_lines.csv)'),
                    'workforce_shifts' => array_fill_keys(['id', 'replaces_shift_id', 'schedule_template_id', 'job_role_id', 'template_snapshot', 'notes', 'published_at', 'cancelled_at',
                        'cancelled_reason', 'metadata', 'created_at', 'updated_at', 'lock_version'], 'decided by workforce_planning:planning (workforce/planning/shifts.csv)'),
                    'workforce_leave_requests' => array_fill_keys(['id', 'reason', 'reviewer_id', 'review_note', 'consumed_at', 'ledger_correlation_id', 'created_at', 'updated_at', 'lock_version',
                        'authorization_status', 'justification_status', 'justification_due_at', 'justification_reminded_at', 'justification_late_at', 'extends_leave_request_id', 'stoppage'],
                        'decided by workforce_leave:leave_requests and workforce_leave:absence_files'),
                ],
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
            ...\App\Modules\Workforce\Onboarding\Dpae\DpaeExtract::datasets(), // M-D.2
            ...PayReferencesExtract::datasets(),
        ];
    }

    private static function employees(Company $company, ExtractSink $sink): \Generator
    {
        $rows = DB::table('workforce_employees as e')->leftJoin('workforce_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('workforce_job_roles as j', 'j.id', '=', 'e.job_role_id')
            ->where('e.company_id', $company->id)
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->select('e.employee_number', 'e.last_name', 'e.first_name', 'e.email', 'e.phone', 'e.status', 'e.hire_date', 'e.termination_date', 'd.name as department', 'j.title as job_role', 'e.id',
                'u.email as member', 'e.worker_status', 'e.preparatory_at', 'e.manager_id', 'e.metadata', 'e.created_at', 'e.updated_at')
            ->orderBy('e.last_name')->cursor();
        $keys = EmployeeKey::map($company->id);
        $json = new \App\Core\DataExtract\JsonProjection;
        foreach ($rows as $r) {
            // P1c-3 (ADR-966.27) : a calendar date, YYYY-MM-DD, whatever the storage returns (the declared type is the contract)
            // P1c-3 bis : the employee KEY (number, or « #id » without one) — the key every other file refers to
            yield ['hire_date' => self::day($r->hire_date), 'termination_date' => self::day($r->termination_date), 'employee_number' => EmployeeKey::of($r->employee_number, $r->id),
                'employee_id' => $r->id, 'manager' => $keys[$r->manager_id] ?? '', 'metadata' => $json->keep($r->metadata, self::employeeMetadataKeys(), 'workforce_employees.metadata', self::EMPLOYEE_METADATA_EXCLUDED)] + (array) $r;
        }
        $json->declareDropped($sink);
    }

    private static function day(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : substr((string) $v, 0, 10);
    }

    private static function contracts(Company $company, ExtractSink $sink): \Generator
    {
        $rows = DB::table('workforce_employment_contracts as c')->join('workforce_employees as e', 'e.id', '=', 'c.employee_id')
            ->leftJoin('convention_collectives as cc', 'cc.id', '=', 'c.convention_collective_id')->leftJoin('workforce_establishments as est', 'est.id', '=', 'c.establishment_id')
            ->leftJoin('convention_categories as cat', 'cat.id', '=', 'c.category_ref_id')
            ->where('c.company_id', $company->id)
            ->select('e.employee_number', 'c.contract_type', 'c.start_date', 'c.end_date', 'c.weekly_hours', 'c.status', 'c.is_current', 'c.id as contract_id', 'e.id as eid',
                'cc.idcc as convention_idcc', 'c.convention_exception_reason', 'est.name as establishment', 'c.work_model_key as work_model', 'c.time_basis', 'c.forfait_days',
                'c.forfait_reference_start', 'c.forfait_hours_volume', 'c.forfait_hours_period', 'c.professional_category', 'c.classification_coefficient', 'cat.key as category',
                'c.probation_end_date', 'c.custom_compliance_rules', 'c.metadata', 'c.created_at', 'c.updated_at')
            ->orderBy('c.start_date')->orderBy('c.id')->cursor();
        $json = new \App\Core\DataExtract\JsonProjection;
        foreach ($rows as $r) {
            yield ['is_current' => $r->is_current ? 'yes' : 'no', 'employee_number' => EmployeeKey::of($r->employee_number, $r->eid),
                'forfait_reference_start' => self::day($r->forfait_reference_start), 'probation_end_date' => self::day($r->probation_end_date),
                'custom_compliance_rules' => $json->keep($r->custom_compliance_rules, [], 'workforce_employment_contracts.custom_compliance_rules'),
                'metadata' => $json->keep($r->metadata, ['job_title', 'department'], 'workforce_employment_contracts.metadata')] + (array) $r;
        }
        $json->declareDropped($sink);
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
                $sink->contentFrom("workforce/time/{$dataset}_{$year}.csv", $out, ['format' => 'csv', 'rows' => $rows, // ADR-974 : copied by chunks, never read whole
                    'period' => ['from' => "$year-01-01", 'to' => "$year-12-31"], 'description' => __("companyExport.files.time_$dataset")], TimeExportService::COLUMNS[$dataset]);
                fclose($out);
            }
        }
    }
}
