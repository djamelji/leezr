<?php

namespace App\Modules\Workforce\Contract\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContractAmendment;
use Illuminate\Support\Facades\DB;

/**
 * P1b-5b (ADR-966) — contract amendments : type, effective date, reason, signature and application trail, and (P1b-7b,
 * ADR-966.11) the detail of the changes exactly as the application shows it without the pay right : a compensation field
 * is named but its values are masked. Those values are in workforce_contract:compensation (confidential, closed by
 * default). The signed amendment itself is a generated document, already in the archive.
 */
final class ContractAmendmentsExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    public function datasets(): array
    {
        $p = self::projection(fn () => '', fn () => '');

        return [new DatasetDefinition(key: 'workforce_contract:amendments', scope: 'business_perimeter', order: 260, format: 'csv', paths: ['workforce/contracts/amendments.csv'], columns: $p->columns(),
            sensitivity: 'personal', permission: 'workforce.view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'), tables: ['workforce_contract_amendments'], sourceColumns: ['workforce_contract_amendments' => $p->sources()],
            excludedColumns: ['workforce_contract_amendments' => self::TENANT + ['lock_version' => 'technical optimistic-lock counter']],
            // P1c-3 bis (ADR-966.27) — pay values are masked here (« masked »), exported by workforce_contract:compensation
            columnTypes: ['amendment_id,contract_id' => 'integer', 'employee' => 'identifier', 'type,status' => 'code', 'changes' => 'json?', 'effective_date' => 'date',
                'reason,cancel_reason,created_by,signed_by' => 'text?', 'signature_mode' => 'code?', 'signature_request_id,document_id' => 'integer?',
                'signed_at,applied_at,cancelled_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'contract_id' => 'workforce/contracts.csv#contract_id',
                'signature_request_id' => 'signature/requests.csv#request_id', 'document_id' => 'documents/details/metadata.csv#id[kind=generated_document]!'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)), ...CompensationExtract::datasets()];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $json = new JsonProjection;
        $p = self::projection(fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '', $json);
        $sink->csv('workforce/contracts/amendments.csv', 'contract_amendments', $p->columns(), $p->rows($id));
        $json->declareDropped($sink);
    }

    /** a compensation field is named, its values masked — the application's rule without the pay right (AmendmentController) */
    public static function maskPay(?string $changes): ?string
    {
        $list = json_decode((string) $changes, true);
        if (! is_array($list)) {
            return $changes;
        }

        return json_encode(array_map(fn ($c) => is_array($c) && in_array($c['field'] ?? null, EmploymentContractAmendment::COMPENSATION_FIELDS, true)
            ? ['field' => $c['field'], 'before' => null, 'after' => null, 'masked' => true] : $c, $list));
    }

    private static function projection(callable $employee, callable $user, ?JsonProjection $json = null): TableProjection
    {
        $json ??= new JsonProjection;

        return new TableProjection('workforce_contract_amendments', ['amendment_id' => 'id', 'contract_id' => 'contract_id', 'employee' => ['employee_id', $employee], 'type' => 'type',
            'changes' => ['changes', fn ($v) => $json->keep(self::maskPay($v), ['*.field', '*.before', '*.after', '*.masked'], 'contract_amendments.changes')],
            'effective_date' => 'effective_date', 'status' => 'status', 'reason' => 'reason', 'signature_mode' => 'signature_mode', 'signature_request_id' => 'signature_request_id',
            'document_id' => 'document_id', 'created_by' => ['created_by', $user], 'signed_by' => ['signed_by', $user], 'signed_at' => 'signed_at', 'applied_at' => 'applied_at',
            'cancelled_at' => 'cancelled_at', 'cancel_reason' => 'cancel_reason', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['effective_date', 'id']);
    }
}
