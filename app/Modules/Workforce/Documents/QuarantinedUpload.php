<?php

namespace App\Modules\Workforce\Documents;

use App\Core\Documents\Scanning\FileScannerManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ADR-962.76 — the ONE way a Workforce supporting document is kept (ADR-796.1 antivirus policy) : written to quarantine,
 * scanned, moved to private storage only when declared clean ; an infected or unscannable file is deleted and refused.
 * Shared by the absence justification and the presence incident justification (no second implementation).
 * ADR-963 : the purpose is the caller's (server-side) — a justification the employer requires is `requested`, a piece of
 * a disciplinary / work-incident procedure is `legally_due` : counted, never refused by the quota.
 */
final class QuarantinedUpload
{
    /**
     * @return array{path: string, name: string, mime: ?string, size: int, engine: ?string}
     *
     * @throws \DomainException 'infected' | 'scan_failed' (the caller words it) — nothing is kept
     */
    public function store(UploadedFile $file, string $directory, int $companyId, \App\Core\Storage\StoragePurpose $purpose, string $category = 'workforce'): array
    {
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs($directory, $file, Str::uuid()->toString().'.bin');
        $result = FileScannerManager::driver()->scan($quarantine->path($qPath));
        if (! $result->isClean()) {
            $quarantine->delete($qPath);

            throw new QuarantineRefused($result->verdict === 'infected' ? 'infected' : 'scan_failed', (string) $result->verdict, $result->engine);
        }
        // ADR-963 — only a CLEAN file reaches the canonical storage (registered and counted once : the quarantine copy is
        // ephemeral and never counted) ; the reserved/confirmed size is the size actually stored
        try {
            $stored = app(\App\Core\Storage\TenantStorage::class)->putFile(\App\Core\Models\Company::query()->findOrFail($companyId), 'local', $directory,
                $quarantine->path($qPath), $category, $purpose, $file->extension() ?: 'bin');
        } finally {
            $quarantine->delete($qPath);
        }

        return ['path' => $stored->path, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'mime' => $file->getMimeType(), 'size' => (int) $stored->size_bytes, 'engine' => $result->engine];
    }
}
