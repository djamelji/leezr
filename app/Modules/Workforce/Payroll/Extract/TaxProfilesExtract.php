<?php

namespace App\Modules\Workforce\Payroll\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Modules\Workforce\Security\WorkforceAccess;

/**
 * P1b-7d (ADR-966.14) — the withholding-tax profiles (PAS rate, its source, tax domicile, validity), SENSITIVE (tax) :
 * closed by default ; workforce.compensation_read on the whole company (perimeter 'employee') — no screen shows them, the
 * pay right is the closest one. Their metadata has no classified key : every key is declared, none exported.
 */
final class TaxProfilesExtract
{
    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projection(new JsonProjection, fn () => '');

        return [new DatasetDefinition(key: 'workforce_payroll:tax_profiles', scope: 'business_perimeter', order: 490, format: 'csv', paths: ['workforce/payroll/tax_profiles.csv'], columns: $p->columns(),
            sensitivity: 'sensitive', permission: 'workforce.compensation_read', perimeter: WorkforceAccess::perimeter('employee'),
            tables: ['workforce_employee_tax_profiles'], sourceColumns: ['workforce_employee_tax_profiles' => $p->sources()],
            excludedColumns: ['workforce_employee_tax_profiles' => ['company_id' => 'tenant key (implicit : the archive is one company)']],
            columnTypes: ['profile_id' => 'integer', 'employee' => 'identifier', 'tax_rate_bps' => 'basis_points', 'tax_rate_source,tax_domicile' => 'code', 'effective_from' => 'date',
                'effective_until' => 'date?', 'metadata' => 'json?', 'created_at,updated_at' => 'datetime_utc?'], // P1c-3 bis (ADR-966.27)
            references: ['employee' => 'workforce/employees.csv#employee_number'],
            produce: function (Company $c, ExtractSink $sink) {
                $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($c->id);
                $json = new JsonProjection;
                $x = self::projection($json, fn ($v) => $employees[$v] ?? '');
                $sink->csv('workforce/payroll/tax_profiles.csv', 'payroll_tax_profiles', $x->columns(), $x->rows($c->id));
                $json->declareDropped($sink);
            })];
    }

    private static function projection(JsonProjection $json, callable $employee): TableProjection
    {
        return new TableProjection('workforce_employee_tax_profiles', ['profile_id' => 'id', 'employee' => ['employee_id', $employee], 'tax_rate_bps' => 'tax_rate_bps',
            'tax_rate_source' => 'tax_rate_source', 'tax_domicile' => 'tax_domicile', 'effective_from' => 'effective_from', 'effective_until' => 'effective_until',
            'metadata' => ['metadata', fn ($v) => $json->keep($v, [], 'tax_profiles.metadata')], 'created_at' => 'created_at', 'updated_at' => 'updated_at'],
            ['employee_id', 'effective_from', 'id']);
    }
}
