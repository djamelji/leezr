<?php

namespace App\Modules\Workforce\Contract\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContractAmendment;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7b (ADR-966.11) — pay, CONFIDENTIAL (closed by default, ExposurePolicy ; permission workforce.compensation_read, the
 * one the application requires to show a salary) : the compensation plans of the contracts (type, base, hourly and daily
 * rates, frequency, overtime rate, benefits) and the pay values of the contract amendments (the fields masked in
 * workforce_contract:amendments).
 */
final class CompensationExtract
{
    private const PAY_CHANGES = ['amendment_id', 'employee', 'effective_date', 'status', 'field', 'before', 'after'];

    private static function raw(mixed $v): mixed
    {
        return is_scalar($v) ? $v : (is_array($v) && $v !== [] ? json_encode($v, JSON_UNESCAPED_UNICODE) : '');
    }

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::plans(new JsonProjection, fn () => '');

        return [new DatasetDefinition(key: 'workforce_contract:compensation', scope: 'business_perimeter', order: 430, format: 'csv',
            paths: ['workforce/contracts/compensation_plans.csv', 'workforce/contracts/amendment_pay_changes.csv'],
            columns: array_values(array_unique([...$p->columns(), ...self::PAY_CHANGES])), sensitivity: 'confidential', permission: 'workforce.compensation_read', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
            tables: ['workforce_compensation_plans'], sourceColumns: ['workforce_compensation_plans' => $p->sources()],
            excludedColumns: ['workforce_compensation_plans' => ['company_id' => 'tenant key (implicit : the archive is one company)']],
            // P1c-3 bis (ADR-966.27) — amounts in cents of the plan's currency ; an amendment's before / after is the raw value of its field
            columnTypes: ['plan_id,contract_id,amendment_id' => 'integer', 'employee' => 'identifier', 'compensation_type,pay_frequency,status' => 'code',
                'base_salary_cents,hourly_rate_cents,daily_rate_cents' => 'amount_cents?', 'currency' => 'currency', 'overtime_rate_bps' => 'basis_points',
                'effective_from,effective_date' => 'date', 'effective_until' => 'date?', 'metadata,benefits' => 'json?', 'created_at,updated_at' => 'datetime_utc?',
                'field' => 'enum:'.implode('|', \App\Core\Workforce\EmploymentContractAmendment::COMPENSATION_FIELDS), 'before,after' => 'identifier?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'contract_id' => 'workforce/contracts.csv#contract_id',
                'amendment_id' => 'workforce/contracts/amendments.csv#amendment_id'],
            documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(\App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::bySubject($c, ['contract', 'contract_amendment']), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce_contract:compensation'), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::memberDocumentsOfType($c, ['work_contract'])), // ADR-966.19 / 966.22 : the contract / amendment PDF writes the pay
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $contracts = DB::table('workforce_employment_contracts')->where('company_id', $id)->pluck('employee_id', 'id');
        $json = new JsonProjection;
        $p = self::plans($json, fn ($v) => $employees[$contracts[$v] ?? 0] ?? '');
        $sink->csv('workforce/contracts/compensation_plans.csv', 'contract_compensation_plans', $p->columns(), $p->rows($id));
        $sink->csv('workforce/contracts/amendment_pay_changes.csv', 'contract_amendment_pay_changes', self::PAY_CHANGES, (function () use ($id, $employees) {
            foreach (DB::table('workforce_contract_amendments')->where('company_id', $id)->orderBy('effective_date')->orderBy('id')->cursor() as $a) {
                foreach ((array) json_decode((string) $a->changes, true) as $c) {
                    if (is_array($c) && in_array($c['field'] ?? null, EmploymentContractAmendment::COMPENSATION_FIELDS, true)) {
                        yield ['amendment_id' => $a->id, 'employee' => $employees[$a->employee_id] ?? '', 'effective_date' => $a->effective_date, 'status' => $a->status,
                            // M-D.2 : a list of benefits is kept whole (JSON), never dropped
                            'field' => $c['field'], 'before' => self::raw($c['before'] ?? null), 'after' => self::raw($c['after'] ?? null)];
                    }
                }
            }
        })());
        $json->declareDropped($sink);
    }

    private static function plans(JsonProjection $json, callable $employee): TableProjection
    {
        return new TableProjection('workforce_compensation_plans', ['plan_id' => 'id', 'contract_id' => 'contract_id', 'employee' => ['contract_id', $employee],
            'compensation_type' => 'compensation_type', 'base_salary_cents' => 'base_salary_cents', 'hourly_rate_cents' => 'hourly_rate_cents',
            'daily_rate_cents' => 'daily_rate_cents', 'currency' => 'currency', 'pay_frequency' => 'pay_frequency', 'overtime_rate_bps' => 'overtime_rate_bps',
            'effective_from' => 'effective_from', 'effective_until' => 'effective_until', 'metadata' => ['metadata', fn ($v) => $json->keep($v, [], 'compensation_plans.metadata')],
            'benefits' => ['benefits', fn ($v) => $json->keep($v, ['*.code', '*.label', '*.amount_cents', '*.frequency', '*.taxable', '*.is_cash', '*.subject_to_contributions'], 'compensation_plans.benefits')],
            'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['contract_id', 'effective_from', 'id']);
    }
}
