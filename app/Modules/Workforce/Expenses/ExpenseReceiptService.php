<?php

namespace App\Modules\Workforce\Expenses;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\Scanning\FileScannerManager;
use App\Core\Documents\Scanning\UnavailableScanner;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ADR-898 (Lot 7) — the receipt of an expense goes through the SAME antivirus pipeline as the onboarding files
 * (ADR-796.1) : stored in quarantine, analysed by the configured engine, kept ONLY when declared clean, otherwise
 * deleted and refused. Without an engine (driver `none`, the default) the feature is UNAVAILABLE and says so — a file
 * is never accepted unanalysed. The simulated engine is refused in production by the manager.
 */
final class ExpenseReceiptService
{
    public const MIMES = ['application/pdf', 'image/jpeg', 'image/png'];
    public const MAX_KB = 10240;

    public static function available(): bool
    {
        return ! (FileScannerManager::driver() instanceof UnavailableScanner);
    }

    public function attach(Expense $e, Employee $me, UploadedFile $file): Expense
    {
        if (! self::available()) {
            throw new \DomainException(__('expenses.receipt_unavailable'));
        }
        if ((int) $e->employee_id !== (int) $me->id || $e->status !== 'submitted') {
            throw new \DomainException(__('expenses.receipt_not_editable'));
        }
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs('expenses/'.$e->company_id, $file, Str::uuid()->toString().'.bin');
        $scanner = FileScannerManager::driver();
        $result = $scanner->scan($quarantine->path($qPath));
        $audit = fn (string $action, array $meta) => app(AuditLogger::class)->logCompany((int) $e->company_id, $action, 'expense', (string) $e->id, ['metadata' => $meta + ['engine' => $result->engine]]);

        if (! $result->isClean()) {
            $quarantine->delete($qPath);
            $e->forceFill(['receipt_status' => $result->verdict === 'infected' ? 'refused' : 'scan_failed', 'receipt_engine' => $result->engine, 'receipt_scanned_at' => now()])->save();
            $audit('workforce.expense.receipt_refused', ['verdict' => $result->verdict]);
            throw new \DomainException(__($result->verdict === 'infected' ? 'expenses.receipt_infected' : 'expenses.receipt_scan_failed'));
        }

        // ADR-963 — the receipt the reimbursement requires : counted, never refused ; a replaced receipt is not kept
        // (net growth : the new one is recorded first, the old one released once no row points to it any more)
        try {
            $final = app(\App\Core\Storage\TenantStorage::class)->putFile(\App\Core\Models\Company::query()->findOrFail($e->company_id), 'local',
                'expenses/'.$e->company_id.'/'.$e->id, $quarantine->path($qPath), 'expenses', \App\Core\Storage\StoragePurpose::Requested, $file->extension() ?: 'bin')->path;
        } finally {
            $quarantine->delete($qPath);
        }
        $old = $e->receipt_path;
        $e->forceFill(['receipt_path' => $final, 'receipt_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'receipt_mime' => $file->getMimeType(),
            'receipt_size' => (int) $file->getSize(), 'receipt_status' => 'clean', 'receipt_engine' => $result->engine, 'receipt_scanned_at' => now()])->save();
        if ($old && $old !== $final) {
            app(\App\Core\Storage\TenantStorage::class)->release('local', $old);
        }
        $audit('workforce.expense.receipt_attached', ['size' => (int) $file->getSize()]);

        return $e;
    }

    /** @return array{0: string, 1: string, 2: string}|null  [absolute path, name, mime] — only a clean receipt */
    public function file(Expense $e): ?array
    {
        if ($e->receipt_status !== 'clean' || ! $e->receipt_path || ! Storage::disk('local')->exists($e->receipt_path)) {
            return null;
        }

        return [Storage::disk('local')->path($e->receipt_path), $e->receipt_name ?: 'justificatif', $e->receipt_mime ?: 'application/octet-stream'];
    }
}
