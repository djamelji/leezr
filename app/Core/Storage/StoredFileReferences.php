<?php

namespace App\Core\Storage;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-963 — the business rows that still point to a physical file. A file is deleted physically (and uncounted) only
 * when none remains : deleting one business reference never removes a file another one still uses.
 * Each producer integrated with TenantStorage declares its referencing column here (5bis-2 adds the system ones).
 */
final class StoredFileReferences
{
    /** table.column holding a path */
    public const SOURCES = [
        'member_documents.file_path',
        'company_documents.file_path',
        'document_versions.file_path',
        'generated_documents.file_path',
        'workforce_absence_documents.path',
        'workforce_expenses.receipt_path',
        'workforce_signature_requests.signed_document_path',
        'workforce_discipline_case_documents.path',
        'workforce_work_incident_documents.path',
        'payslip_import_items.file_path',
        'payslip_import_items.source_file_path',
        'payslip_import_pages.source_file_path',
        'published_payslips.file_path',
        'workforce_dsn_declarations.file_path',
        'workforce_dsn_declarations.technical_receipt_path',
        'workforce_dsn_declarations.business_report_path',
        'workforce_dsn_gateway_returns.report_path', // M-D.2
        'workforce_dsn_gateway_returns.proof_path',
        'workforce_dpae_records.proof_path', // M-D.2
    ];

    /** table => JSON column whose content names paths (searched as text, escaped and unescaped slashes) */
    public const JSON_SOURCES = [
        'workforce_signature_requests' => 'metadata', // PAdES revisions : metadata.revisions[].path
        'workforce_presence_incidents' => 'justification_document', // {path, …}
        'workforce_leave_requests' => 'metadata', // lot 3 justification : metadata.justification.path
        'workforce_dsn_declarations' => 'gateway_metadata', // transmitted copy : target_path
    ];

    public static function count(string $path): int
    {
        $n = 0;
        foreach (self::SOURCES as $source) {
            [$table, $column] = explode('.', $source);
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $n += DB::table($table)->where($column, $path)->count();
            }
        }
        foreach (self::JSON_SOURCES as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                // pre-selected by the file name (a uuid : no slash to escape), then matched EXACTLY on the decoded JSON
                DB::table($table)->where($column, 'like', '%'.basename($path).'%')->pluck($column)
                    ->each(function ($json) use ($path, &$n) {
                        $n += self::inJson(json_decode((string) $json, true), $path) ? 1 : 0;
                    });
            }
        }

        return $n;
    }

    private static function inJson(mixed $node, string $path): bool
    {
        if (is_string($node)) {
            return $node === $path;
        }

        return is_array($node) && collect($node)->contains(fn ($v) => self::inJson($v, $path));
    }
}
