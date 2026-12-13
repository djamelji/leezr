<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Workforce\Dsn\DsnAlreadySupersededException;
use App\Core\Workforce\Dsn\DsnSupersession;
use App\Core\Workforce\DsnDeclaration;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-981 (lot E) — retry a REJECTED DSN declaration with the same content (case A ; corrected content is a regeneration,
 * ExportPayrollDsnUseCase). Replaces the former resetForRetry, which put the rejected row back to « exported » and erased
 * its gateway answer, receipts and reference.
 *
 * The rejected declaration stays as it is (status, snapshot, rejection, receipts, reference, files). A NEW declaration,
 * linked to it, carries the same recorded content : the same snapshot, the same validation entries and the same file
 * (referenced, not copied : counted once, protected while either row points to it), after checking that this file is
 * still the one the hash recorded. Nothing of the previous submission is copied (reference, receipts, gateway codes,
 * attempts, dates) : those belong to the rejected declaration. The new one is « exported » : submitting it runs the
 * normal pre-flight checks and hash verification — a rejected content is never presumed valid.
 */
final class RetryRejectedDsnUseCase
{
    public function execute(DsnDeclaration $declaration, ?int $actorId): DsnDeclaration
    {
        if ($declaration->isSuperseded()) {
            throw new DsnAlreadySupersededException($declaration->id, (int) DsnDeclaration::withoutGlobalScopes()->where('supersedes_id', $declaration->id)->value('id'));
        }
        if ($declaration->status !== DsnDeclaration::STATUS_REJECTED) {
            throw new \DomainException(__('workforce_errors.dsn_retry_needs_rejected', ['p1' => $declaration->status]));
        }
        if ($problem = self::contentProblem($declaration)) {
            throw new \DomainException(__('workforce_errors.dsn_retry_content_unverifiable', ['p1' => $declaration->id, 'p2' => $problem]));
        }

        return DsnSupersession::replace($declaration, [
            'status' => DsnDeclaration::STATUS_EXPORTED,
            'payload_hash' => $declaration->payload_hash,
            'file_path' => $declaration->file_path,
            'validation_errors' => $declaration->validation_errors,
            'payload_snapshot' => $declaration->payload_snapshot,
            'generated_by' => $actorId,
            'generated_at' => now(),
            'exported_by' => $actorId,
            'exported_at' => now(),
        ], $actorId, 'identical_retry');
    }

    /** null when the recorded content is complete and the file is byte for byte the one hashed at generation */
    public static function contentProblem(DsnDeclaration $declaration): ?string
    {
        if (blank($declaration->payload_hash) || blank($declaration->file_path) || empty($declaration->payload_snapshot)) {
            return 'content_missing';
        }
        $disk = Storage::disk(config('workforce.dsn.file_disk', 'local'));
        if (! $disk->exists($declaration->file_path)) {
            return 'file_missing';
        }

        return hash('sha256', (string) $disk->get($declaration->file_path)) === $declaration->payload_hash ? null : 'hash_mismatch';
    }
}
