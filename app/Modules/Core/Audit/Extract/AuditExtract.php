<?php

namespace App\Modules\Core\Audit\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/** P1a — the company's audit trail (never the IP address nor the user agent : technical connection data of people). */
final class AuditExtract implements DataExtractProvider
{
    private const COLUMNS = ['date', 'action', 'actor_type', 'actor_id', 'target_type', 'target_id', 'severity'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.audit:audit', scope: 'company', order: 80, format: 'csv', paths: ['audit/company_audit_log.csv'], columns: self::COLUMNS,
            sensitivity: 'personal', tables: ['company_audit_logs'], temporal: 'created_at', permission: 'audit.view', // ADR-982 (O1) : the journal screen (the archive is narrower : no IP, agent, diff)
            // P1c-4 (ADR-966.30) — WHO did WHAT, WHEN, on WHICH record is exported ; the free detail of each action is not : every
            // module writes it without classification and it may copy a value of a closed domain (a salary, a health reason)
            sourceColumns: ['company_audit_logs' => ['company_id', 'created_at', 'action', 'actor_type', 'actor_id', 'target_type', 'target_id', 'severity']],
            excludedColumns: ['company_audit_logs' => ['id' => 'technical id', 'correlation_id' => 'technical : groups the entries of one request',
                'ip_address' => 'individual : technical connection data of a person (an individual extraction, never a company archive)',
                'user_agent' => 'individual : technical connection data of a person (an individual extraction, never a company archive)']
                + array_fill_keys(['diff_before', 'diff_after', 'metadata'], 'definitive : unclassified detail written freely by every module — it may copy a value of a closed domain (pay, health, discipline) and would bypass that domain\'s restrictions ; the record itself is exported by its own domain')],
            // P1c-3 (ADR-966.27) — severity is an open vocabulary of the callers (info, notice, warning, error, critical…), not an enum ;
            // a target may be several records (« 6606,6607 »)
            columnTypes: ['date' => 'datetime_utc', 'action,actor_type,severity' => 'code', 'actor_id' => 'integer?', 'target_type' => 'code?', 'target_id' => 'identifier_list?'],
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('audit/company_audit_log.csv', 'audit', self::COLUMNS, self::rows($c)))];
    }

    private static function rows(Company $company): \Generator
    {
        foreach (DB::table('company_audit_logs')->where('company_id', $company->id)->orderBy('created_at')->cursor() as $a) {
            yield ['date' => (string) $a->created_at, 'action' => $a->action, 'actor_type' => $a->actor_type, 'actor_id' => $a->actor_id,
                'target_type' => $a->target_type, 'target_id' => $a->target_id, 'severity' => $a->severity];
        }
    }
}
