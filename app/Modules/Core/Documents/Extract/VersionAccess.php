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
 *  - a version that came from another subject (a subject fold, ADR-M7) must ALSO be receivable as that historical subject.
 *    The fold re-points its subject to the current one, so the historical subject is the one the fold recorded
 *    EXPLICITLY (`metadata.historical_subject`), never inferred from today's account ↔ HR record link (a link can change,
 *    a record can be replaced). It must still exist in the company (else refused). A document whose history holds a fold
 *    recorded without that reference (before ADR-974.7) has versions of unprovable origin : those without a reference
 *    are refused, never reconstructed ;
 *  - a parent that no longer exists, of another company, or of an unknown kind : refused (an authorisation is never
 *    derived from a document that is not there).
 * Evaluated now, at the build AND at every download (ArchiveConformity) : a provenance never freezes an authorisation.
 *
 * ADR-974.8 — one evaluation over many versions (a download re-checks every reference) may pass a memo : what it read
 * (parents, types, fold histories, subjects' existence) and decided (access per subject and type) is reused for the
 * rest of THAT evaluation only — never kept beyond it, so never a stale authorisation (bench L : 84 095 queries, 8.6 s).
 */
final class VersionAccess
{
    public const PARENTS = ['member_document' => 'member_documents', 'company_document' => 'company_documents'];

    /** null : receivable ; otherwise the refusal (a gate reason : never which person nor which domain) */
    public static function refusal(Company $company, ?User $holder, object $version, ?\ArrayObject $memo = null): ?string
    {
        $table = self::PARENTS[$version->documentable_type ?? ''] ?? null;
        if ($table === null || (int) $version->company_id !== (int) $company->id) {
            return DocumentGate::UNKNOWN;
        }
        $parent = self::remember($memo, "p:$table:{$version->documentable_id}",
            fn () => DB::table($table)->where('id', $version->documentable_id)->where('company_id', $company->id)->first());
        if ($parent === null) {
            return DocumentGate::UNKNOWN; // a deleted parent : no authorisation can be derived from it
        }
        if ($holder === null) {
            return ExposurePolicy::DENIED;
        }
        $type = $parent->document_type_id ? self::remember($memo, "t:{$parent->document_type_id}", fn () => DB::table('document_types')->where('id', $parent->document_type_id)->value('code')) : null;
        $subjects = self::subjects($company, $table, $parent, $version, $memo);
        if ($subjects === null) {
            return DocumentGate::UNKNOWN;
        }
        $policy = app(DocumentAccessPolicy::class);
        foreach ($subjects as $subject) {
            if (! self::remember($memo, "a:{$subject->type}:{$subject->id}:".($type ?? ''), fn () => $policy->canAccess($holder, $company, $subject, $type, DocumentAccessPolicy::OP_VERSIONS))) {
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
     * The first refusal among many versions, in ONE evaluation (versions read by batches, a memo for this call only).
     *
     * @param  list<int>  $versionIds
     */
    public static function firstRefusal(Company $company, ?User $holder, array $versionIds): ?string
    {
        $memo = new \ArrayObject;
        foreach (array_chunk(array_values(array_unique($versionIds)), 1000) as $ids) {
            $rows = DB::table('document_versions')->whereIn('id', $ids)->get()->keyBy('id');
            foreach ($ids as $id) {
                $version = $rows[$id] ?? null;
                $refusal = $version === null ? DocumentGate::UNKNOWN : self::refusal($company, $holder, $version, $memo);
                if ($refusal !== null) {
                    return $refusal;
                }
            }
        }

        return null;
    }

    /** a value read or decided once for this evaluation (no memo : read every time) */
    private static function remember(?\ArrayObject $memo, string $key, \Closure $read): mixed
    {
        if ($memo === null) {
            return $read();
        }
        if (! $memo->offsetExists($key)) {
            $memo[$key] = $read();
        }

        return $memo[$key];
    }

    /**
     * The subjects a version must be receivable as : the parent's current one, and for a folded version the historical
     * subject the fold recorded. null : the provenance cannot be established.
     *
     * @return list<DocumentSubject>|null
     */
    public static function subjects(Company $company, string $table, object $parent, object $version, ?\ArrayObject $memo = null): ?array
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
        $meta = self::meta($version->metadata ?? null);
        if (isset($meta['historical_subject'])) {
            $h = $meta['historical_subject'];
            $historical = match ($h['type'] ?? null) {
                DocumentSubject::TYPE_USER => DocumentSubject::user((int) ($h['id'] ?? 0)),
                DocumentSubject::TYPE_EMPLOYEE => DocumentSubject::employee((int) ($h['id'] ?? 0)),
                default => null,
            };
            if ($historical === null || ! self::remember($memo, "e:{$historical->type}:{$historical->id}", fn () => self::exists($company, $historical))) {
                return null; // the subject it concerned is gone, or unknown : its provenance can no longer be shown
            }

            return $historical->is($current->type) && (int) $historical->id === (int) $current->id ? [$current] : [$current, $historical];
        }
        $legacyFold = self::remember($memo, "h:{$version->documentable_type}:{$version->documentable_id}", function () use ($version) {
            foreach (DB::table('document_versions')->where('documentable_type', $version->documentable_type)->where('documentable_id', $version->documentable_id)->pluck('metadata') as $m) {
                if (\App\Core\Documents\Services\PersonDocumentContinuity::unreferencedFold(self::meta($m))) {
                    return true;
                }
            }

            return false;
        });
        if ($legacyFold) {
            return null; // a fold before ADR-974.7 : which subject an unreferenced version concerned is unprovable
        }

        return [$current];
    }

    private static function meta(mixed $metadata): array
    {
        return is_string($metadata) ? (json_decode($metadata, true) ?: []) : (array) ($metadata ?? []);
    }

    private static function exists(Company $company, DocumentSubject $subject): bool
    {
        return $subject->is(DocumentSubject::TYPE_EMPLOYEE)
            ? DB::table('workforce_employees')->where('company_id', $company->id)->where('id', $subject->id)->exists()
            : DB::table('memberships')->where('company_id', $company->id)->where('user_id', $subject->id)->exists();
    }

    /** the HR records a version concerns (for the gate's « never about the recipient » rule) ; null : unprovable */
    public static function employees(Company $company, object $version, ?\ArrayObject $memo = null): ?array
    {
        $table = self::PARENTS[$version->documentable_type ?? ''] ?? null;
        if ($table === null) {
            return null;
        }
        $parent = self::remember($memo, "p:$table:{$version->documentable_id}", fn () => DB::table($table)->where('id', $version->documentable_id)->where('company_id', $company->id)->first());
        if ($parent === null) {
            return []; // nothing to add : its copy claim already leaves it of unknown origin
        }
        $subjects = self::subjects($company, $table, $parent, $version, $memo);
        if ($subjects === null) {
            return null;
        }
        $ids = [];
        foreach ($subjects as $s) {
            if ($s->is(DocumentSubject::TYPE_EMPLOYEE)) {
                $ids[] = (int) $s->id;
            } elseif ($s->is(DocumentSubject::TYPE_USER)) {
                $ids = [...$ids, ...self::remember($memo, "u:{$s->id}", fn () => DB::table('workforce_employees')->where('company_id', $company->id)->where('user_id', $s->id)->pluck('id')->map(fn ($i) => (int) $i)->all())];
            }
        }

        return array_values(array_unique($ids));
    }
}
