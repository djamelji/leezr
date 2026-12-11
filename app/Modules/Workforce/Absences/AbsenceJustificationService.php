<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Expenses\ExpenseReceiptService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Lot 3 (ADR-907) — the supporting document of an absence (medical note, convocation…), with the SAME fail-closed
 * antivirus policy as every upload (ADR-796.1) : stored in quarantine, kept only when declared clean ; no engine
 * configured = the feature says it is unavailable. Kept on the absence (`metadata.justification`), which becomes
 * « justified » ; never a pay consequence.
 */
final class AbsenceJustificationService
{
    public const MIMES = ExpenseReceiptService::MIMES;

    public static function available(): bool
    {
        return ExpenseReceiptService::available();
    }

    public function attach(LeaveRequest $l, UploadedFile $file, int $actorId): LeaveRequest
    {
        if (! self::available()) {
            throw new \DomainException(__('absences.justification_unavailable'));
        }
        try { // ADR-962.76 : the shared quarantine → scan → private storage
            $stored = app(\App\Modules\Workforce\Documents\QuarantinedUpload::class)->store($file, 'absences/'.$l->company_id.'/'.$l->id, (int) $l->company_id, app(AbsenceFileService::class)->storagePurpose($l), 'absences');
        } catch (\App\Modules\Workforce\Documents\QuarantineRefused $e) {
            app(AuditLogger::class)->logCompany((int) $l->company_id, 'workforce.absence_justification_refused', 'leave_request', (string) $l->id, ['metadata' => ['verdict' => $e->verdict, 'engine' => $e->engine]]);
            throw new \DomainException(__($e->reason === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed'));
        }
        $meta = $l->metadata ?? [];
        if (! empty($meta['justification']['path'])) {
            app(\App\Core\Storage\TenantStorage::class)->release('local', $meta['justification']['path']); // a replaced document is not kept twice (net growth)
        }
        $meta['justification'] = ['path' => $stored['path'], 'name' => $stored['name'], 'mime' => $stored['mime'], 'size' => $stored['size'],
            'by' => $actorId, 'at' => now()->toIso8601String(), 'engine' => $stored['engine']];
        $meta['absence_state'] = 'justified';
        $l->forceFill(['metadata' => $meta])->save();
        app(AuditLogger::class)->logCompany((int) $l->company_id, 'workforce.absence_justified', 'leave_request', (string) $l->id, ['metadata' => ['size' => (int) $file->getSize()]]);

        return $l;
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    public function file(LeaveRequest $l): ?array
    {
        $j = $l->metadata['justification'] ?? null;

        return $j && Storage::disk('local')->exists($j['path']) ? [Storage::disk('local')->path($j['path']), $j['name'], $j['mime']] : null;
    }
}
