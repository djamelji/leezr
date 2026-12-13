<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DocumentGate;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\Documents\DocumentSubject;
use App\Core\Documents\Services\DocumentAccessPolicy;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ADR-974.7 (P1c-5.8) — whether the recipient may receive a HISTORICAL version of a document, beyond the document gate
 * (the version is declared a copy of its parent : it already carries every restriction of the domain that produced it).
 * Reuses the document access policy (no new permission model) :
 *  - the recipient must hold OP_VERSIONS on the parent document, for its type, as the document's current subject ;
 *  - a version that came from another subject (a subject fold, ADR-M7) must ALSO be receivable as that historical subject :
 *    the fold re-points its subject to the current one, so the historical subjects are the HR records linked to that
 *    account ; none found → its provenance is insufficient : refused ;
 *  - a parent that no longer exists, of another company, or of an unknown kind : refused (an authorisation is never
 *    derived from a document that is not there).
 * Evaluated now, at the build AND at every download (ArchiveConformity) : a provenance never freezes an authorisation.
 */
final class VersionAccess
{
    public const PARENTS = ['member_document' => 'member_documents', 'company_document' => 'company_documents'];

    /** null : receivable ; otherwise the refusal (a gate reason : never which person nor which domain) */
    public static function refusal(Company $company, ?User $holder, object $version): ?string
    {
        $table = self::PARENTS[$version->documentable_type ?? ''] ?? null;
        if ($table === null || (int) $version->company_id !== (int) $company->id) {
            return DocumentGate::UNKNOWN;
        }
        $parent = DB::table($table)->where('id', $version->documentable_id)->where('company_id', $company->id)->first();
        if ($parent === null) {
            return DocumentGate::UNKNOWN; // a deleted parent : no authorisation can be derived from it
        }
        if ($holder === null) {
            return ExposurePolicy::DENIED;
        }
        $type = $parent->document_type_id ? DB::table('document_types')->where('id', $parent->document_type_id)->value('code') : null;
        $subjects = self::subjects($company, $table, $parent, $version);
        if ($subjects === null) {
            return DocumentGate::UNKNOWN;
        }
        $policy = app(DocumentAccessPolicy::class);
        foreach ($subjects as $subject) {
            if (! $policy->canAccess($holder, $company, $subject, $type, DocumentAccessPolicy::OP_VERSIONS)) {
                return ExposurePolicy::DENIED;
            }
        }

        return null;
    }

    public static function refusalById(Company $company, ?User $holder, int $versionId): ?string
    {
        $version = DB::table('document_versions')->where('id', $versionId)->first();

        return $version === null ? DocumentGate::UNKNOWN : self::refusal($company, $holder, $version);
    }

    /**
     * The subjects a version must be receivable as : the parent's current one, and for a folded version, the HR records
     * linked to that account (the subject it came from). null : the provenance cannot be established.
     *
     * @return list<DocumentSubject>|null
     */
    public static function subjects(Company $company, string $table, object $parent, object $version): ?array
    {
        if ($table === 'company_documents') {
            return [DocumentSubject::company((int) $company->id)];
        }
        $current = match ($parent->document_subject_type ?? null) {
            DocumentSubject::TYPE_USER => DocumentSubject::user((int) $parent->document_subject_id),
            DocumentSubject::TYPE_EMPLOYEE => DocumentSubject::employee((int) $parent->document_subject_id),
            default => null,
        };
        if ($current === null) {
            return null;
        }
        if (($version->subject_type ?? null) !== null && ($version->subject_type !== $parent->document_subject_type || (int) $version->subject_id !== (int) $parent->document_subject_id)) {
            return null; // the version names another subject than its document : contradictory
        }
        $meta = is_string($version->metadata ?? null) ? (json_decode($version->metadata, true) ?: []) : (array) ($version->metadata ?? []);
        if (($meta['archived_from'] ?? null) !== 'subject_transition') {
            return [$current];
        }
        if (! $current->is(DocumentSubject::TYPE_USER)) {
            return null;
        }
        $records = DB::table('workforce_employees')->where('company_id', $company->id)->where('user_id', $current->id)->pluck('id');

        return $records->isEmpty() ? null : [$current, ...$records->map(fn ($id) => DocumentSubject::employee((int) $id))->all()];
    }

    /** the HR records a version concerns (for the gate's « never about the recipient » rule) ; null : unprovable */
    public static function employees(Company $company, object $version): ?array
    {
        $table = self::PARENTS[$version->documentable_type ?? ''] ?? null;
        if ($table === null) {
            return null;
        }
        $parent = DB::table($table)->where('id', $version->documentable_id)->where('company_id', $company->id)->first();
        if ($parent === null) {
            return []; // nothing to add : its copy claim already leaves it of unknown origin
        }
        $subjects = self::subjects($company, $table, $parent, $version);
        if ($subjects === null) {
            return null;
        }
        $ids = [];
        foreach ($subjects as $s) {
            if ($s->is(DocumentSubject::TYPE_EMPLOYEE)) {
                $ids[] = (int) $s->id;
            } elseif ($s->is(DocumentSubject::TYPE_USER)) {
                $ids = [...$ids, ...DB::table('workforce_employees')->where('company_id', $company->id)->where('user_id', $s->id)->pluck('id')->map(fn ($i) => (int) $i)->all()];
            }
        }

        return array_values(array_unique($ids));
    }
}
