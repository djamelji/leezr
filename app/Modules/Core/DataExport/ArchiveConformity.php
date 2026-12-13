<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExtract\DocumentGate;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use App\Core\Models\User;
use ZipArchive;

/**
 * P1c-1 review (ADR-966.25) — can a built archive still be shown to comply with the CURRENT rights of the person
 * downloading it ? Checked at every download, after the guarded datasets (ADR-966.8) :
 *  - provenance : an archive whose manifest is incomplete, or holding documents without the current provenance version,
 *    cannot be shown to comply — never downloaded again (a new archive is generated ; the old one is kept untouched) ;
 *  - documents : every document actually delivered passes the document gate again, now (a new classification, an origin
 *    no longer provable, a lost right, a person linked to the recipient since the build : refused).
 */
final class ArchiveConformity
{
    public static function provenanceUnproven(array $manifest): bool
    {
        if (! is_array($manifest['files'] ?? null)) {
            return true; // an incomplete manifest proves nothing
        }
        $documents = array_filter(array_column($manifest['files'], 'path'), fn ($p) => is_string($p) && str_starts_with($p, 'documents/'));

        return $documents !== [] && (int) ($manifest['document_provenance'] ?? 0) < CompanyDataExportBuilder::DOCUMENT_PROVENANCE;
    }

    public static function documentsWithdrawn(Company $company, User $user, array $manifest, ?string $origin = null): bool
    {
        $refs = $manifest['delivered_documents'] ?? [];
        if ($refs === []) {
            return false;
        }
        $sink = new ExtractSink(new ZipArchive);
        $sink->holderId = $user->id;
        $sink->origin = $origin;
        $gate = DocumentGate::for($company, $sink);
        $versions = [];
        foreach ($refs as $ref) {
            [$source, $id] = explode('#', (string) $ref, 2) + [null, null];
            if ($source === null || ! in_array($source, \App\Core\DataExtract\DocumentClaim::SOURCES, true) || $gate->refusal($source, (int) $id) !== null) {
                return true;
            }
            if ($source === 'document_versions') {
                $versions[] = (int) $id;
            }
        }

        // ADR-974.7 — a historical version : its own rule too, now (its parent still there, OP_VERSIONS as every subject) ;
        // ADR-974.8 : all of them in one evaluation (batched reads, a memo for this check only)
        return \App\Modules\Core\Documents\Extract\VersionAccess::firstRefusal($company, $user, $versions) !== null;
    }
}
