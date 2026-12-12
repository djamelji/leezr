<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\DocumentClaim;
use App\Core\DataExtract\DocumentGate;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P1a — current version of every stored document of the company, within the size budget ; the rest is listed, never dropped silently.
 * P1c-1 (ADR-966.19) — a document never loses the restrictions of the domain that produced it : each file is delivered only
 * when the recipient may receive it under EVERY dataset that claims it (DocumentGate) ; a file nobody claims is of unknown
 * origin and withheld. A withheld file is absent from documents/index.csv and from the metadata (its name, subject or type
 * could reveal what it is) : the manifest only counts the withheld files by reason, as declared exclusions.
 * This dataset claims what the document domain itself owns : the company's own documents, and the COPIES it makes (the
 * vault copy of a generated document, a document derived from a parent document), which carry their original's claims.
 */
final class DocumentsExtract implements DataExtractProvider
{
    /** where the document producers write (tenant segment at a fixed position) — the proof of ownership of an unregistered file */
    private const CONVENTIONS = ['documents/{company}/', 'documents/generated/{company}/', 'payslip-imports/{company}/', 'payslips/{company}/'];

    private const SOURCES = [
        'member_documents' => ['dir' => 'documents/personnel', 'name' => 'file_name', 'kind' => 'personal_document'],
        'company_documents' => ['dir' => 'documents/company', 'name' => 'file_name', 'kind' => 'company_document'],
        'generated_documents' => ['dir' => 'documents/generated', 'name' => null, 'kind' => 'generated_document'],
        'published_payslips' => ['dir' => 'documents/payslips', 'name' => 'file_name', 'kind' => 'payslip'],
    ];

    public const WITHHELD_GENERIC = 'withheld : their domain is not opened to this recipient, or their origin cannot be proven';

    /** what the manifest says of withheld files — never which domain, never which person */
    private const WITHHELD = [
        DocumentGate::UNKNOWN => 'origin_unknown : no module vouches for where these documents come from',
        ExposurePolicy::LOCKED => 'locked_by_policy : their domain\'s data is not opened by the owner\'s exposure policy',
        ExposurePolicy::PERIMETER => 'perimeter_denied : the recipient does not see the whole company in their domain',
        ExposurePolicy::DENIED => 'permission_denied : the recipient does not hold their domain\'s permission',
    ];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.documents:documents', scope: 'company', order: 90, format: 'files',
            paths: ['documents/index.csv', 'documents/personnel/*', 'documents/company/*', 'documents/generated/*', 'documents/payslips/*'],
            columns: ['kind', 'id', 'file', 'status'], sensitivity: 'confidential', tables: [...array_keys(self::SOURCES), 'stored_files'], withFiles: true,
            // P1c-3 (ADR-966.27) — « file » is the archive path of the copy (empty when not included : « status » says why)
            columnTypes: ['kind' => 'enum:'.implode('|', array_column(self::SOURCES, 'kind')), 'id' => 'integer', 'file' => 'identifier?',
                'status' => 'enum:'.implode('|', \App\Core\DataExtract\FileInclusion::STATUSES)],
            // P1c-4 (ADR-966.30) — this dataset delivers the FILES (current version) ; every other column is decided by the metadata datasets
            sourceColumns: [
                'member_documents' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256', 'parent_document_id'],
                'company_documents' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256'],
                'generated_documents' => ['id', 'company_id', 'file_path', 'member_document_id'],
                'published_payslips' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256', 'superseded_at', 'revoked_at'],
                'stored_files' => ['disk', 'path_hash', 'company_id'],
            ],
            excludedColumns: [
                'member_documents' => array_fill_keys(['document_subject_type', 'document_subject_id', 'relation_type', 'generation_snapshot', 'user_id', 'document_type_id', 'file_size_bytes', 'mime_type', 'uploaded_by', 'expires_at', 'published_state', 'ocr_text', 'ai_analysis', 'ai_insights', 'ai_suggestions', 'ai_status', 'created_at', 'updated_at', 'origin_employee_id', 'previous_user_id'], 'decided by core.documents:document_details'),
                'company_documents' => array_fill_keys(['document_type_id', 'file_size_bytes', 'mime_type', 'uploaded_by', 'expires_at', 'published_state', 'ocr_text', 'ai_analysis', 'ai_insights', 'ai_status', 'created_at', 'updated_at'], 'decided by core.documents:document_details'),
                'generated_documents' => array_fill_keys(['document_template_id', 'template_version', 'subject_type', 'subject_id', 'generated_by', 'generated_at', 'file_size_bytes', 'generation_snapshot', 'signature_status', 'signature_provider', 'signature_metadata', 'signed_at', 'idempotency_key', 'metadata', 'created_at', 'updated_at'], 'decided by core.documents:document_details'),
                'published_payslips' => array_fill_keys(['document_subject_type', 'document_subject_id', 'period', 'file_size_bytes', 'source', 'source_item_id', 'version_no', 'revoked_by', 'revoke_reason', 'created_by', 'created_at'], 'decided by core.documents:payslip_imports'),
                'stored_files' => array_fill_keys(['id', 'path', 'size_bytes', 'sha256', 'category', 'purpose', 'counts_quota', 'quota_exclusion', 'temporary', 'status', 'reserved_until',
                    'released_at', 'source', 'created_at', 'updated_at'], 'technical : the storage engine\'s own register (quota, reservation, lifecycle) — each registered file is delivered by the dataset of its domain, its SHA-256 in the manifest'),
            ],
            documents: fn (Company $c) => self::claims($c),
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)), ...DocumentDetailsExtract::datasets(), ...PersonalFilesExtract::datasets()];
    }

    /** null : the document may be delivered to this archive ; otherwise the withholding reason (shared with the metadata) */
    public static function refusal(Company $company, ExtractSink $sink, string $source, int $id): ?string
    {
        $refusal = DocumentGate::for($company, $sink)->refusal($source, $id);

        return $refusal === null ? null : (isset(self::WITHHELD[$refusal]) ? $refusal : ExposurePolicy::DENIED);
    }

    /** the company's own documents, and the copies the document domain makes */
    private static function claims(Company $c): \Generator
    {
        foreach (DB::table('company_documents')->where('company_id', $c->id)->orderBy('id')->pluck('id') as $id) {
            yield DocumentClaim::of('company_documents', (int) $id);
        }
        foreach (DB::table('generated_documents')->where('company_id', $c->id)->whereNotNull('member_document_id')->orderBy('id')->get(['id', 'member_document_id']) as $g) {
            yield DocumentClaim::copy('member_documents', (int) $g->member_document_id, 'generated_documents', (int) $g->id);
        }
        foreach (DB::table('member_documents')->where('company_id', $c->id)->whereNotNull('parent_document_id')->orderBy('id')->get(['id', 'parent_document_id']) as $m) {
            yield DocumentClaim::copy('member_documents', (int) $m->id, 'member_documents', (int) $m->parent_document_id);
        }
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $index = [];
        $withheld = [];
        $files = new FileInclusion($sink, $company->id, self::CONVENTIONS);
        foreach (self::SOURCES as $table => $src) {
            $q = DB::table($table)->where('company_id', $company->id)->whereNotNull('file_path');
            if ($table === 'published_payslips') {
                $q->whereNull('superseded_at')->whereNull('revoked_at');
            }
            // ADR-974 (P1c-5.3) : batches of 500 by id ; the registry owners of a batch are read at once (no query per document)
            foreach (\App\Core\DataExtract\KeysetCursor::batches($q, [['column' => "$table.id", 'field' => 'id', 'unique' => true]], 500) as $batch) {
                $files->prefetch($batch->pluck('file_path'));
                foreach ($batch as $d) {
                    if (($refusal = self::refusal($company, $sink, $table, (int) $d->id)) !== null) {
                        $withheld[$refusal] = ($withheld[$refusal] ?? 0) + 1;

                        continue;
                    }
                    $name = $src['name'] ? ($d->{$src['name']} ?: basename($d->file_path)) : basename($d->file_path);
                    $target = $src['dir'].'/'.$d->id.'_'.Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $name), 120, '');
                    // P1b-4 bis : ownership proven, bytes verified against the recorded SHA-256 on the copy the archive takes
                    $status = $files->include($d->file_path, $d->file_sha256 ?? null, $target);
                    $index[] = ['kind' => $src['kind'], 'id' => $d->id, 'file' => $status === FileInclusion::INCLUDED ? $target : '', 'status' => $status];
                }
            }
        }
        $sink->csv('documents/index.csv', 'documents', ['kind', 'id', 'file', 'status'], $index);
        $files->declare('documents', 'document file', 'documents/index.csv');
        // a decided withholding : a declared exclusion, never « partial ». ADR-966.25 : one generic line, no count and no
        // reason — a count per reason could reveal that a confidential file exists (a procedure, a medical certificate)
        if ($withheld !== []) {
            $sink->exclude('document files and their metadata', self::WITHHELD_GENERIC, 'documents_withheld');
        }
    }
}
