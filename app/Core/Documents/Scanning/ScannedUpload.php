<?php

namespace App\Core\Documents\Scanning;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Storage\StoragePurpose;
use App\Core\Storage\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * M-D.2 (2026-12-14) — a proof uploaded by the Company's team goes through the SAME antivirus pipeline as the onboarding
 * files and expense receipts (ADR-796.1, ADR-898) : isolated in quarantine, analysed by the configured engine, stored
 * ONLY when declared clean ; an infected file is refused, a failed analysis is refused and says so, and without an engine
 * (driver `none`) the upload is unavailable — a proof is never accepted unanalysed. No new engine : FileScannerManager.
 */
final class ScannedUpload
{
    public static function available(): bool
    {
        return ! (FileScannerManager::driver() instanceof UnavailableScanner);
    }

    /**
     * @param  array{type: string, id: string, actor: int, label: string}  $audit  what the refusal is recorded against
     * @return array{path: string, engine: string, scanned_at: \Illuminate\Support\Carbon}
     */
    public static function store(Company $company, UploadedFile $file, string $directory, string $category, StoragePurpose $purpose, array $audit): array
    {
        if (! self::available()) {
            throw new \DomainException(__('scanned_upload.unavailable'));
        }
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs('proofs/'.$company->id, $file, Str::uuid()->toString().'.bin');
        try {
            $result = FileScannerManager::driver()->scan($quarantine->path($qPath));
            if (! $result->isClean()) {
                app(AuditLogger::class)->logCompany(companyId: $company->id, action: 'proof.upload_refused', targetType: $audit['type'], targetId: $audit['id'],
                    options: ['actorId' => $audit['actor'], 'metadata' => ['category' => 'security.antivirus', 'proof' => $audit['label'],
                        'verdict' => $result->verdict, 'engine' => $result->engine]]);
                throw new \DomainException(__($result->verdict === ScanResult::INFECTED ? 'scanned_upload.infected' : 'scanned_upload.scan_failed'));
            }
            $stored = app(TenantStorage::class)->putFile($company, 'local', $directory, $quarantine->path($qPath), $category, $purpose,
                $file->guessExtension() ?: ($file->getClientOriginalExtension() ?: 'bin'));
        } finally {
            $quarantine->delete($qPath); // never kept in quarantine, whatever the verdict
        }

        return ['path' => $stored->path, 'engine' => $result->engine, 'scanned_at' => now()];
    }
}
