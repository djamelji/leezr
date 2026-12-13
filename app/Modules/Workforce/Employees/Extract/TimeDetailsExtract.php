<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-5a (ADR-966) — time beyond the yearly files of the historical archive : timesheet periods (totals, approval trail,
 * snapshot of the rules applied), day declarations (forfait jours), time policies and their assignments, time
 * regularisations, workload reviews, presence incidents and their history. The justification an employee gives for an
 * incident (free text, attached document) may reveal health : pending the owner's policy (P1b-7), declared, never exported.
 */
final class TimeDetailsExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const LOCK = ['lock_version' => 'technical optimistic-lock counter'];

    private const JUSTIFICATION = 'decided by workforce:presence_justifications (sensitive : may reveal health — closed unless the owner\'s exposure policy opens it)';

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $projections = self::projections(new JsonProjection, fn () => '', fn () => '');
        $excluded = [
            'workforce_timesheet_periods' => self::TENANT,
            'workforce_day_declarations' => self::TENANT + self::LOCK,
            'workforce_time_policies' => self::TENANT + self::LOCK,
            'workforce_presence_incidents' => self::TENANT + self::LOCK + ['dedupe_key' => 'technical duplicate guard', 'justification' => self::JUSTIFICATION,
                'justification_document' => self::JUSTIFICATION],
            'workforce_timesheet_lines' => self::TENANT,
        ];
        $tables = array_map(fn ($p) => $p->table, array_values($projections));

        return [
            new DatasetDefinition(key: 'workforce:time_details', scope: 'business_perimeter', order: 230, format: 'csv',
            paths: array_map(fn ($f) => "workforce/time/details/$f.csv", array_keys($projections)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($p) => $p->columns(), array_values($projections))))),
            sensitivity: 'personal', permission: 'workforce.view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('time'),
            tables: $tables,
            // P1c-3 (ADR-966.27) — schema 2 : policies.acts_tracking is yes / no (it was the raw 0 / 1). Instants as recorded (UTC) ; an
            // incident's expected start / end is the wall clock of its « timezone » (snapshot of the shift)
            // P1c-6 (ADR-980) — schema 3 : day_lines.source_snapshot
            schemaVersion: 3,
            columnTypes: ['period_id,declaration_id,policy_id,assignment_id,regularisation_id,review_id,incident_id,event_id,break_id,line_id' => 'integer', 'regularisations.csv#period_id' => 'integer?',
                'clock_in' => 'datetime_utc', 'clock_out,start_at,end_at' => 'datetime_utc?', 'source' => 'code?', 'tracking_mode,leave_type' => 'code?', 'day_fraction' => 'decimal?',
                'overtime_minutes,planned_minutes,leave_minutes,duration_minutes' => 'minutes?', 'is_leave_day,is_rest_day' => 'boolean', 'anomalies' => 'json?',
                'day_declarations.csv#policy_id' => 'integer?', 'scope_id,shift_id,time_entry_id,leave_request_id,payroll_run_id' => 'integer?',
                'employee' => 'identifier', 'period_start,period_end,date,effective_from,local_date,booked_on,review_date' => 'date', 'effective_to,period_from,period_to' => 'date?',
                'status,kind,mode,validation,geolocation,scope,workload,type,severity,event,actor_kind' => 'code', 'counting,substitution,scope_key,qualification,justification_kind' => 'code?',
                'from_status,to_status,from_type,to_type' => 'code?', 'name,reason' => 'text', 'policy_assignments.csv#reason' => 'text?',
                'total_worked_minutes,total_break_minutes,total_overtime_minutes,total_planned_minutes' => 'minutes', 'regularisations.csv#minutes' => 'minutes', 'minutes' => 'minutes?',
                'break_minutes,worked_minutes' => 'minutes?', 'total_worked_days' => 'decimal?', 'total_leave_days_hundredths' => 'hundredths', 'anomaly_count,geo_radius_m' => 'integer',
                'correction_delay_days' => 'integer?', 'start_time,end_time' => 'time?', 'timezone' => 'timezone?',
                'submitted_by,approved_by,rejected_by,locked_by,declared_by,decided_by,created_by,processed_by,reviewer,responsible,justified_by,actor' => 'text?',
                'approval_note,rejection_reason,note,decision_reason,geo_justification,processing_note,notes,actions' => 'text?',
                'rules_applied,metadata,channels,presence_rules,payload,source_snapshot' => 'json?', 'is_default,half_day_allowed,acts_tracking,rest_respected,balance_ok,fact_active,blocks_timesheet' => 'boolean',
                'expected_start,expected_end' => 'datetime_zoned?', 'from_at,to_at,proposed_clock_in,proposed_clock_out' => 'datetime_utc?', 'detected_at' => 'datetime_utc',
                'submitted_at,approved_at,rejected_at,locked_at,decided_at,processed_at,expected_at,observed_at,last_evaluated_at,resolved_at,justified_at' => 'datetime_utc?',
                'employee_reminded_at,manager_alerted_at,absence_alerted_at,escalated_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'policy_id' => 'workforce/time/details/policies.csv#policy_id',
                'regularisations.csv#period_id' => 'workforce/time/details/periods.csv#period_id', 'incident_events.csv#incident_id' => 'workforce/time/details/incidents.csv#incident_id',
                'breaks.csv#time_entry_id' => 'workforce/time/details/entries.csv#time_entry_id', 'incidents.csv#time_entry_id' => 'workforce/time/details/entries.csv#time_entry_id~',
                'day_lines.csv#period_id' => 'workforce/time/details/periods.csv#period_id'],
            sourceColumns: array_combine($tables, array_map(fn ($p) => $p->sources(), array_values($projections))),
            excludedColumns: array_combine($tables, array_map(fn ($t) => $excluded[$t] ?? self::TENANT, $tables)),
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)),
            // P1c-4 (ADR-966.30) — the justification an employee gave for a presence incident (free text, document) : it may reveal
            // health, so SENSITIVE — closed until the owner's exposure policy opens it, then for the rights the application requires
            // to read it (time_manage / presence_qualify, PresenceIncidentController::document) on the whole company's time ; never
            // the holder's own incidents (WorkforceAccess::canQualifyPresence : « never one's own »)
            new DatasetDefinition(key: 'workforce:presence_justifications', scope: 'business_perimeter', order: 235, format: 'csv',
                paths: ['workforce/time/details/presence_justifications.csv', 'workforce/time/details/presence_documents/*'], columns: self::JUSTIFICATION_COLUMNS,
                sensitivity: 'sensitive', permission: 'workforce.time_manage|workforce.presence_qualify', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('time'),
                selfScope: fn (Company $c, int $holder) => \App\Modules\Workforce\Discipline\Extract\DisciplineExtractSupport::selfEmployees($c, $holder), withFiles: true,
                tables: ['workforce_presence_incidents'], sourceColumns: ['workforce_presence_incidents' => ['id', 'employee_id', 'justification', 'justification_document']],
                excludedColumns: ['workforce_presence_incidents' => array_fill_keys(array_diff(self::INCIDENT_COLUMNS, ['id', 'employee_id', 'justification', 'justification_document']),
                    'decided by workforce:time_details (workforce/time/details/incidents.csv)')],
                columnTypes: ['incident_id' => 'integer', 'employee' => 'identifier', 'justification,document_name' => 'text?', 'document_mime' => 'mime?', 'document_size' => 'bytes?',
                    'document_file' => 'identifier?', 'document_file_status' => 'code?'],
                references: ['incident_id' => 'workforce/time/details/incidents.csv#incident_id', 'employee' => 'workforce/employees.csv#employee_number'],
                produce: fn (Company $c, ExtractSink $sink) => self::produceJustifications($c, $sink)),
        ];
    }

    private const INCIDENT_COLUMNS = ['id', 'company_id', 'employee_id', 'shift_id', 'time_entry_id', 'leave_request_id', 'local_date', 'dedupe_key', 'type', 'status', 'qualification', 'severity',
        'minutes', 'expected_start', 'expected_end', 'timezone', 'expected_at', 'observed_at', 'fact_active', 'blocks_timesheet', 'policy_snapshot', 'detected_at', 'last_evaluated_at', 'resolved_at',
        'responsible_user_id', 'justification_kind', 'justification', 'justification_document', 'proposed_clock_in', 'proposed_clock_out', 'justified_by_user_id', 'justified_at',
        'decision_reason', 'decided_by_user_id', 'decided_at', 'employee_reminded_at', 'manager_alerted_at', 'absence_alerted_at', 'escalated_at', 'lock_version', 'created_at', 'updated_at'];

    public const SOURCE_SNAPSHOT = ['time_entries.*.id', 'time_entries.*.clock_in', 'time_entries.*.clock_out', 'time_entries.*.worked_minutes', 'time_entries.*.break_minutes',
        'shifts.*.start_at', 'shifts.*.end_at', 'shifts.*.planned_minutes', 'leave_requests.*.type_code', 'leave_requests.*.days_hundredths'];

    public const SOURCE_SNAPSHOT_EXCLUDED = ['shifts.*.id', 'shifts.*.template_name', 'leave_requests.*.id'];

    private const JUSTIFICATION_COLUMNS = ['incident_id', 'employee', 'justification', 'document_name', 'document_mime', 'document_size', 'document_file', 'document_file_status'];

    private static function produceJustifications(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $self = \App\Modules\Workforce\Discipline\Extract\DisciplineExtractSupport::selfEmployees($company, $sink->holderId);
        $files = new \App\Core\DataExtract\FileInclusion($sink, $id, ['presence/{company}/']);
        $sink->csv('workforce/time/details/presence_justifications.csv', 'time_presence_justifications', self::JUSTIFICATION_COLUMNS, (function () use ($id, $employees, $self, $files) {
            $q = DB::table('workforce_presence_incidents')->where('company_id', $id)->whereNotIn('employee_id', $self ?: [0])
                ->where(fn ($w) => $w->whereNotNull('justification')->orWhereNotNull('justification_document'))->orderBy('local_date')->orderBy('id');
            foreach ($q->cursor() as $i) {
                $doc = json_decode((string) $i->justification_document, true) ?: [];
                [$file, $state] = ['', ''];
                if (! empty($doc['path'])) {
                    $target = "workforce/time/details/presence_documents/{$i->id}_".\Illuminate\Support\Str::limit(preg_replace('/[^\w.\- ]+/u', '_', (string) ($doc['name'] ?? basename($doc['path']))), 120, '');
                    $state = $files->include($doc['path'], $doc['sha256'] ?? null, $target);
                    $file = $state === \App\Core\DataExtract\FileInclusion::INCLUDED ? $target : '';
                }
                yield ['incident_id' => $i->id, 'employee' => $employees[$i->employee_id] ?? '', 'justification' => $i->justification, 'document_name' => $doc['name'] ?? '',
                    'document_mime' => $doc['mime'] ?? '', 'document_size' => $doc['size'] ?? '', 'document_file' => $file, 'document_file_status' => $state];
            }
        })());
        $files->declare('presence_documents', 'presence justification document', 'workforce/time/details/presence_justifications.csv');
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $json = new JsonProjection;
        foreach (self::projections($json, fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '') as $file => $p) {
            $sink->csv("workforce/time/details/$file.csv", "time_$file", $p->columns(), $p->rows($id));
        }
        $withheld = DB::table('workforce_presence_incidents')->where('company_id', $id)
            ->where(fn ($q) => $q->whereNotNull('justification')->orWhereNotNull('justification_document'))->count();
        if ($withheld) {
            $sink->exclude(':count presence incident justification(s)', 'in workforce:presence_justifications (sensitive : may reveal health, closed unless the owner\'s exposure policy opens it)', 'presence_justifications', ['count' => $withheld]);
        }
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user): array
    {
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $t = fn (string $table, array $map, array $order = ['id']) => new TableProjection($table, $map, $order);
        $keep = fn (string $label, array $keys, array $excluded = []) => fn ($v) => $json->keep($v, $keys, $label, $excluded);

        return [
            'periods' => $t('workforce_timesheet_periods', ['period_id' => 'id', 'employee' => ['employee_id', $employee], 'period_start' => 'period_start', 'period_end' => 'period_end',
                'status' => 'status', 'counting' => 'counting', 'total_worked_minutes' => 'total_worked_minutes', 'total_worked_days' => 'total_worked_days',
                'total_break_minutes' => 'total_break_minutes', 'total_overtime_minutes' => 'total_overtime_minutes', 'total_planned_minutes' => 'total_planned_minutes',
                'total_leave_days_hundredths' => 'total_leave_days_hundredths', 'anomaly_count' => 'anomaly_count', 'submitted_by' => ['submitted_by', $user], 'submitted_at' => 'submitted_at',
                'approved_by' => ['approved_by', $user], 'approved_at' => 'approved_at', 'approval_note' => 'approval_note', 'rejected_by' => ['rejected_by', $user],
                'rejected_at' => 'rejected_at', 'rejection_reason' => 'rejection_reason', 'locked_by' => ['locked_by', $user], 'locked_at' => 'locked_at',
                'rules_applied' => ['policy_snapshot', $keep('workforce_timesheet_periods.policy_snapshot', ['domain', 'policies', 'snapshot_at', 'workforce_rules'], ['company_id'])],
                'metadata' => ['metadata', $keep('workforce_timesheet_periods.metadata', [])], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['period_start', 'id']),
            'day_declarations' => $t('workforce_day_declarations', ['declaration_id' => 'id', 'employee' => ['employee_id', $employee], 'date' => 'date', 'kind' => 'kind',
                'start_time' => 'start_time', 'end_time' => 'end_time', 'break_minutes' => 'break_minutes', 'worked_minutes' => 'worked_minutes', 'counting' => 'counting', 'note' => 'note',
                'status' => 'status', 'policy_id' => 'policy_id', 'declared_by' => ['declared_by', $user], 'decided_by' => ['decided_by', $user], 'decided_at' => 'decided_at',
                'decision_reason' => 'decision_reason', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['date', 'id']),
            'policies' => $t('workforce_time_policies', ['policy_id' => 'id', 'name' => 'name', 'is_default' => ['is_default', $yes], 'mode' => 'mode', 'acts_tracking' => ['acts_tracking', $yes], // P1c-3 : yes / no like every boolean (was 0 / 1)
                'substitution' => 'substitution', 'half_day_allowed' => ['half_day_allowed', $yes], 'validation' => 'validation', 'channels' => 'channels', 'geolocation' => 'geolocation',
                'geo_justification' => 'geo_justification', 'geo_radius_m' => 'geo_radius_m', 'correction_delay_days' => 'correction_delay_days', 'presence_rules' => 'presence_rules',
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'policy_assignments' => $t('workforce_time_policy_assignments', ['assignment_id' => 'id', 'scope' => 'scope', 'scope_id' => 'scope_id', 'scope_key' => 'scope_key',
                'policy_id' => 'policy_id', 'effective_from' => 'effective_from', 'effective_to' => 'effective_to', 'reason' => 'reason', 'created_by' => ['created_by', $user],
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'regularisations' => $t('workforce_time_regularizations', ['regularisation_id' => 'id', 'employee' => ['employee_id', $employee], 'local_date' => 'local_date',
                'period_id' => 'timesheet_period_id', 'kind' => 'kind', 'from_at' => 'from_at', 'to_at' => 'to_at', 'timezone' => 'timezone', 'minutes' => 'minutes', 'reason' => 'reason',
                'booked_on' => 'booked_on', 'status' => 'status', 'payroll_run_id' => 'payroll_run_id', 'processed_by' => ['processed_by', $user], 'processed_at' => 'processed_at',
                'processing_note' => 'processing_note', 'created_by' => ['created_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['local_date', 'id']),
            'workload_reviews' => $t('workforce_workload_reviews', ['review_id' => 'id', 'employee' => ['employee_id', $employee], 'review_date' => 'review_date', 'period_from' => 'period_from',
                'period_to' => 'period_to', 'workload' => 'workload', 'rest_respected' => ['rest_respected', $yes], 'balance_ok' => ['balance_ok', $yes], 'notes' => 'notes',
                'actions' => 'actions', 'reviewer' => ['reviewer_id', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['review_date', 'id']),
            'incidents' => $t('workforce_presence_incidents', ['incident_id' => 'id', 'employee' => ['employee_id', $employee], 'shift_id' => 'shift_id', 'time_entry_id' => 'time_entry_id',
                'leave_request_id' => 'leave_request_id', 'local_date' => 'local_date', 'type' => 'type', 'status' => 'status', 'qualification' => 'qualification', 'severity' => 'severity',
                'minutes' => 'minutes', 'expected_start' => 'expected_start', 'expected_end' => 'expected_end', 'timezone' => 'timezone', 'expected_at' => 'expected_at',
                'observed_at' => 'observed_at', 'fact_active' => ['fact_active', $yes], 'blocks_timesheet' => ['blocks_timesheet', $yes],
                'rules_applied' => ['policy_snapshot', $keep('workforce_presence_incidents.policy_snapshot', ['domain', 'policies', 'snapshot_at', 'workforce_rules'], ['company_id'])],
                'detected_at' => 'detected_at', 'last_evaluated_at' => 'last_evaluated_at', 'resolved_at' => 'resolved_at', 'responsible' => ['responsible_user_id', $user],
                'justification_kind' => 'justification_kind', 'proposed_clock_in' => 'proposed_clock_in', 'proposed_clock_out' => 'proposed_clock_out',
                'justified_by' => ['justified_by_user_id', $user], 'justified_at' => 'justified_at', 'decision_reason' => 'decision_reason', 'decided_by' => ['decided_by_user_id', $user],
                'decided_at' => 'decided_at', 'employee_reminded_at' => 'employee_reminded_at', 'manager_alerted_at' => 'manager_alerted_at', 'absence_alerted_at' => 'absence_alerted_at',
                'escalated_at' => 'escalated_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['local_date', 'id']),
            // P1c-4 (ADR-966.30) — the punches, breaks and computed day lines IN FULL, with their keys : the historical yearly files
            // (workforce:time, the M7 export format shared with the period export) keep their columns ; these files carry the rest
            'entries' => $t('workforce_time_entries', ['time_entry_id' => 'id', 'employee' => ['employee_id', $employee], 'date' => ['date', fn ($v) => $v === null ? null : substr((string) $v, 0, 10)], 'clock_in' => 'clock_in', 'clock_out' => 'clock_out',
                'status' => 'status', 'worked_minutes' => 'total_worked_minutes', 'break_minutes' => 'total_break_minutes', 'source' => 'source',
                'metadata' => ['metadata', $keep('workforce_time_entries.metadata', ['presence_incident_id', 'reason'], ['recorded_by'])], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['date', 'id']),
            'breaks' => $t('workforce_time_entry_breaks', ['break_id' => 'id', 'time_entry_id' => 'time_entry_id', 'start_at' => 'start_at', 'end_at' => 'end_at', 'type' => 'type',
                'duration_minutes' => 'duration_minutes', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['time_entry_id', 'id']),
            'day_lines' => $t('workforce_timesheet_lines', ['line_id' => 'id', 'period_id' => 'timesheet_period_id', 'employee' => ['employee_id', $employee], 'date' => ['date', fn ($v) => $v === null ? null : substr((string) $v, 0, 10)],
                'tracking_mode' => 'tracking_mode', 'day_fraction' => 'day_fraction', 'worked_minutes' => 'worked_minutes', 'break_minutes' => 'break_minutes',
                'overtime_minutes' => 'daily_overtime_minutes', 'planned_minutes' => 'planned_minutes', 'leave_minutes' => 'leave_minutes', 'leave_type' => 'leave_type_code',
                'is_leave_day' => ['is_leave_day', $yes], 'is_rest_day' => ['is_rest_day', $yes],
                'anomalies' => ['anomalies', $keep('workforce_timesheet_lines.anomalies', ['*.type', '*.details', '*.severity'])],
                'metadata' => ['metadata', $keep('workforce_timesheet_lines.metadata', ['break_paid', 'night_minutes', 'sunday_minutes', 'paid_break_minutes', 'weekly_overtime_minutes',
                    'break_included_in_worktime', 'weekly_overtime_details', 'declaration', 'holiday_name', 'night_window', 'overtime_basis', 'holiday_minutes', 'holiday_calendar'])],
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
                // P1c-6 (ADR-980) — what the day was computed from, as written : the punches by their id in entries.csv (this
                // dataset) ; the shifts and absences by their quantities and leave code only (the leave code is this line's own
                // leave_type) — their ids and the template's name belong to datasets with other rights (planning, leave)
                'source_snapshot' => ['source_snapshot', fn ($v) => $json->keep($v, self::SOURCE_SNAPSHOT, 'workforce_timesheet_lines.source_snapshot', self::SOURCE_SNAPSHOT_EXCLUDED)]], ['date', 'id']),
            'incident_events' => $t('workforce_presence_incident_events', ['event_id' => 'id', 'incident_id' => 'incident_id', 'event' => 'event', 'from_status' => 'from_status',
                'to_status' => 'to_status', 'from_type' => 'from_type', 'to_type' => 'to_type', 'actor_kind' => 'actor_kind', 'actor' => ['actor_user_id', $user],
                'payload' => ['payload', $keep('workforce_presence_incident_events.payload', ['minutes', 'rules', 'reason', 'message', 'kind', 'leave_type_id', 'document', 'qualification', 'action', 'time_entry_id', 'leave_request_id'])], 'created_at' => 'created_at'], ['created_at', 'id']),
        ];
    }
}
