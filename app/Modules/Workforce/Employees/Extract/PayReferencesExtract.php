<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;

/**
 * P1c-4 (ADR-966.30) — the pay elements of the organisation, CONFIDENTIAL (closed by default, ExposurePolicy) : the default
 * hourly rate of each job role and the allowance of each function held. They inherit the protection of every pay figure :
 * permission workforce.compensation_read on the whole company (perimeter « employee »), the right the application requires
 * to show them. The roles and functions themselves are in workforce:organisation (function_id / job_role_id join them).
 */
final class PayReferencesExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projections(fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));

        return [new DatasetDefinition(key: 'workforce:pay_references', scope: 'business_perimeter', order: 455, format: 'csv',
            paths: array_map(fn ($f) => "workforce/pay/$f.csv", array_keys($p)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'confidential',
            permission: 'workforce.compensation_read', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
            tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
            excludedColumns: [
                'workforce_job_roles' => self::TENANT + array_fill_keys(['department_id', 'level', 'description', 'metadata', 'created_at', 'updated_at', 'source', 'preset_item_key', 'contract_template_code'],
                    'decided by workforce:organisation (workforce/organisation/job_roles.csv)'),
                'workforce_employee_functions' => self::TENANT + ['lock_version' => 'technical : optimistic lock'] + array_fill_keys(['job_role_id', 'status', 'starts_on', 'ends_on', 'permanent',
                    'reason', 'history', 'created_by', 'created_at', 'updated_at', 'amendment_id', 'document_id'], 'decided by workforce:organisation (workforce/organisation/functions.csv)'),
            ],
            columnTypes: ['job_role_id,function_id' => 'integer', 'title' => 'text', 'default_hourly_rate_cents,allowance_cents' => 'amount_cents?', 'currency' => 'currency?', 'employee' => 'identifier'],
            references: ['job_role_id' => 'workforce/organisation/job_roles.csv#job_role_id', 'function_id' => 'workforce/organisation/functions.csv#function_id',
                'employee' => 'workforce/employees.csv#employee_number'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $employees = EmployeeKey::map($company->id);
        foreach (self::projections(fn ($v) => $employees[$v] ?? '') as $file => $x) {
            $sink->csv("workforce/pay/$file.csv", "pay_$file", $x->columns(), $x->rows($company->id));
        }
    }

    /** @return array<string, TableProjection> */
    private static function projections(callable $employee): array
    {
        return [
            'job_role_rates' => new TableProjection('workforce_job_roles', ['job_role_id' => 'id', 'title' => 'title', 'default_hourly_rate_cents' => 'default_hourly_rate_cents']),
            'function_allowances' => new TableProjection('workforce_employee_functions', ['function_id' => 'id', 'employee' => ['employee_id', $employee],
                'allowance_cents' => 'allowance_cents', 'currency' => 'currency']),
        ];
    }
}
