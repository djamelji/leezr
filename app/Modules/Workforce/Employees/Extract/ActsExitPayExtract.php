<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\DocumentClaim;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Modules\Workforce\Departures\Settlement\ExitSettlementEngine;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7b (ADR-966.11) — CONFIDENTIAL, closed by default (ExposurePolicy) :
 *  - workforce:acts (permission workforce.compensation_read, ADR-966.12 : the amounts of an act are individual pay ; the
 *    application's act screens, API and CSV withhold them the same way since ADR-966.17) — act rates
 *    and act records (quantities, unit amounts, totals, decisions, corrections) ;
 *  - workforce:exit_pay (permission workforce.compensation_read : the one the settlement and the pay-carrying exit documents
 *    require) — end-of-contract settlements, their items (amount, state, origin, justification, history), the employer's
 *    inputs, and the pay figures of the exit documents (corrections, payment confirmation). Never the author's internal id.
 */
final class ActsExitPayExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const EXIT_DOC_PAY = ['exit_document_id', 'employee', 'kind', 'status', 'corrections', 'payment_confirmation'];

    /** justification keys met in the settlement engine and in the application's restricted view ; any other is declared */
    private const JUSTIFICATION = ['rule', 'conventional_rule', 'reason', 'hire_date', 'seniority_months', 'eligibility_months', 'decision', 'homologation_at', 'exception',
        'method', 'method_source', 'manual_check', 'requester', 'requester_input', 'suspension_days', 'suspensions_in_amount', 'period', 'paid_from', 'paid_to', 'days_paid',
        'days_period', 'notice_end', 'last_day', 'earned_minutes', 'taken_minutes', 'year', 'acquired_hundredths', 'agreed_input', 'agreement_signed_at', 'breakdown',
        'carried_over_hundredths', 'contract', 'gross_basis_cents', 'lines', 'minimum_cents', 'notice', 'notice_cents', 'notice_rule', 'overtime_minutes', 'quota_rule',
        'run_status', 'segments', 'tenth_cents', 'untaken_hundredths', 'stale'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $acts = self::acts(fn () => '', fn () => '');
        $pay = self::exitPay(new JsonProjection, fn () => '', fn () => '');
        $set = fn (array $p) => [array_map(fn ($x) => $x->table, array_values($p)), array_combine(array_map(fn ($x) => $x->table, array_values($p)), array_map(fn ($x) => $x->sources(), array_values($p)))];
        [$actTables, $actSources] = $set($acts);
        [$payTables, $paySources] = $set($pay);

        return [
            new DatasetDefinition(key: 'workforce:acts', scope: 'business_perimeter', order: 440, format: 'csv', paths: array_map(fn ($f) => "workforce/acts/$f.csv", array_keys($acts)),
                columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($acts))))), sensitivity: 'confidential', permission: 'workforce.compensation_read', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
                tables: $actTables, sourceColumns: $actSources,
                excludedColumns: ['workforce_act_rates' => self::TENANT, 'workforce_act_records' => self::TENANT + ['lock_version' => 'technical optimistic-lock counter']],
                // P1c-3 bis (ADR-966.27) — amounts in cents of their currency ; a rate's scope_id is the record its scope names (internal)
                columnTypes: ['act_type_id,act_id' => 'integer', 'scope,status' => 'code', 'scope_id,records.csv#rate_id' => 'integer?', 'rates.csv#rate_id' => 'integer',
                    'amount_cents' => 'amount_cents', 'unit_amount_cents,total_cents' => 'amount_cents?', 'currency' => 'currency', 'records.csv#currency' => 'currency?',
                    'effective_from,date' => 'date', 'effective_to' => 'date?', 'reason,created_by,reference,note,declared_by,decided_by,decision_reason' => 'text?',
                    'employee' => 'identifier', 'quantity' => 'decimal', 'corrects_id' => 'integer?', 'decided_at,created_at,updated_at' => 'datetime_utc?'],
                references: ['act_type_id' => 'workforce/organisation/act_types.csv#act_type_id', 'records.csv#rate_id' => 'workforce/acts/rates.csv#rate_id',
                    'corrects_id' => 'workforce/acts/records.csv#act_id', 'scope_id' => 'internal:act_rate_scope', 'employee' => 'workforce/employees.csv#employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => self::produceActs($c, $sink)),
            new DatasetDefinition(key: 'workforce:exit_pay', scope: 'business_perimeter', order: 450, format: 'csv',
                paths: [...array_map(fn ($f) => "workforce/departures/$f.csv", array_keys($pay)), 'workforce/departures/exit_document_pay.csv'],
                columns: array_values(array_unique(array_merge(self::EXIT_DOC_PAY, ...array_map(fn ($x) => $x->columns(), array_values($pay))))), sensitivity: 'confidential',
                permission: 'workforce.compensation_read', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'), tables: $payTables, sourceColumns: $paySources,
                excludedColumns: ['workforce_exit_settlements' => self::TENANT + ['inputs_fingerprint' => 'technical fingerprint of the inputs'], 'workforce_exit_settlement_items' => self::TENANT + ['inputs_fingerprint' => 'technical fingerprint of the inputs', 'id' => 'technical id']],
                // P1c-3 bis (ADR-966.27) — gross amounts in cents ; inputs, origin, justification and history are JSON documented key by key
                columnTypes: ['settlement_id,exit_document_id' => 'integer', 'employee' => 'identifier', 'termination_date' => 'date', 'end_kind,item_key,state,kind,status' => 'code',
                    'inputs,origin,justification,missing,history,corrections,payment_confirmation' => 'json?', 'computed_by,validated_by,transmitted_by' => 'text?',
                    'gross_cents' => 'amount_cents?', 'payroll_run_id' => 'integer?', 'computed_at,validated_at,transmitted_at,exported_at,created_at,updated_at' => 'datetime_utc?'],
                references: ['employee' => 'workforce/employees.csv#employee_number', 'settlement_items.csv#settlement_id' => 'workforce/departures/settlements.csv#settlement_id',
                    'exit_document_id' => 'workforce/hr/exit_documents.csv#exit_document_id', 'payroll_run_id' => 'workforce/payroll/runs.csv#run_id'],
                documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(self::exitPayClaims($c), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce:exit_pay'), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::memberDocumentsOfType($c, ['france_travail_certificate'])), // ADR-966.19 / 966.22 : the exit documents that write the pay
                produce: fn (Company $c, ExtractSink $sink) => self::produceExitPay($c, $sink)),
        ];
    }

    /** @return array{0: callable, 1: callable} */
    private static function resolvers(int $id): array
    {
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);

        return [fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? ''];
    }

    private static function produceActs(Company $company, ExtractSink $sink): void
    {
        [$employee, $user] = self::resolvers($company->id);
        foreach (self::acts($employee, $user) as $file => $x) {
            $sink->csv("workforce/acts/$file.csv", "acts_$file", $x->columns(), $x->rows($company->id));
        }
    }

    private static function produceExitPay(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        [$employee, $user] = self::resolvers($id);
        $json = new JsonProjection;
        foreach (self::exitPay($json, $employee, $user) as $file => $x) {
            $sink->csv("workforce/departures/$file.csv", "departures_$file", $x->columns(), $x->rows($id));
        }
        $corrections = [];
        foreach (['jobs_text', 'place', 'payment_date', 'net_paid'] as $f) {
            array_push($corrections, "$f.value", "$f.reason", "$f.at", "$f.history.*.value", "$f.history.*.reason", "$f.history.*.at");
        }
        $sink->csv('workforce/departures/exit_document_pay.csv', 'departures_exit_document_pay', self::EXIT_DOC_PAY, (function () use ($id, $employee, $json, $corrections) {
            foreach (DB::table('workforce_exit_documents')->where('company_id', $id)->where(fn ($q) => $q->whereNotNull('corrections')->orWhereNotNull('payment_confirmation'))
                ->orderBy('termination_date')->orderBy('id')->cursor() as $d) {
                yield ['exit_document_id' => $d->id, 'employee' => $employee($d->employee_id), 'kind' => $d->kind, 'status' => $d->status,
                    'corrections' => $json->keep($d->corrections, $corrections, 'exit_documents.corrections', ['*.by', '*.history.*.by']),
                    'payment_confirmation' => $json->keep($d->payment_confirmation, ['reference', 'debited_on', 'at', 'history.*.reference', 'history.*.debited_on', 'history.*.at'],
                        'exit_documents.payment_confirmation', ['by', 'history.*.by'])];
            }
        })());
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function acts(callable $employee, callable $user): array
    {
        return [
            'rates' => new TableProjection('workforce_act_rates', ['rate_id' => 'id', 'act_type_id' => 'act_type_id', 'scope' => 'scope', 'scope_id' => 'scope_id',
                'amount_cents' => 'amount_cents', 'currency' => 'currency', 'effective_from' => 'effective_from', 'effective_to' => 'effective_to', 'reason' => 'reason',
                'created_by' => ['created_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['act_type_id', 'effective_from', 'id']),
            'records' => new TableProjection('workforce_act_records', ['act_id' => 'id', 'employee' => ['employee_id', $employee], 'act_type_id' => 'act_type_id', 'date' => 'date',
                'quantity' => 'quantity', 'unit_amount_cents' => 'unit_amount_cents', 'currency' => 'currency', 'total_cents' => 'total_cents', 'rate_id' => 'rate_id',
                'status' => 'status', 'reference' => 'reference', 'note' => 'note', 'declared_by' => ['declared_by', $user], 'decided_by' => ['decided_by', $user],
                'decided_at' => 'decided_at', 'decision_reason' => 'decision_reason', 'corrects_id' => 'corrects_id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'],
                ['date', 'id']),
        ];
    }

    /** @return array<string, TableProjection> */
    private static function exitPay(JsonProjection $json, callable $employee, callable $user): array
    {
        $inputs = [];
        foreach (array_keys(ExitSettlementEngine::INPUTS) as $k) {
            array_push($inputs, "$k.value", "$k.reason", "$k.label", "$k.at", "$k.history.*.value", "$k.history.*.reason", "$k.history.*.at");
        }
        $inputsExcluded = array_merge(...array_map(fn ($k) => ["$k.by", "$k.history.*.by"], array_keys(ExitSettlementEngine::INPUTS)));

        return [
            'settlements' => new TableProjection('workforce_exit_settlements', ['settlement_id' => 'id', 'employee' => ['employee_id', $employee], 'termination_date' => 'termination_date',
                'end_kind' => 'end_kind', 'inputs' => ['inputs', fn ($v) => $json->keep($v, $inputs, 'exit_settlements.inputs', $inputsExcluded)],
                'computed_at' => 'computed_at', 'computed_by' => ['computed_by', $user], 'created_at' => 'created_at',
                'updated_at' => 'updated_at'], ['termination_date', 'id']),
            'settlement_items' => new TableProjection('workforce_exit_settlement_items', ['settlement_id' => 'settlement_id', 'item_key' => 'item_key', 'gross_cents' => 'gross_cents',
                'state' => 'state', 'origin' => ['origin', fn ($v) => $json->keep($v, ['method', 'rule.layer', 'rule.reference', 'rule.status', 'rule.demo', 'rule.source',
                    'conventional.reference'], 'exit_settlement_items.origin')],
                'justification' => ['justification', fn ($v) => $json->keep($v, self::JUSTIFICATION, 'exit_settlement_items.justification')],
                'missing' => ['missing', fn ($v) => $json->keep($v, ['*'], 'exit_settlement_items.missing')], 'validated_by' => ['validated_by', $user],
                'validated_at' => 'validated_at', 'payroll_run_id' => 'payroll_run_id', 'transmitted_at' => 'transmitted_at', 'transmitted_by' => ['transmitted_by', $user],
                'exported_at' => 'exported_at', 'history' => ['history', fn ($v) => $json->keep($v, ['*.action', '*.at', '*.gross_cents', '*.state', '*.reason', '*.value'],
                    'exit_settlement_items.history', ['*.by'])], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['settlement_id', 'id']),
        ];
    }

    /**
     * ADR-966.19 — the exit documents that write the pay (settlement receipt, France Travail certificate), read from the
     * exit file itself (its versions record each generated document ; its official certificate is a vault document).
     */
    private static function exitPayClaims(Company $c): \Generator
    {
        $pay = \App\Modules\Workforce\Departures\Documents\ExitDocumentService::EMBEDS_PAY;
        foreach (DB::table('workforce_exit_documents')->where('company_id', $c->id)->orderBy('id')->get(['employee_id', 'kind', 'versions', 'official_member_document_id']) as $row) {
            if (! in_array($row->kind, $pay, true)) {
                continue;
            }
            foreach ((array) json_decode((string) $row->versions, true) as $v) {
                if (isset($v['generated_document_id'])) {
                    yield DocumentClaim::of('generated_documents', (int) $v['generated_document_id'], (int) $row->employee_id);
                }
            }
            if ($row->official_member_document_id) {
                yield DocumentClaim::of('member_documents', (int) $row->official_member_document_id, (int) $row->employee_id);
            }
        }
    }
}
