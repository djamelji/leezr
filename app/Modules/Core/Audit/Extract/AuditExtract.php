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
            sensitivity: 'personal', tables: ['company_audit_logs'], temporal: 'created_at',
            columnTypes: ['date' => 'datetime_second', 'action' => 'identifier', 'actor_type' => 'identifier', 'actor_id' => 'integer?',
                'target_type' => 'identifier?', 'target_id' => 'identifier?', 'severity' => 'enum:info|warning|critical'], // P1c-3 (ADR-966.27)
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
