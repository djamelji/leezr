<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\DocumentClaim;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1c-1 (ADR-966.19) — the explicit classification of the files people DEPOSIT in the document vault (identity papers,
 * licences, certificates…), by their document type : the document domain owns these files and their types. Two
 * classification datasets — their files are delivered by core.documents:documents, they only carry the restrictions :
 *  - core.documents:personal_files : the ordinary personal papers (documents.view, the application's right to see them) ;
 *  - core.documents:protected_personal_files : medical certificate, criminal record, bank details, social security
 *    number — special or highly protected personal data : sensitive, closed by the exposure policy until the owner
 *    opens it (option A, decision D1).
 * A file without a document type is claimed by nobody : unknown origin, withheld. A type the company created itself is
 * an ordinary personal paper (explicit rule, not a default). Files produced by another domain (generated documents and
 * their vault copies, exit documents) are claimed by that domain, cumulatively.
 */
final class PersonalFilesExtract
{
    private const NOT_READ = ['document_subject_type', 'document_subject_id', 'relation_type', 'generation_snapshot', 'parent_document_id', 'company_id', 'user_id', 'file_path', 'file_name',
        'file_size_bytes', 'mime_type', 'file_sha256', 'uploaded_by', 'expires_at', 'published_state', 'ocr_text', 'ai_analysis', 'ai_insights', 'ai_suggestions', 'ai_status', 'created_at', 'updated_at',
        'origin_employee_id', 'previous_user_id'];

    public const PROTECTED_TYPES = ['medical_certificate', 'criminal_record', 'rib', 'social_security'];

    /**
     * ADR-982 (O1) — the identity card : the application shows another person's one only with documents.view_confidential,
     * workforce.sensitive_read or documents.manage (DocumentAccessPolicy, identity / financial) — it was classified as an
     * ordinary file (documents.view alone). Its own classification carries the application's rule ; not locked : the owner
     * keeps receiving it, any other recipient needs that same right.
     */
    public const IDENTITY_TYPES = ['id_card'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [
            self::classification('core.documents:personal_files', 'personal', fn (?string $code) => $code !== null && ! in_array($code, [...self::PROTECTED_TYPES, ...self::IDENTITY_TYPES], true)),
            self::classification('core.documents:identity_files', 'personal', fn (?string $code) => in_array($code, self::IDENTITY_TYPES, true), 'documents.view_confidential|workforce.sensitive_read|documents.manage'),
            self::classification('core.documents:protected_personal_files', 'sensitive', fn (?string $code) => in_array($code, self::PROTECTED_TYPES, true)),
        ];
    }

    private static function classification(string $key, string $sensitivity, \Closure $matches, string $permission = 'documents.view'): DatasetDefinition
    {
        return new DatasetDefinition(key: $key, scope: 'company', order: 91, format: 'files', paths: ['documents/personnel/*'], columns: ['id'], sensitivity: $sensitivity,
            tables: ['member_documents'], permission: $permission, columnTypes: ['id' => 'integer'], // P1c-3 : classification only, nothing written
            sourceColumns: ['member_documents' => ['id', 'document_type_id']], // read to classify ; nothing of its own is written
            excludedColumns: ['member_documents' => array_fill_keys(self::NOT_READ, 'classification only : the file is delivered by core.documents:documents, its metadata by core.documents:document_details')],
            documents: function (Company $c) use ($matches) {
                $types = DB::table('document_types')->pluck('code', 'id');
                foreach (DB::table('member_documents')->where('company_id', $c->id)->whereNotNull('document_type_id')->orderBy('id')->select(['id', 'document_type_id'])->cursor() as $d) {
                    if ($types->has($d->document_type_id) && $matches($types[$d->document_type_id])) {
                        yield DocumentClaim::of('member_documents', (int) $d->id);
                    }
                }
            },
            produce: fn (Company $c, ExtractSink $sink) => null); // the files are delivered by core.documents:documents, document by document
    }
}
