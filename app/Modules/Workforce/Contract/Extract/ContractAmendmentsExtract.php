<?php

namespace App\Modules\Workforce\Contract\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-5b (ADR-966) — contract amendments : type, effective date, reason, signature and application trail. The detail of
 * the changes may carry pay (base salary…) : pending the owner's policy on confidential data (P1b-7), counted ; the signed
 * amendment itself is a generated document, already in the archive.
 */
final class ContractAmendmentsExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    public function datasets(): array
    {
        $p = self::projection(fn () => '', fn () => '');

        return [new DatasetDefinition(key: 'workforce_contract:amendments', order: 260, format: 'csv', paths: ['workforce/contracts/amendments.csv'], columns: $p->columns(),
            sensitivity: 'personal', permission: 'workforce.view', tables: ['workforce_contract_amendments'], sourceColumns: ['workforce_contract_amendments' => $p->sources()],
            excludedColumns: ['workforce_contract_amendments' => self::TENANT + ['lock_version' => 'technical optimistic-lock counter',
                'changes' => 'detail of the changes, may carry pay : pending the owner\'s policy on confidential data (P1b-7)']],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = DB::table('workforce_employees')->where('company_id', $id)->pluck('employee_number', 'id');
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $p = self::projection(fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '');
        $sink->csv('workforce/contracts/amendments.csv', 'contract_amendments', $p->columns(), $p->rows($id));
        if ($n = DB::table('workforce_contract_amendments')->where('company_id', $id)->count()) {
            $sink->exclude("$n contract amendment(s) : detail of the changes", 'may carry pay — pending the owner\'s policy on confidential data');
        }
    }

    private static function projection(callable $employee, callable $user): TableProjection
    {
        return new TableProjection('workforce_contract_amendments', ['amendment_id' => 'id', 'contract_id' => 'contract_id', 'employee' => ['employee_id', $employee], 'type' => 'type',
            'effective_date' => 'effective_date', 'status' => 'status', 'reason' => 'reason', 'signature_mode' => 'signature_mode', 'signature_request_id' => 'signature_request_id',
            'document_id' => 'document_id', 'created_by' => ['created_by', $user], 'signed_by' => ['signed_by', $user], 'signed_at' => 'signed_at', 'applied_at' => 'applied_at',
            'cancelled_at' => 'cancelled_at', 'cancel_reason' => 'cancel_reason', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['effective_date', 'id']);
    }
}
