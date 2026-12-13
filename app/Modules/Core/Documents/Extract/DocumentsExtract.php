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
 * ADR-974.7 (P1c-5.8) — the HISTORICAL versions too (document_versions) : each is a copy of its parent (every restriction
 * of the parent's domain, a deleted parent leaving it of unknown origin), receivable only under OP_VERSIONS as every subject
 * it concerns (VersionAccess), delivered only with a recorded SHA-256 verified — with the recorded size — on the bytes
 * actually copied, under documents/versions/<parent kind>/<parent id>/v<number>-<name>, never in place of the current file.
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
            paths: ['documents/index.csv', 'documents/personnel/*', 'documents/company/*', 'documents/generated/*', 'documents/payslips/*', 'documents/versions/*'],
            columns: ['kind', 'id', 'file', 'status'], sensitivity: 'confidential', tables: [...array_keys(self::SOURCES), 'document_versions', 'stored_files'], withFiles: true,
            schemaVersion: 2, // ADR-974.7 : kind « document_version », statuses integrity_unverifiable and version_numbering_conflict
            // P1c-3 (ADR-966.27) — « file » is the archive path of the copy (empty when not included : « status » says why)
            columnTypes: ['kind' => 'enum:'.implode('|', [...array_column(self::SOURCES, 'kind'), 'document_version']), 'id' => 'integer', 'file' => 'identifier?',
                'status' => 'enum:'.implode('|', \App\Core\DataExtract\FileInclusion::STATUSES)],
            // P1c-4 (ADR-966.30) — this dataset delivers the FILES (current version) ; every other column is decided by the metadata datasets
            sourceColumns: [
                'member_documents' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256', 'parent_document_id'],
                'company_documents' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256'],
                'generated_documents' => ['id', 'company_id', 'file_path', 'member_document_id'],
                'published_payslips' => ['id', 'company_id', 'file_path', 'file_name', 'file_sha256', 'superseded_at', 'revoked_at'],
                'document_versions' => ['id', 'company_id', 'documentable_type', 'documentable_id', 'subject_type', 'subject_id', 'version_no', 'file_path', 'file_name', 'file_size_bytes', 'file_sha256', 'metadata'],
                'stored_files' => ['disk', 'path_hash', 'company_id'],
            ],
            excludedColumns: [
                'member_documents' => array_fill_keys(['document_subject_type', 'document_subject_id', 'relation_type', 'generation_snapshot', 'user_id', 'document_type_id', 'file_size_bytes', 'mime_type', 'uploaded_by', 'expires_at', 'published_state', 'ocr_text', 'ai_analysis', 'ai_insights', 'ai_suggestions', 'ai_status', 'created_at', 'updated_at', 'origin_employee_id', 'previous_user_id'], 'decided by core.documents:document_details'),
                'company_documents' => array_fill_keys(['document_type_id', 'file_size_bytes', 'mime_type', 'uploaded_by', 'expires_at', 'published_state', 'ocr_text', 'ai_analysis', 'ai_insights', 'ai_status', 'created_at', 'updated_at'], 'decided by core.documents:document_details'),
                'generated_documents' => array_fill_keys(['document_template_id', 'template_version', 'subject_type', 'subject_id', 'generated_by', 'generated_at', 'file_size_bytes', 'generation_snapshot', 'signature_status', 'signature_provider', 'signature_metadata', 'signed_at', 'idempotency_key', 'metadata', 'created_at', 'updated_at'], 'decided by core.documents:document_details'),
                'document_versions' => array_fill_keys(['member_document_id', 'mime_type', 'source', 'uploaded_by', 'created_at'], 'decided by core.documents:document_details'),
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
        // ADR-974.7 — a historical version is a copy of its parent ; the people it concerns (its historical subject too,
        // for a folded version) are declared for the « never about the recipient » rule ; an unprovable provenance : unknown
        // what this run reads (parents, fold histories, subjects' existence, a person's HR records) is reused for this run only
        $memo = new \ArrayObject;
        foreach (DB::table('document_versions')->where('company_id', $c->id)->orderBy('id')->cursor() as $v) {
            $parent = VersionAccess::PARENTS[$v->documentable_type ?? ''] ?? null;
            $people = $parent === null ? null : VersionAccess::employees($c, $v, $memo);
            if ($parent === null || $people === null) {
                yield DocumentClaim::unprovable('document_versions', (int) $v->id);

                continue;
            }
            yield DocumentClaim::copy('document_versions', (int) $v->id, $parent, (int) $v->documentable_id);
            foreach ($people as $employee) {
                yield DocumentClaim::of('document_versions', (int) $v->id, $employee);
            }
        }
    }

    /**
     * ADR-974.7 — may the recipient receive this historical version ? Its own access rule (OP_VERSIONS, every subject it
     * concerns) FIRST, then the document gate (which records it as delivered, re-checked at download). Shared with the
     * metadata dataset : an unauthorised version is absent everywhere.
     */
    public static function versionRefusal(Company $company, ExtractSink $sink, object $version): ?string
    {
        $holder = $sink->holderId ? \App\Core\Models\User::find($sink->holderId) : null;
        $refusal = VersionAccess::refusal($company, $holder, $version);

        return $refusal !== null ? (isset(self::WITHHELD[$refusal]) ? $refusal : ExposurePolicy::DENIED) : self::refusal($company, $sink, 'document_versions', (int) $version->id);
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
        $versions = self::versions($company, $sink, $files, $index, $withheld);
        $sink->csv('documents/index.csv', 'documents', ['kind', 'id', 'file', 'status'], $index);
        $files->declare('documents', 'document file', 'documents/index.csv');
        $versions->declare('document_versions', 'historical document version', 'documents/index.csv');
        // a decided withholding : a declared exclusion, never « partial ». ADR-966.25 : one generic line, no count and no
        // reason — a count per reason could reveal that a confidential file exists (a procedure, a medical certificate)
        if ($withheld !== []) {
            $sink->exclude('document files and their metadata', self::WITHHELD_GENERIC, 'documents_withheld');
        }
    }

    /**
     * ADR-974.7 — the historical versions, each validated on its own : access (versionRefusal), identity (one number per
     * version of a document : two under one number → version_numbering_conflict, a gap is fine), a recorded SHA-256
     * (absent → integrity_unverifiable : a hash computed today proves nothing of the past), then FileInclusion's rule
     * (canonical path, no link, tenant ownership, budget, digest AND size verified on the bytes actually copied). The same
     * file already delivered (the current document, another version) is pointed to only when THIS version's recorded
     * digest and size match the delivered bytes. Archive names are unique : a collision takes the version id, never an
     * overwrite ; the version number is never changed.
     */
    private static function versions(Company $company, ExtractSink $sink, FileInclusion $current, array &$index, array &$withheld): FileInclusion
    {
        $files = new FileInclusion($sink, $company->id, self::CONVENTIONS);
        $ambiguous = DB::table('document_versions')->where('company_id', $company->id)->select(['documentable_type', 'documentable_id', 'version_no'])
            ->groupBy('documentable_type', 'documentable_id', 'version_no')->havingRaw('count(*) > 1')->get()
            ->mapWithKeys(fn ($r) => [$r->documentable_type.'#'.$r->documentable_id.'#'.$r->version_no => true])->all();
        $used = [];
        $q = DB::table('document_versions')->where('company_id', $company->id);
        foreach (\App\Core\DataExtract\KeysetCursor::batches($q, [['column' => 'document_versions.id', 'field' => 'id', 'unique' => true]], 500) as $batch) {
            $files->prefetch($batch->pluck('file_path'));
            foreach ($batch as $v) {
                if (($refusal = self::versionRefusal($company, $sink, $v)) !== null) {
                    $withheld[$refusal] = ($withheld[$refusal] ?? 0) + 1;

                    continue;
                }
                $sha = is_string($v->file_sha256) && preg_match('/^[0-9a-f]{64}$/i', $v->file_sha256) ? strtolower($v->file_sha256) : null;
                $bytes = $v->file_size_bytes === null ? null : (int) $v->file_size_bytes;
                $name = Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $v->file_name ?: basename((string) $v->file_path)), 120, '');
                $target = 'documents/versions/'.$v->documentable_type.'/'.(int) $v->documentable_id.'/v'.(int) $v->version_no.'-'.$name;
                if (isset($used[$target])) { // unreachable today (a duplicate number is refused) : kept against a change of the naming
                    $target = 'documents/versions/'.$v->documentable_type.'/'.(int) $v->documentable_id.'/v'.(int) $v->version_no.'-'.(int) $v->id.'-'.$name;
                }
                $used[$target] = true;
                $copy = $sha === null || ! is_string($v->file_path) ? null : ($current->deliveredCopy($v->file_path) ?? $files->deliveredCopy($v->file_path));
                if (isset($ambiguous[$v->documentable_type.'#'.$v->documentable_id.'#'.$v->version_no])) {
                    $status = $files->withhold(FileInclusion::AMBIGUOUS);
                } elseif (! is_string($v->file_path) || $v->file_path === '') {
                    $status = $files->withhold(FileInclusion::MISSING);
                } elseif ($copy !== null) {
                    // the same bytes are already in the archive : this version's OWN record must match them
                    $status = hash_equals($copy['sha256'], $sha) && ($bytes === null || $bytes === $copy['bytes']) ? $files->includedAgain() : $files->altered();
                    $target = $copy['target'];
                } else {
                    $status = $files->include($v->file_path, $sha, $target, $bytes, true); // no recorded SHA-256 : integrity_unverifiable, nothing read
                }
                $file = $status === FileInclusion::INCLUDED ? $target : '';
                $index[] = ['kind' => 'document_version', 'id' => (int) $v->id, 'file' => $file, 'status' => $status];
                $sink->deliveries['document_versions'][(int) $v->id] = ['path' => $file, 'status' => $status];
            }
        }

        return $files;
    }
}
