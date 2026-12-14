<?php

namespace App\Modules\Workforce\Onboarding\Dpae;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Storage\StoragePurpose;
use App\Core\Documents\Scanning\ScannedUpload;
use App\Core\Workforce\Employee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.2 (2026-12-14) — the DPAE, a MANUAL formality of the hiring file. The Company declares on the organisation's own
 * service ; Leezr keeps what it states : the day, the acknowledgement number, the proof (required), the author. Leezr never
 * transmits, never calls it « declared to the URSSAF » on its own word, and never blocks the payroll on it. A correction is
 * a new statement (with its reason) ; the former one stays.
 */
final class DpaeFormality
{
    public const PROOF_MIMES = 'pdf,png,jpg,jpeg';

    /** the formality of one hire : to_do | recorded, the current statement, the history (newest first) */
    public static function state(int $companyId, ?int $employeeId): ?array
    {
        if (! $employeeId || ! Schema::hasTable('workforce_dpae_records')) {
            return null;
        }
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->find($employeeId);
        if (! $employee) {
            return null;
        }
        $rows = DpaeRecord::query()->where('company_id', $companyId)->where('employee_id', $employeeId)->orderByDesc('id')->get();
        $names = User::query()->whereIn('id', $rows->pluck('actor_id')->unique())->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $hire = $employee->hire_date?->toDateString();
        $view = fn (DpaeRecord $r) => ['id' => $r->id, 'declared_on' => $r->declared_on->toDateString(), 'reference' => $r->reference, 'note' => $r->note,
            'corrects_id' => $r->corrects_id, 'by' => $names[$r->actor_id] ?? null, 'at' => $r->created_at?->toIso8601String(),
            'proof_name' => basename((string) $r->proof_path),
            'proof_status' => $r->proof_scanned_at ? 'clean' : 'not_scanned', // M-D.2 : recorded before the analysis — kept, never downloaded
            // a FACT, not a legal assessment : the stated day is after the hire date the file holds
            'after_hire_date' => $hire !== null && $r->declared_on->toDateString() > $hire];

        return ['status' => $rows->isEmpty() ? 'to_do' : 'recorded', 'hire_date' => $hire, 'proof_upload_available' => ScannedUpload::available(),
            'current' => $rows->isEmpty() ? null : $view($rows->first()), 'history' => $rows->map($view)->values()->all()];
    }

    public static function record(Company $company, int $employeeId, ?int $invitationId, int $actorId, string $declaredOn, UploadedFile $proof,
        ?string $reference, ?string $note): DpaeRecord
    {
        Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($employeeId);
        if ($declaredOn > now()->toDateString()) {
            throw new \DomainException(__('hiring_dpae.future_date'));
        }
        // M-D.2 — analysed BEFORE anything is recorded : infected, failed or unanalysable → nothing recorded
        $stored = ScannedUpload::store($company, $proof, "workforce/dpae/{$company->id}/{$employeeId}", 'documents', StoragePurpose::SystemMandatory,
            ['type' => 'employee', 'id' => (string) $employeeId, 'actor' => $actorId, 'label' => 'dpae']);

        return DB::transaction(function () use ($company, $employeeId, $invitationId, $actorId, $declaredOn, $stored, $reference, $note) {
            // under lock : the statement it corrects is the one seen now, never a stale one
            $previous = DpaeRecord::query()->where('company_id', $company->id)->where('employee_id', $employeeId)->lockForUpdate()->orderByDesc('id')->first();
            if ($previous && mb_strlen(trim((string) $note)) < 10) {
                throw new \DomainException(__('hiring_dpae.correction_reason_required'));
            }
            $row = DpaeRecord::query()->create(['company_id' => $company->id, 'employee_id' => $employeeId, 'onboarding_invitation_id' => $invitationId,
                'declared_on' => $declaredOn, 'reference' => $reference !== null && trim($reference) !== '' ? mb_substr(trim($reference), 0, 120) : null,
                'proof_path' => $stored['path'], 'proof_scan_engine' => $stored['engine'], 'proof_scanned_at' => $stored['scanned_at'], 'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null,
                'corrects_id' => $previous?->id, 'actor_id' => $actorId]);
            app(AuditLogger::class)->logCompany(companyId: $company->id, action: $previous ? 'hiring.dpae_corrected' : 'hiring.dpae_recorded', targetType: 'employee',
                targetId: (string) $employeeId, options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.hiring', 'record_id' => $row->id,
                    'declared_on' => $declaredOn, 'corrects_id' => $previous?->id, 'before_declared_on' => $previous?->declared_on?->toDateString()]]);

            return $row;
        });
    }
}
