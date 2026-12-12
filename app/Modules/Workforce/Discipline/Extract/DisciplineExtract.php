<?php

namespace App\Modules\Workforce\Discipline\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\DocumentClaim;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7c (ADR-966.13) — discipline, SENSITIVE : closed by default (ExposurePolicy) ; permission
 * workforce_discipline.view|facts_review, the ones the application requires to read the facts registry and the cases
 * (no team perimeter there : DisciplineAccess reads the whole company). The facts registry, the cases (procedure,
 * convocation, interview, decision), their documents (shipped), the sanctions, the automation rules and the settings.
 * Never a record about the person receiving the archive (DisciplineExtractSupport).
 */
final class DisciplineExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const LOCK = ['lock_version' => 'technical optimistic-lock counter'];

    private const CASE_EVENT_KEYS = ['purpose', 'template', 'version', 'facts', 'path', 'planned_sanction', 'sent_on', 'mode', 'interview_on', 'held_on', 'fact_id',
        'reason', 'category', 'facts_to', 'rule_id', 'rule_version', 'draft_warning', 'sanction', 'on'];

    private const FACT_EVENT_KEYS = ['from', 'to', 'sanction_id', 'cancel_category', 'case_id', 'reason', 'known_on', 'origin', 'upheld', 'resolution', 'nature', 'state'];

    private const REGULATORY_KEYS = ['prescription.*.fact_id', 'prescription.*.status', 'prescription.*.deadline', 'prescription.*.day', 'prescription.*.month',
        'prescription.*.year', 'prescription.*.rule_version_id', 'prescription.*.at', 'delays_version_id', 'earliest', 'latest'];

    public function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '', fn () => ['', '']);

        return [new DatasetDefinition(key: 'workforce_discipline:discipline', scope: 'company', order: 460, format: 'csv',
            paths: [...array_map(fn ($f) => "workforce/discipline/$f.csv", array_keys($p)), 'workforce/discipline/files/*'],
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'sensitive',
            permission: 'workforce_discipline.view|workforce_discipline.facts_review', withFiles: true, selfScope: fn (Company $c, int $holder) => DisciplineExtractSupport::selfEmployees($c, $holder),
            tables: array_map(fn ($x) => $x->table, array_values($p)),
            sourceColumns: array_combine(array_map(fn ($x) => $x->table, array_values($p)), array_map(fn ($x) => $x->sources(), array_values($p))),
            // P1c-3 bis (ADR-966.27) — schema 2 : rules.active and the settings switches are yes / no (they were the raw 0 / 1). A fact's
            // source is « source_type » + « source_id » (polymorphic, internal)
            schemaVersion: 2,
            columnTypes: ['fact_id,case_id,document_id,sanction_id,rule_id,decision_version,threshold,window_days,version,size' => 'integer', 'facts.csv#case_id,facts.csv#sanction_id' => 'integer?',
                'source_id' => 'integer', 'auto_rule_id,auto_rule_version,approved_version,generated_document_id,template_version,scale_catalog_version_id' => 'integer?',
                'case_documents.csv#decision_version' => 'integer?', 'employee' => 'identifier', 'source_type,nature,known_on_origin,state,contest_status,event,status,origin,procedure_path,kind,code' => 'code',
                'planned_sanction,convocation_mode,decision_sanction,purpose,template_code,scan_engine,file_status,notification_mode,cancel_category' => 'code?',
                'occurred_on,known_on,pronounced_on,effective_from' => 'date', 'convocation_sent_on,interview_on,interview_held_on,notified_on,received_on' => 'date?',
                'summary,label,decision_text' => 'text', 'cases.csv#decision_text' => 'text?', 'name' => 'text',
                'state_reason,contest_reason,contest_resolution,interview_report,close_reason,cancel_reason' => 'text?',
                'known_on_confirmed_by,state_changed_by,contested_by,contest_resolved_by,actor,decided_by,approved_by,opened_by,closed_by,uploaded_by,pronounced_by,notified_by,cancelled_by,updated_by,scale_confirmed_by' => 'text?',
                'payload,regulatory,natures,scale' => 'json?', 'mime' => 'mime?', 'sha256' => 'sha256', 'file' => 'identifier?', 'active,four_eyes,automation_enabled,automation_draft_warning' => 'boolean',
                'fact_events.csv#created_at' => 'datetime_utc',
                'known_on_confirmed_at,state_changed_at,contested_at,contest_resolved_at,decided_at,approved_at,closed_at,cancelled_at,scale_confirmed_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'facts.csv#case_id,case_events.csv#case_id,case_documents.csv#case_id,sanctions.csv#case_id' => 'workforce/discipline/cases.csv#case_id',
                'fact_events.csv#fact_id' => 'workforce/discipline/facts.csv#fact_id', 'facts.csv#sanction_id' => 'workforce/discipline/sanctions.csv#sanction_id',
                'auto_rule_id' => 'workforce/discipline/rules.csv#rule_id', 'source_id' => 'internal:discipline_fact_source', 'scale_catalog_version_id' => 'internal:sanction_scale_catalog',
                'generated_document_id' => 'documents/details/metadata.csv#id[kind=generated_document]!'],
            excludedColumns: [
                'workforce_discipline_cases' => self::TENANT + self::LOCK,
                'workforce_discipline_case_documents' => self::TENANT,
                'workforce_discipline_case_events' => self::TENANT + ['id' => 'technical id'],
                'workforce_discipline_facts' => self::TENANT + self::LOCK,
                'workforce_discipline_fact_events' => self::TENANT + ['id' => 'technical id'],
                'workforce_discipline_rules' => self::TENANT,
                'workforce_discipline_sanctions' => self::TENANT + self::LOCK,
                'workforce_discipline_settings' => self::TENANT + self::LOCK + ['id' => 'technical id (one row per company)'],
            ],
            documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(self::letterClaims($c), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce_discipline:discipline')), // ADR-966.19 / 966.22 : the letters of a procedure, linked by the procedure itself
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        [$employee, $user] = DisciplineExtractSupport::resolvers($id);
        $self = DisciplineExtractSupport::selfEmployees($company, $sink->holderId);
        $selfCases = DB::table('workforce_discipline_cases')->where('company_id', $id)->whereIn('employee_id', $self ?: [0])->pluck('id')->all();
        $selfFacts = DB::table('workforce_discipline_facts')->where('company_id', $id)->whereIn('employee_id', $self ?: [0])->pluck('id')->all();
        $files = new FileInclusion($sink, $id, ['discipline/{company}/', 'documents/generated/{company}/']);
        $ship = DisciplineExtractSupport::shipper($files, 'workforce/discipline/files');
        $json = new JsonProjection;
        $where = [
            'cases' => fn ($q) => $q->whereNotIn('employee_id', $self ?: [0]),
            'case_documents' => fn ($q) => $q->whereNotIn('case_id', $selfCases ?: [0]),
            'case_events' => fn ($q) => $q->whereNotIn('case_id', $selfCases ?: [0]),
            'facts' => fn ($q) => $q->whereNotIn('employee_id', $self ?: [0]),
            'fact_events' => fn ($q) => $q->whereNotIn('fact_id', $selfFacts ?: [0]),
            'sanctions' => fn ($q) => $q->whereNotIn('employee_id', $self ?: [0]),
        ];
        foreach (self::projections($json, $employee, $user, $ship) as $file => $x) {
            $sink->csv("workforce/discipline/$file.csv", "discipline_$file", $x->columns(), $x->rows($id, $where[$file] ?? null));
        }
        $sink->exclude('disciplinary records about the person receiving the archive', DisciplineExtractSupport::SELF_RULE, 'discipline_self');
        $files->declare('discipline_files', 'disciplinary document', 'workforce/discipline/case_documents.csv');
        $json->declareDropped($sink);
    }

    /** the prescription is keyed by fact id : a list, so that its keys are classified like any other */
    private static function regulatory(?string $v): ?string
    {
        $r = json_decode((string) $v, true);
        if (is_array($r) && is_array($r['prescription'] ?? null) && ! array_is_list($r['prescription'])) {
            $r['prescription'] = array_map(fn ($k, $p) => ['fact_id' => (int) $k] + (is_array($p) ? $p : []), array_keys($r['prescription']), $r['prescription']);
        }

        return is_array($r) ? json_encode($r) : $v;
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user, callable $ship): array
    {
        $file = fn (int $i) => ['path', fn ($v, $row) => $ship($v, $row->sha256 ?? null, (int) $row->id)[$i], ['sha256', 'id']];

        return [
            'facts' => new TableProjection('workforce_discipline_facts', ['fact_id' => 'id', 'employee' => ['employee_id', $employee], 'source_type' => 'source_type',
                'source_id' => 'source_id', 'nature' => 'nature', 'occurred_on' => 'occurred_on', 'known_on' => 'known_on', 'known_on_origin' => 'known_on_origin',
                'known_on_confirmed_at' => 'known_on_confirmed_at', 'known_on_confirmed_by' => ['known_on_confirmed_by', $user], 'state' => 'state', 'state_reason' => 'state_reason',
                'state_changed_at' => 'state_changed_at', 'state_changed_by' => ['state_changed_by', $user], 'case_id' => 'procedure_id', 'sanction_id' => 'sanction_id',
                'contest_status' => 'contest_status', 'contested_at' => 'contested_at', 'contested_by' => ['contested_by', $user], 'contest_reason' => 'contest_reason',
                'contest_resolution' => 'contest_resolution', 'contest_resolved_at' => 'contest_resolved_at', 'contest_resolved_by' => ['contest_resolved_by', $user],
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['occurred_on', 'id']),
            'fact_events' => new TableProjection('workforce_discipline_fact_events', ['fact_id' => 'fact_id', 'event' => 'event', 'actor' => ['actor_user_id', $user],
                'payload' => ['payload', fn ($v) => $json->keep($v, self::FACT_EVENT_KEYS, 'discipline_fact_events.payload')], 'created_at' => 'created_at'], ['fact_id', 'id']),
            'cases' => new TableProjection('workforce_discipline_cases', ['case_id' => 'id', 'employee' => ['employee_id', $employee], 'status' => 'status', 'origin' => 'origin',
                'auto_rule_id' => 'auto_rule_id', 'auto_rule_version' => 'auto_rule_version', 'procedure_path' => 'path', 'planned_sanction' => 'planned_sanction',
                'summary' => 'summary', 'convocation_sent_on' => 'convocation_sent_on', 'convocation_mode' => 'convocation_mode', 'interview_on' => 'interview_on',
                'interview_held_on' => 'interview_held_on', 'interview_report' => 'interview_report', 'decision_sanction' => 'decision_sanction', 'decision_text' => 'decision_text',
                'decision_version' => 'decision_version', 'decided_by' => ['decided_by', $user], 'decided_at' => 'decided_at', 'approved_by' => ['approved_by', $user],
                'approved_at' => 'approved_at', 'approved_version' => 'approved_version', 'opened_by' => ['opened_by', $user], 'closed_at' => 'closed_at',
                'closed_by' => ['closed_by', $user], 'close_reason' => 'close_reason', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['created_at', 'id']),
            'case_events' => new TableProjection('workforce_discipline_case_events', ['case_id' => 'case_id', 'event' => 'event', 'actor' => ['actor_id', $user],
                'payload' => ['payload', fn ($v) => $json->keep($v, self::CASE_EVENT_KEYS, 'discipline_case_events.payload')], 'created_at' => 'created_at'], ['case_id', 'id']),
            'case_documents' => new TableProjection('workforce_discipline_case_documents', ['document_id' => 'id', 'case_id' => 'case_id', 'kind' => 'kind', 'purpose' => 'purpose',
                'origin' => 'origin', 'generated_document_id' => 'generated_document_id', 'template_code' => 'template_code', 'template_version' => 'template_version',
                'decision_version' => 'decision_version', 'name' => 'name', 'mime' => 'mime', 'size' => 'size', 'sha256' => 'sha256', 'scan_engine' => 'scan_engine',
                'uploaded_by' => ['uploaded_by', $user], 'file' => $file(0), 'file_status' => $file(1), 'created_at' => 'created_at'], ['case_id', 'id']),
            'sanctions' => new TableProjection('workforce_discipline_sanctions', ['sanction_id' => 'id', 'employee' => ['employee_id', $employee], 'case_id' => 'case_id',
                'code' => 'code', 'label' => 'label', 'decision_text' => 'decision_text', 'pronounced_on' => 'pronounced_on', 'pronounced_by' => ['pronounced_by', $user],
                'regulatory' => ['regulatory', fn ($v) => $json->keep(self::regulatory($v), self::REGULATORY_KEYS, 'discipline_sanctions.regulatory')], 'status' => 'status',
                'notification_mode' => 'notification_mode', 'notified_on' => 'notified_on', 'received_on' => 'received_on', 'notified_by' => ['notified_by', $user],
                'cancelled_at' => 'cancelled_at', 'cancelled_by' => ['cancelled_by', $user], 'cancel_category' => 'cancel_category', 'cancel_reason' => 'cancel_reason',
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['pronounced_on', 'id']),
            'rules' => new TableProjection('workforce_discipline_rules', ['rule_id' => 'id', 'natures' => ['natures', fn ($v) => $json->keep($v, ['*'], 'discipline_rules.natures')],
                'threshold' => 'threshold', 'window_days' => 'window_days', 'effective_from' => 'effective_from', 'active' => ['active', fn ($v) => $v ? 'yes' : 'no'], 'version' => 'version',
                'updated_by' => ['updated_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['effective_from', 'id']),
            'settings' => new TableProjection('workforce_discipline_settings', ['scale' => ['scale', fn ($v) => $json->keep($v, ['*.code', '*.label', '*.enabled'], 'discipline_settings.scale')],
                'scale_catalog_version_id' => 'scale_catalog_version_id', 'scale_confirmed_at' => 'scale_confirmed_at', 'scale_confirmed_by' => ['scale_confirmed_by', $user],
                'four_eyes' => ['four_eyes', fn ($v) => $v ? 'yes' : 'no'], 'automation_enabled' => ['automation_enabled', fn ($v) => $v ? 'yes' : 'no'],
                'automation_draft_warning' => ['automation_draft_warning', fn ($v) => $v ? 'yes' : 'no'],
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['id']),
        ];
    }

    /** ADR-966.19 — the letters generated for a procedure, linked by the procedure itself (never by the letter's name) */
    private static function letterClaims(Company $c): \Generator
    {
        $q = DB::table('workforce_discipline_case_documents as d')->join('workforce_discipline_cases as k', 'k.id', '=', 'd.case_id')
            ->where('d.company_id', $c->id)->whereNotNull('d.generated_document_id')->orderBy('d.id');
        foreach ($q->get(['d.generated_document_id', 'k.employee_id']) as $d) {
            yield DocumentClaim::of('generated_documents', (int) $d->generated_document_id, (int) $d->employee_id);
        }
    }
}
