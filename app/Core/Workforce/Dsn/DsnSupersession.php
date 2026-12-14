<?php

namespace App\Core\Workforce\Dsn;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\DsnDeclaration;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * ADR-981 (lot E) — the ONE way a DSN declaration is replaced : regeneration after a rejection (new content, computed by
 * ExportPayrollDsnUseCase), identical retry after a rejection (dsn:retry-rejected, RetryRejectedDsnUseCase).
 *
 * In one transaction, under the payroll run's lock (the lock every regeneration of the run takes) : the declaration to
 * replace is re-read and re-checked (still the current one of its run, still to be replaced, not awaiting or holding a
 * gateway answer), marked superseded_at — nothing else of it changes : status, snapshot, receipts, gateway codes and
 * messages, references and files stay its own — then the successor is created linked to it (supersedes_id), and both
 * moves are audited. Any failure rolls everything back : the old declaration is still the current one, unchanged.
 * Two concurrent requests : the second one waits for the lock, then finds the declaration already replaced and is refused
 * (DsnAlreadySupersededException names the successor) — never two successors (also unique in the database).
 */
final class DsnSupersession
{
    /** test seam : a failure injected between the two writes (ADR-977 precedent) */
    public static ?\Closure $afterSupersede = null;

    /**
     * @param  array<string, mixed>  $successor  the new declaration's content (status, payload_hash, file_path, snapshot…) ;
     *                                            company, run, period, type and the link are set here, never copied gateway data
     * @param  string  $mode  'regeneration' (new content) or 'identical_retry' (same content, same file)
     */
    public static function replace(DsnDeclaration $declaration, array $successor, ?int $actorId, string $mode): DsnDeclaration
    {
        // tenant isolation (ADR-733.2) : the caller resolved the declaration in its company ; every key read here is that
        // declaration's own, and filtered on its company
        $companyId = $declaration->company_id;
        $declarationId = $declaration->id;
        $runId = $declaration->payroll_run_id;

        return DB::transaction(function () use ($companyId, $declarationId, $runId, $successor, $actorId, $mode) {
            PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($runId)->lockForUpdate()->firstOrFail();
            $old = DsnDeclaration::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($declarationId)->lockForUpdate()->firstOrFail();
            self::assertReplaceable($old);

            $now = now();
            DB::table('workforce_dsn_declarations')->where('id', $old->id)->whereNull('superseded_at')->update(['superseded_at' => $now]);
            if (self::$afterSupersede) {
                (self::$afterSupersede)($old);
            }

            $new = new DsnDeclaration;
            $new->forceFill(array_merge($successor, [
                'company_id' => $old->company_id,
                'payroll_run_id' => $old->payroll_run_id,
                'declaration_type' => $old->declaration_type,
                'period_month' => $old->period_month,
                'supersedes_id' => $old->id,
            ]))->save();

            $logger = app(AuditLogger::class);
            $logger->logCompany(companyId: $old->company_id, action: 'dsn_declaration.superseded', targetType: 'dsn_declaration', targetId: (string) $old->id,
                options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.dsn', 'mode' => $mode, 'superseded_by' => $new->id,
                    'status' => $old->status, 'gateway_status' => $old->gateway_status, 'payroll_run_id' => $old->payroll_run_id, 'period_month' => $old->period_month]]);
            $logger->logCompany(companyId: $new->company_id, action: 'dsn_declaration.supersedes', targetType: 'dsn_declaration', targetId: (string) $new->id,
                options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.dsn', 'mode' => $mode, 'supersedes' => $old->id,
                    'payload_hash' => $new->payload_hash, 'same_content' => $new->payload_hash === $old->payload_hash, 'status' => $new->status]]);

            return $new;
        });
    }

    /** the checks repeated under the lock : what was true before it may no longer be */
    public static function assertReplaceable(DsnDeclaration $declaration): void
    {
        if ($declaration->isSuperseded()) {
            throw new DsnAlreadySupersededException($declaration->id, (int) DsnDeclaration::withoutGlobalScopes()->where('company_id', $declaration->company_id)->where('supersedes_id', $declaration->id)->value('id'));
        }
        if ($declaration->hasUncertainOutcome()) { // accepted perhaps : a successor would be a second filing
            throw new \DomainException(__('workforce_errors.dsn_outcome_uncertain', ['p1' => $declaration->id]));
        }
        if ($declaration->establishedReceived()) { // M-D.2 : the organisation holds it — a successor would be a second filing
            throw new \DomainException(__('workforce_errors.dsn_established_received', ['p1' => $declaration->id]));
        }
        if (in_array($declaration->status, [DsnDeclaration::STATUS_SUBMITTED, DsnDeclaration::STATUS_ACCEPTED], true)) {
            throw new \DomainException(__('workforce_errors.dsn_cannot_regenerate', ['p1' => $declaration->status]));
        }
        if (! $declaration->mustBeSuperseded()) {
            throw new \DomainException(__('workforce_errors.dsn_supersession_not_needed', ['p1' => $declaration->id]));
        }
    }
}
