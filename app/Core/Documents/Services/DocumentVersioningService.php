<?php

namespace App\Core\Documents\Services;

use App\Core\Documents\CompanyDocument;
use App\Core\Documents\DocumentSubject;
use App\Core\Documents\DocumentVersion;
use App\Core\Documents\MemberDocument;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-756 (DMS M0) / ADR-757 (DMS M1) — remplacement NON destructif + protection anti-doublon,
 * pour TOUT document versionnable (member, company, entité module).
 *
 * Avant d'écraser le fichier courant d'un document, on ARCHIVE la version précédente dans
 * `document_versions` (polymorphe). Le fichier physique précédent n'est PAS supprimé — il reste
 * pointé par la version. Idempotence : un ré-upload d'un fichier IDENTIQUE (même SHA-256) est
 * détecté et n'ouvre pas une version inutile.
 */
class DocumentVersioningService
{
    /** Vrai si le nouveau contenu est identique au fichier courant (remplacement inutile). */
    public function isDuplicate(Model $doc, ?string $newSha256): bool
    {
        return $newSha256 !== null
            && $doc->file_sha256 !== null
            && hash_equals((string) $doc->file_sha256, $newSha256);
    }

    /**
     * Archive le fichier COURANT de `$doc` comme version conservée (avant remplacement).
     * No-op au tout premier upload (aucun fichier à conserver).
     *
     * Dates (ADR-975) : `created_at` est la date d'ENREGISTREMENT de la version, c'est-à-dire de l'archivage (exposée
     * « archived_at ») — jamais réaffectée. La date de dépôt du fichier historique n'est conservée
     * (`metadata.file_stored_at`) que si elle est DÉMONTRÉE : voir fileStoredAt(). Jamais inventée.
     */
    public function snapshotCurrent(Model $doc, string $source = DocumentVersion::SOURCE_UPLOAD, ?int $actorId = null): ?DocumentVersion
    {
        if (empty($doc->file_path)) {
            return null;
        }

        $subject = $this->subjectFor($doc);
        $nextNo = (int) DocumentVersion::query()
            ->where('documentable_type', $doc->getMorphClass())
            ->where('documentable_id', $doc->getKey())
            ->max('version_no') + 1;

        return DocumentVersion::create([
            'company_id' => $doc->company_id,
            'documentable_type' => $doc->getMorphClass(),
            'documentable_id' => $doc->getKey(),
            'member_document_id' => $doc instanceof MemberDocument ? $doc->getKey() : null,
            'subject_type' => $subject->type,
            'subject_id' => $subject->id,
            'version_no' => $nextNo,
            'file_path' => $doc->file_path,
            'file_name' => $doc->file_name,
            'file_size_bytes' => $doc->file_size_bytes,
            'mime_type' => $doc->mime_type,
            'file_sha256' => $doc->file_sha256,
            'source' => $source,
            'uploaded_by' => $doc->uploaded_by ?? $actorId,
            'metadata' => ['archived_from' => 'replacement'] + self::fileStoredAt((int) $doc->company_id, $doc->file_path),
        ]);
    }

    /**
     * ADR-975 — la date de dépôt d'un fichier, seulement quand elle est démontrée : l'entrée du registre de stockage
     * (ADR-963) de CE chemin, de CETTE société, créée par un dépôt (source « upload » : sa date de création est celle du
     * dépôt). Une entrée reconstituée (backfill, recovered, system), une autre société ou aucune entrée : rien — la date
     * reste inconnue, jamais devinée (ni updated_at du document, qui change aussi pour une revue ou un statut).
     *
     * @return array{file_stored_at?: string}
     */
    public static function fileStoredAt(int $companyId, ?string $path, string $disk = 'local'): array
    {
        if ($path === null || $path === '') {
            return [];
        }
        $entry = \App\Core\Storage\StoredFile::query()->where('path_hash', \App\Core\Storage\StoredFile::hashOf($disk, $path))
            ->first(['company_id', 'path', 'source', 'created_at']);

        return $entry && $entry->path === $path && (int) $entry->company_id === $companyId && $entry->source === 'upload' && $entry->created_at
            ? ['file_stored_at' => $entry->created_at->toIso8601String()]
            : [];
    }

    /** Historique des versions conservées (plus récente d'abord). */
    public function history(Model $doc)
    {
        return DocumentVersion::query()
            ->where('documentable_type', $doc->getMorphClass())
            ->where('documentable_id', $doc->getKey())
            ->orderByDesc('version_no')
            ->get();
    }

    /** Sujet documentaire du document courant (pour archiver la version avec le bon rattachement). */
    private function subjectFor(Model $doc): DocumentSubject
    {
        if ($doc instanceof MemberDocument) {
            return DocumentSubject::fromMemberDocument($doc);
        }
        if ($doc instanceof CompanyDocument) {
            return DocumentSubject::company((int) $doc->company_id);
        }

        return DocumentSubject::forModuleEntity($doc->getMorphClass(), (int) $doc->getKey());
    }
}
