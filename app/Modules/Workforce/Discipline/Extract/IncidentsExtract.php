<?php

namespace App\Modules\Workforce\Discipline\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7c (ADR-966.13) — professional incidents (customer, safety, equipment, conduct, instruction : NOT work accidents),
 * SENSITIVE : closed by default ; permission workforce_incidents.view|review, the ones the application requires to read
 * every incident (DisciplineAccess::canView). Incidents (description, witnesses, the employee's summary, qualification),
 * their events and their documents (shipped, with the « communicable » flag). Never an incident about the person
 * receiving the archive (DisciplineExtractSupport).
 */
final class IncidentsExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const EVENT_KEYS = ['category', 'documents', 'text', 'outcome', 'reason', 'observations_seen', 'from'];

    public function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '', fn () => ['', '']);

        return [new DatasetDefinition(key: 'workforce_incidents:incidents', scope: 'company', order: 470, format: 'csv',
            paths: [...array_map(fn ($f) => "workforce/incidents/$f.csv", array_keys($p)), 'workforce/incidents/files/*'],
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'sensitive',
            permission: 'workforce_incidents.view|workforce_incidents.review', withFiles: true, selfScope: fn (Company $c, int $holder) => DisciplineExtractSupport::selfEmployees($c, $holder),
            tables: array_map(fn ($x) => $x->table, array_values($p)),
            sourceColumns: array_combine(array_map(fn ($x) => $x->table, array_values($p)), array_map(fn ($x) => $x->sources(), array_values($p))),
            // P1c-3 bis (ADR-966.27) — schema 2 : documents.communicable is yes / no (it was the raw 0 / 1)
            schemaVersion: 2,
            columnTypes: ['incident_id,document_id,size' => 'integer', 'employee' => 'identifier', 'category,status,event,actor_kind,side' => 'code', 'occurred_on,known_on' => 'date',
                'title,description,employee_summary,name' => 'text', 'declared_by,qualified_by,qualification_reason,actor,uploaded_by' => 'text?', 'witnesses,payload' => 'json?',
                'communicable' => 'boolean', 'mime' => 'mime?', 'scan_engine,file_status' => 'code?', 'file' => 'identifier?', 'events.csv#created_at' => 'datetime_utc',
                'qualified_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'events.csv#incident_id,documents.csv#incident_id' => 'workforce/incidents/incidents.csv#incident_id'],
            excludedColumns: [
                'workforce_work_incidents' => self::TENANT + ['lock_version' => 'technical optimistic-lock counter'],
                'workforce_work_incident_documents' => self::TENANT,
                'workforce_work_incident_events' => self::TENANT + ['id' => 'technical id'],
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        [$employee, $user] = DisciplineExtractSupport::resolvers($id);
        $self = DisciplineExtractSupport::selfEmployees($company, $sink->holderId);
        $selfIncidents = DB::table('workforce_work_incidents')->where('company_id', $id)->whereIn('employee_id', $self ?: [0])->pluck('id')->all();
        $files = new FileInclusion($sink, $id, ['work-incidents/{company}/']);
        $json = new JsonProjection;
        $where = [
            'incidents' => fn ($q) => $q->whereNotIn('employee_id', $self ?: [0]),
            'documents' => fn ($q) => $q->whereNotIn('incident_id', $selfIncidents ?: [0]),
            'events' => fn ($q) => $q->whereNotIn('incident_id', $selfIncidents ?: [0]),
        ];
        foreach (self::projections($json, $employee, $user, DisciplineExtractSupport::shipper($files, 'workforce/incidents/files')) as $file => $x) {
            $sink->csv("workforce/incidents/$file.csv", "incidents_$file", $x->columns(), $x->rows($id, $where[$file]));
        }
        $sink->exclude('professional incidents about the person receiving the archive', DisciplineExtractSupport::SELF_RULE, 'incidents_self');
        $files->declare('incident_files', 'incident document', 'workforce/incidents/documents.csv');
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user, callable $ship): array
    {
        $file = fn (int $i) => ['path', fn ($v, $row) => $ship($v, null, (int) $row->id)[$i], ['id']];

        return [
            'incidents' => new TableProjection('workforce_work_incidents', ['incident_id' => 'id', 'employee' => ['employee_id', $employee], 'category' => 'category',
                'occurred_on' => 'occurred_on', 'known_on' => 'known_on', 'title' => 'title', 'description' => 'description', 'employee_summary' => 'employee_summary',
                'witnesses' => ['witnesses', fn ($v) => $json->keep($v, ['*'], 'work_incidents.witnesses')], 'status' => 'status',
                'declared_by' => ['declared_by_user_id', $user], 'qualified_by' => ['qualified_by_user_id', $user], 'qualified_at' => 'qualified_at',
                'qualification_reason' => 'qualification_reason', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['occurred_on', 'id']),
            'events' => new TableProjection('workforce_work_incident_events', ['incident_id' => 'incident_id', 'event' => 'event', 'actor_kind' => 'actor_kind',
                'actor' => ['actor_user_id', $user], 'payload' => ['payload', fn ($v) => $json->keep($v, self::EVENT_KEYS, 'work_incident_events.payload')],
                'created_at' => 'created_at'], ['incident_id', 'id']),
            'documents' => new TableProjection('workforce_work_incident_documents', ['document_id' => 'id', 'incident_id' => 'incident_id', 'side' => 'side',
                'communicable' => ['communicable', fn ($v) => $v ? 'yes' : 'no'], 'name' => 'name', 'mime' => 'mime', 'size' => 'size', 'scan_engine' => 'scan_engine',
                'uploaded_by' => ['uploaded_by_user_id', $user], 'file' => $file(0), 'file_status' => $file(1), 'created_at' => 'created_at', 'updated_at' => 'updated_at'],
                ['incident_id', 'id']),
        ];
    }
}
