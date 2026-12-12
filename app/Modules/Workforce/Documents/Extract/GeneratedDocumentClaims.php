<?php

namespace App\Modules\Workforce\Documents\Extract;

use App\Core\DataExtract\DocumentClaim;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1c-1 (ADR-966.19) — the generated documents a Workforce domain produces, read from the relations the producer
 * recorded (the document's subject, the template it was rendered from, producer metadata written by the server) — never
 * from a file name. Each claim names the person the document is about, so the dataset's « never about the recipient »
 * rule and perimeter apply to it.
 */
final class GeneratedDocumentClaims
{
    /** subject type → the table holding its employee (the person a generated document is about) */
    private const SUBJECT_OWNER = [
        'contract' => 'workforce_employment_contracts',
        'contract_amendment' => 'workforce_contract_amendments',
        'leave_request' => 'workforce_leave_requests',
        'payroll_line' => 'workforce_payroll_lines',
    ];

    /** every generated document whose subject is one of these types (optionally filtered on the row) */
    public static function bySubject(Company $c, array $subjectTypes, ?\Closure $filter = null): \Generator
    {
        $owners = [];
        foreach ($subjectTypes as $type) {
            if (isset(self::SUBJECT_OWNER[$type])) {
                $owners[$type] = DB::table(self::SUBJECT_OWNER[$type])->where('company_id', $c->id)->pluck('employee_id', 'id');
            }
        }
        $q = DB::table('generated_documents')->where('company_id', $c->id)->whereIn('subject_type', $subjectTypes)->orderBy('id');
        foreach ($q->cursor() as $d) {
            if ($filter !== null && ! $filter($d)) {
                continue;
            }
            $employee = $d->subject_type === 'employee' ? $d->subject_id : ($owners[$d->subject_type][$d->subject_id] ?? null);
            yield DocumentClaim::of('generated_documents', (int) $d->id, $employee === null ? null : (int) $employee);
        }
    }

    /** the kind of exit document a generated document is, as recorded by ExitDocumentService (null : not an exit document) */
    public static function exitKind(object $row): ?string
    {
        $meta = is_string($row->metadata ?? null) ? json_decode($row->metadata, true) : (array) ($row->metadata ?? []);

        return $meta['exit_document']['kind'] ?? null;
    }
}
