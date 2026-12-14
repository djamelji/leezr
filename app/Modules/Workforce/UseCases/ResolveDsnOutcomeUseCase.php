<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Storage\StoragePurpose;
use App\Core\Workforce\Dsn\DsnGatewayReturn;
use App\Core\Workforce\Dsn\Gateway\DsnPollingInterface;
use App\Core\Workforce\Dsn\Gateway\DsnGatewayInterface;
use App\Core\Workforce\DsnDeclaration;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * M-D.2 (2026-12-14) — the way out of an uncertain DSN transmission (no answer after sending, or polling timeout).
 *
 *  - lateAnswer() : the organisation answers after the timeout. Asked to the gateway only when real sending is on and the
 *    declaration carries the organisation's reference ; an explicit CCO / BAN is APPENDED to the history (late = true) —
 *    the declaration itself is never rewritten (ADR-981 : its proof stays what it was).
 *  - resolve() : an operator establishes the outcome from what the organisation shows (its portal, its mail) : decision
 *    received | not_received, a proof file and an explanation are REQUIRED, the author is recorded, the act is audited.
 *    « received » : the organisation holds it, the run is never filed again ; « not_received » : the run may be filed again
 *    (a new declaration, linked — ADR-981). A decision is final : the history is append-only, nothing is reopened.
 *
 * Nothing is sent anywhere ; no status is deduced ; no outcome is invented.
 */
class ResolveDsnOutcomeUseCase
{
    public const PROOF_MIMES = 'pdf,png,jpg,jpeg';

    public function __construct(private DsnGatewayInterface $gateway) {}

    /** the declaration awaits an established outcome */
    public static function isResolvable(DsnDeclaration $declaration): bool
    {
        return $declaration->outcomeToEstablish();
    }

    public function resolve(DsnDeclaration $declaration, int $actorId, string $decision, UploadedFile $proof, string $note, ?string $reference = null): DsnGatewayReturn
    {
        if (! in_array($decision, ['received', 'not_received'], true)) {
            throw new \DomainException(__('workforce_errors.dsn_resolution_decision_invalid'));
        }
        if (mb_strlen(trim($note)) < 10) {
            throw new \DomainException(__('workforce_errors.dsn_resolution_note_required'));
        }

        $company = Company::query()->findOrFail($declaration->company_id);
        // M-D.2 — the proof is analysed BEFORE anything is decided : infected, failed or unanalysable → no decision at all
        $stored = \App\Core\Documents\Scanning\ScannedUpload::store($company, $proof, "workforce/dsn/resolutions/{$declaration->company_id}/{$declaration->id}",
            'dsn', StoragePurpose::SystemMandatory, ['type' => 'dsn_declaration', 'id' => (string) $declaration->id, 'actor' => $actorId, 'label' => 'dsn_resolution']);

        return DB::transaction(function () use ($declaration, $actorId, $decision, $stored, $note, $reference) {
            // re-read under lock : two operators deciding at once — the second one is refused, never two decisions
            $fresh = DsnDeclaration::withoutGlobalScopes()->where('company_id', $declaration->company_id)->whereKey($declaration->id)->lockForUpdate()->firstOrFail();
            if (! self::isResolvable($fresh)) {
                throw new \DomainException(__('workforce_errors.dsn_resolution_not_applicable', ['p1' => $fresh->id]));
            }

            $row = DsnGatewayReturn::record($fresh, 'resolution', ['source' => 'operator', 'decision' => $decision,
                'gateway_status' => $fresh->gateway_status, 'reference' => $reference ? mb_substr($reference, 0, 120) : null,
                'proof_path' => $stored['path'], 'proof_scan_engine' => $stored['engine'], 'proof_scanned_at' => $stored['scanned_at'], 'note' => mb_substr(trim($note), 0, 2000), 'actor_id' => $actorId]);

            app(AuditLogger::class)->logCompany(companyId: $fresh->company_id, action: 'dsn_declaration.outcome_resolved', targetType: 'dsn_declaration',
                targetId: (string) $fresh->id, options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.dsn', 'decision' => $decision,
                    'previous_gateway_status' => $fresh->gateway_status, 'period_month' => $fresh->period_month, 'history_id' => $row->id]]);

            return $row;
        });
    }

    /** @return 'recorded'|'pending'|'skipped' */
    public function lateAnswer(DsnDeclaration $declaration, int $actorId): string
    {
        if ($declaration->gateway_status !== 'poll_timeout' || ! self::isResolvable($declaration) || blank($declaration->submission_reference)
            || ! config('workforce.dsn.submit_enabled', false) || ! $this->gateway instanceof DsnPollingInterface) {
            return 'skipped';
        }

        $answer = $this->gateway->poll($declaration->submission_reference);
        if (! $answer->terminal || ! in_array($answer->gatewayStatus, ['cco_accepted', 'ban_rejected'], true)) {
            return 'pending'; // still nothing explicit : nothing recorded, nothing deduced
        }

        $kind = $answer->gatewayStatus === 'cco_accepted' ? 'cco' : 'ban';
        $row = DsnGatewayReturn::record($declaration, $kind, ['late' => true, 'gateway_status' => $answer->gatewayStatus,
            'reference' => $declaration->submission_reference, 'report_path' => $answer->businessReportPath,
            'note' => $answer->errorMessage ? mb_substr($answer->errorMessage, 0, 500) : null, 'actor_id' => $actorId]);
        app(AuditLogger::class)->logCompany(companyId: $declaration->company_id, action: 'dsn_declaration.late_answer', targetType: 'dsn_declaration',
            targetId: (string) $declaration->id, options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.dsn.poll',
                'gateway_status' => $answer->gatewayStatus, 'history_id' => $row?->id]]);

        return 'recorded';
    }
}
