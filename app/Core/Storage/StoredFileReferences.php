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
    /** table => path column */
    public const SOURCES = [
        'member_documents' => 'file_path',
        'company_documents' => 'file_path',
        'document_versions' => 'file_path',
        'generated_documents' => 'file_path',
        'workforce_absence_documents' => 'path',
        'workforce_expenses' => 'receipt_path',
    ];

    public static function count(string $path): int
    {
        $n = 0;
        foreach (self::SOURCES as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $n += DB::table($table)->where($column, $path)->count();
            }
        }

        return $n;
    }
}
