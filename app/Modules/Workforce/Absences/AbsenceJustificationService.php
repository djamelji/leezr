<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Expenses\ExpenseReceiptService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs('absences/'.$l->company_id, $file, Str::uuid()->toString().'.bin');
        $result = \App\Core\Documents\Scanning\FileScannerManager::driver()->scan($quarantine->path($qPath));
        if (! $result->isClean()) {
            $quarantine->delete($qPath);
            app(AuditLogger::class)->logCompany((int) $l->company_id, 'workforce.absence_justification_refused', 'leave_request', (string) $l->id, ['metadata' => ['verdict' => $result->verdict, 'engine' => $result->engine]]);
            throw new \DomainException(__($result->verdict === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed'));
        }
        $final = 'absences/'.$l->company_id.'/'.$l->id.'/'.Str::uuid()->toString().'.'.($file->extension() ?: 'bin');
        Storage::disk('local')->put($final, $quarantine->get($qPath));
        $quarantine->delete($qPath);
        $meta = $l->metadata ?? [];
        if (! empty($meta['justification']['path'])) {
            Storage::disk('local')->delete($meta['justification']['path']); // a replaced document is not kept twice
        }
        $meta['justification'] = ['path' => $final, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'mime' => $file->getMimeType(), 'size' => (int) $file->getSize(),
            'by' => $actorId, 'at' => now()->toIso8601String(), 'engine' => $result->engine];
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
