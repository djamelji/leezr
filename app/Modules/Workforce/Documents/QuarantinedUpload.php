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
 */
final class QuarantinedUpload
{
    /**
     * @return array{path: string, name: string, mime: ?string, size: int, engine: ?string}
     *
     * @throws \DomainException 'infected' | 'scan_failed' (the caller words it) — nothing is kept
     */
    public function store(UploadedFile $file, string $directory): array
    {
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs($directory, $file, Str::uuid()->toString().'.bin');
        $result = FileScannerManager::driver()->scan($quarantine->path($qPath));
        if (! $result->isClean()) {
            $quarantine->delete($qPath);

            throw new QuarantineRefused($result->verdict === 'infected' ? 'infected' : 'scan_failed', (string) $result->verdict, $result->engine);
        }
        $final = $directory.'/'.Str::uuid()->toString().'.'.($file->extension() ?: 'bin');
        Storage::disk('local')->put($final, $quarantine->get($qPath));
        $quarantine->delete($qPath);

        return ['path' => $final, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'mime' => $file->getMimeType(), 'size' => (int) $file->getSize(), 'engine' => $result->engine];
    }
}
