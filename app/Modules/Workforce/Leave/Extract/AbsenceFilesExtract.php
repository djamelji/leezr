<?php

namespace App\Modules\Workforce\Leave\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7d (ADR-966.14) — the absence file, SENSITIVE (health) : closed by default. Permission workforce.leave_manage on the
 * whole company's leave (perimeter 'leave'), as the application requires to read the documents' CONTENT
 * (AbsenceFileService::canReadDocuments) and the stoppage. The reason, stoppage and justification state of the requests,
 * the documents (shipped) and their review, the file's history with its « visible to the employee » flag.
 */
final class AbsenceFilesExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const DETAILS = ['request_id', 'employee', 'reason', 'stoppage', 'metadata'];

    private const EVENT_KEYS = ['authorization', 'justification', 'due', 'during_module_interruption', 'notified', 'reason', 'extension_id', 'to', 'keys', 'verdict', 'document_id'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '', fn () => ['', '']);

        return [new DatasetDefinition(key: 'workforce_leave:absence_files', scope: 'business_perimeter', order: 480, format: 'csv',
            paths: ['workforce/leave/absence_details.csv', ...array_map(fn ($f) => "workforce/leave/absence_$f.csv", array_keys($p)), 'workforce/leave/absence_files/*'],
            columns: array_values(array_unique(array_merge(self::DETAILS, ...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'sensitive',
            permission: 'workforce.leave_manage', perimeter: WorkforceAccess::perimeter('leave'), withFiles: true,
            // P1c-4 (ADR-966.30) — the reason, stoppage and justification state of the requests are read HERE (absence_details.csv)
            tables: [...array_map(fn ($x) => $x->table, array_values($p)), 'workforce_leave_requests'],
            // P1c-3 (ADR-966.27) — schema 2 : events.visible_to_employee is yes / no (it was the raw 0 / 1)
            schemaVersion: 2,
            columnTypes: ['request_id,document_id' => 'integer', 'employee' => 'identifier', 'reason' => 'text?', 'stoppage,metadata,payload' => 'json?', 'kind,event' => 'code', 'actor_kind' => 'code?',
                'name,reviewed_by,uploaded_by,comment,actor,review_reason' => 'text?', 'mime' => 'mime?', 'size' => 'bytes?', 'scan_engine,review_status,file_status' => 'code?',
                'file' => 'identifier?', 'visible_to_employee' => 'boolean', 'reviewed_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'request_id' => 'workforce/leave/requests.csv#request_id'],
            sourceColumns: array_combine(array_map(fn ($x) => $x->table, array_values($p)), array_map(fn ($x) => $x->sources(), array_values($p)))
                + ['workforce_leave_requests' => ['id', 'employee_id', 'date_from', 'reason', 'stoppage', 'metadata']],
            excludedColumns: ['workforce_absence_documents' => self::TENANT, 'workforce_absence_events' => self::TENANT + ['id' => 'technical id'],
                'workforce_leave_requests' => self::TENANT + array_fill_keys(['leave_type_id', 'date_to', 'start_time', 'end_time', 'days_count_hundredths', 'hours_count_hundredths', 'status',
                    'reviewer_id', 'review_note', 'reviewed_at', 'consumed_at', 'ledger_correlation_id', 'created_at', 'updated_at', 'lock_version', 'authorization_status', 'justification_status',
                    'justification_due_at', 'justification_reminded_at', 'justification_late_at', 'extends_leave_request_id'], 'decided by workforce_leave:leave_requests (workforce/leave/requests.csv)')],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $employee = fn ($v) => $employees[$v] ?? '';
        $json = new JsonProjection;
        $sink->csv('workforce/leave/absence_details.csv', 'leave_absence_details', self::DETAILS, (function () use ($id, $employee, $json) {
            foreach (DB::table('workforce_leave_requests')->where('company_id', $id)->where(fn ($q) => $q->whereNotNull('reason')->orWhereNotNull('stoppage')->orWhereNotNull('metadata'))
                ->orderBy('date_from')->orderBy('id')->cursor() as $r) {
                yield ['request_id' => $r->id, 'employee' => $employee($r->employee_id), 'reason' => (string) $r->reason,
                    'stoppage' => $json->keep($r->stoppage, ['return_date', 'accident_date', 'accident_time', 'accident_place', 'circumstances', 'witness', 'employer_informed_at', 'formalities'],
                        'leave_requests.stoppage'),
                    'metadata' => $json->keep($r->metadata, ['absence_state', 'justification', 'origin', 'reference_version_id'], 'leave_requests.metadata')];
            }
        })());
        $files = new FileInclusion($sink, $id, ['absences/{company}/']);
        $shipped = [];
        $ship = function (?string $path, int $docId) use ($files, &$shipped): array {
            if (! $path) {
                return ['', ''];
            }
            if (! isset($shipped[$path])) {
                $target = "workforce/leave/absence_files/{$docId}_".basename($path);
                $state = $files->include($path, null, $target);
                $shipped[$path] = [$state === FileInclusion::INCLUDED ? $target : '', $state];
            }

            return $shipped[$path];
        };
        foreach (self::projections($json, $employee, fn ($v) => $names[$v] ?? '', $ship) as $file => $x) {
            $sink->csv("workforce/leave/absence_$file.csv", "leave_absence_$file", $x->columns(), $x->rows($id));
        }
        $files->declare('absence_files', 'absence document', 'workforce/leave/absence_documents.csv');
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user, callable $ship): array
    {
        $file = fn (int $i) => ['path', fn ($v, $row) => $ship($v, (int) $row->id)[$i], ['id']];

        return [
            'documents' => new TableProjection('workforce_absence_documents', ['document_id' => 'id', 'request_id' => 'leave_request_id', 'employee' => ['employee_id', $employee],
                'kind' => 'kind', 'name' => 'name', 'mime' => 'mime', 'size' => 'size', 'scan_engine' => 'engine', 'review_status' => 'review_status', 'review_reason' => 'review_reason',
                'reviewed_by' => ['reviewed_by', $user], 'reviewed_at' => 'reviewed_at', 'uploaded_by' => ['uploaded_by', $user], 'comment' => 'comment',
                'file' => $file(0), 'file_status' => $file(1), 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['leave_request_id', 'id']),
            'events' => new TableProjection('workforce_absence_events', ['request_id' => 'leave_request_id', 'event' => 'event', 'actor' => ['actor_id', $user], 'actor_kind' => 'actor_kind',
                'payload' => ['payload', fn ($v) => $json->keep($v, self::EVENT_KEYS, 'absence_events.payload')], 'visible_to_employee' => ['visible_to_employee', fn ($v) => $v ? 'yes' : 'no'], // P1c-3 : yes / no (was 0 / 1)
                'created_at' => 'created_at'], ['leave_request_id', 'id']),
        ];
    }
}
