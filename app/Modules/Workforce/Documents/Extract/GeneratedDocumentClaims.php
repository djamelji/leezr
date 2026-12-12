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

    /**
     * ADR-966.25 — vault documents whose TYPE carries a Workforce domain's data by nature (a signed employment contract
     * writes the pay, a France Travail certificate the exit pay) : claimed by that domain whatever their links — a deleted
     * original (parent set to null) never leaves them ordinary personal papers.
     */
    public static function memberDocumentsOfType(Company $c, array $typeCodes): \Generator
    {
        $types = DB::table('document_types')->whereIn('code', $typeCodes)->pluck('id');
        $employees = DB::table('workforce_employees')->where('company_id', $c->id)->whereNotNull('user_id')->pluck('id', 'user_id');
        foreach (DB::table('member_documents')->where('company_id', $c->id)->whereIn('document_type_id', $types)->orderBy('id')->get(['id', 'user_id']) as $m) {
            $employee = $employees[$m->user_id] ?? null;
            yield DocumentClaim::of('member_documents', (int) $m->id, $employee === null ? null : (int) $employee);
        }
    }

    /** the claims of several sources, in order */
    public static function merge(iterable ...$sources): \Generator
    {
        foreach ($sources as $source) {
            yield from $source;
        }
    }

    /** @var \WeakMap<Company, list<array{id: int, employee: ?int, provenance: ?array}>>|null one pass per archive */
    private static ?\WeakMap $provenances = null;

    /**
     * ADR-966.22 — the generated documents whose template version renders variables of $datasetKey's domain (a custom
     * HR template writing the salary is the pay's, whatever its subject). Yielded by that dataset : its restrictions apply.
     */
    public static function byProvenance(Company $c, string $datasetKey): \Generator
    {
        foreach (self::provenances($c) as $row) {
            if ($row['provenance'] !== null && in_array($datasetKey, $row['provenance']['datasets'], true)) {
                yield DocumentClaim::of('generated_documents', $row['id'], $row['employee']);
            }
        }
    }

    /** ADR-966.22 — the generated documents whose content cannot be proven (template version gone, unknown variable) */
    public static function unprovable(Company $c): \Generator
    {
        foreach (self::provenances($c) as $row) {
            if (\App\Modules\Workforce\Documents\Provenance\TemplateProvenance::isUnknown($row['provenance'])) {
                yield DocumentClaim::unprovable('generated_documents', $row['id']);
            }
        }
    }

    /** @return list<array{id: int, employee: ?int, provenance: ?array}> */
    private static function provenances(Company $c): array
    {
        self::$provenances ??= new \WeakMap;
        if (isset(self::$provenances[$c])) {
            return self::$provenances[$c];
        }
        $owners = [];
        foreach (self::SUBJECT_OWNER as $type => $table) {
            $owners[$type] = DB::table($table)->where('company_id', $c->id)->pluck('employee_id', 'id');
        }
        $templates = DB::table('document_templates')->whereIn('id', DB::table('generated_documents')->where('company_id', $c->id)->select('document_template_id'))
            ->get(['id', 'version', 'header_html', 'body_html', 'footer_html'])->keyBy('id')->all();
        $rows = [];
        foreach (DB::table('generated_documents')->where('company_id', $c->id)->orderBy('id')->cursor() as $d) {
            $employee = $d->subject_type === 'employee' ? $d->subject_id : ($owners[$d->subject_type][$d->subject_id] ?? null);
            $rows[] = ['id' => (int) $d->id, 'employee' => $employee === null ? null : (int) $employee,
                'provenance' => \App\Modules\Workforce\Documents\Provenance\TemplateProvenance::of($d, $templates)];
        }

        return self::$provenances[$c] = $rows;
    }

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
