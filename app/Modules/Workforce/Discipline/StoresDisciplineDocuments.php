<?php

namespace App\Modules\Workforce\Discipline;

use App\Modules\Workforce\Absences\AbsenceJustificationService;
use App\Modules\Workforce\Documents\QuarantinedUpload;
use App\Modules\Workforce\Documents\QuarantineRefused;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** ADR-962.82/83 — pieces of a case : scanned through the quarantine before any recording, fingerprinted, never left orphan. */
trait StoresDisciplineDocuments
{
    /** @param  array<string, UploadedFile>  $files  kind => file */
    protected function scan(array $files, int $companyId): array
    {
        if ($files === []) {
            return [];
        }
        if (! AbsenceJustificationService::available()) {
            throw ValidationException::withMessages(['letter' => __('absences.justification_unavailable')]);
        }
        $stored = [];
        try {
            foreach ($files as $kind => $file) {
                $stored[] = app(QuarantinedUpload::class)->store($file, 'discipline/'.$companyId, $companyId, \App\Core\Storage\StoragePurpose::LegallyDue, 'discipline') + ['kind' => $kind];
            }
        } catch (QuarantineRefused $e) {
            $this->forget($stored);
            throw ValidationException::withMessages(['letter' => __($e->reason === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed')]);
        }

        return $stored;
    }

    protected function attach(DisciplineCase $c, array $stored, int $actorId): void
    {
        foreach ($stored as $doc) {
            DisciplineCaseDocument::create(['company_id' => $c->company_id, 'case_id' => $c->id, 'kind' => $doc['kind'], 'origin' => 'external', 'path' => $doc['path'],
                'name' => $doc['name'], 'mime' => $doc['mime'], 'size' => $doc['size'], 'sha256' => hash('sha256', (string) Storage::disk('local')->get($doc['path'])),
                'scan_engine' => $doc['engine'], 'uploaded_by' => $actorId, 'created_at' => now()]);
        }
    }

    protected function forget(array $stored): void
    {
        foreach ($stored as $doc) {
            app(\App\Core\Storage\TenantStorage::class)->release('local', $doc['path']);
        }
    }

}
