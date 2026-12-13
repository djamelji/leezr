<?php

namespace App\Modules\Core\DataExport\Contract;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Core\DataExport\ArchiveConformity;
use App\Modules\Core\DataExport\Download\DownloadAdmission;

/**
 * ADR-974.8 (P1c-5.9) — the P2 contract of an extraction, version 1. A READ of the canonical business state (status,
 * recoveries, lease, deferral proof, published volumes) : never a second state machine, never an invented progress.
 *
 *  - state : awaiting_approval · queued · waiting_lock · recovery_scheduled · generating · ready · partial · failed ·
 *    rejected · revoked · expired · regeneration_required. « finalizing » is NOT exposed : the publication is one
 *    transaction (ADR-974.2), there is no observable instant between the last byte written and the archive published.
 *    « waiting_lock » only with its proof (lock_deferred_at, set by the fenced rotation of a deferral).
 *  - never a path, a disk, a dispatch token, a lease owner, a credential, an abandoned artefact or a raw error message.
 *  - actions : what THIS viewer may do now, computed by the same admission as the download (without the step-up, which
 *    is announced separately : it is a proof of identity, not a right).
 */
final class DataExtractResource
{
    public const VERSION = 1;

    public const STATES = ['awaiting_approval', 'queued', 'waiting_lock', 'recovery_scheduled', 'generating', 'ready', 'partial', 'failed',
        'rejected', 'revoked', 'expired', 'regeneration_required'];

    /** @param  'company'|'platform'  $audience */
    /** @param  bool  $full  the detail re-checks every delivered document ; a list does not (seconds per large archive) */
    public static function make(CompanyDataExport $e, string $audience, ?Company $company = null, ?User $viewer = null, bool $full = true): array
    {
        $volumes = in_array($e->status, CompanyDataExport::AVAILABLE, true) ? $e->volumes()->get() : collect();
        $state = self::state($e);
        $damaged = $volumes->contains(fn ($v) => $v->integrity_failed_at !== null);
        // physical availability : known for everyone, independent of the person who reads it
        $available = in_array($state, ['ready', 'partial'], true) && ! $damaged && $volumes->isNotEmpty();
        $access = $audience === 'company' && $company && $viewer ? self::access($e, $company, $viewer, $full, $available) : null;
        $offered = in_array($access['result'] ?? null, ['allowed', 'to_confirm'], true);
        $manifest = $e->manifest ?? [];
        $restricted = $audience === 'company' && $company && $viewer && ! $e->isDeliveredTo($viewer, $company);

        return [
            'contract_version' => self::VERSION,
            'id' => $e->id,
            'origin' => $e->origin ?? CompanyDataExport::ORIGIN_OWNER,
            'state' => $state,
            'selection' => $e->selection === null ? null : ['modules' => array_values($e->selection['modules'] ?? [])], // ADR-982 : what was asked (null = complete)
            'outcome' => match ($e->status) {
                CompanyDataExport::READY => 'complete', CompanyDataExport::PARTIAL => 'partial', CompanyDataExport::FAILED => 'failed',
                CompanyDataExport::REJECTED => 'rejected', default => in_array($e->status, [CompanyDataExport::EXPIRED, CompanyDataExport::REVOKED], true) && $e->finished_at ? 'produced' : null,
            },
            'requested_at' => $e->created_at?->toIso8601String(),
            'generated_at' => in_array($state, ['queued', 'waiting_lock', 'recovery_scheduled', 'generating', 'awaiting_approval', 'rejected'], true) ? null : $e->finished_at?->toIso8601String(),
            'expires_at' => $e->expires_at?->toIso8601String(),
            'requested_by' => $e->requester ? trim($e->requester->first_name.' '.$e->requester->last_name) : null,
            'recipient' => $e->recipient ? trim($e->recipient->first_name.' '.$e->recipient->last_name) : null,
            'generation' => [
                'attempt' => in_array($e->status, CompanyDataExport::IN_PROGRESS, true) || (int) $e->recoveries > 0 ? (int) $e->recoveries + 1 : null,
                'max_attempts' => max(1, (int) config('company_lifecycle.export.max_attempts', 3)),
                'last_reason' => $e->last_error, // a stable code (ExtractFailure), never a message
            ],
            // P2 : what is missing names categories (discipline, pay…) and counts them : said only to whom the archive is delivered —
            // a supervisor of another person's archive learns neither which categories nor how many (restricted)
            'datasets' => [
                'files' => $manifest['files_total'] ?? (isset($manifest['files']) ? count($manifest['files']) : null), // measured by the builder, null before
                'missing' => $restricted ? [] : array_values(array_map(fn ($m) => array_intersect_key($m, array_flip(['part', 'reason', 'count'])), $manifest['missing'] ?? [])),
                'restricted' => $restricted,
            ],
            'size_bytes' => $e->size_bytes,
            'integrity' => $e->integrityState($volumes), // published before ADR-974.4 : unverifiable, never served
            'volumes' => $volumes->map(fn (CompanyDataExportVolume $v) => [
                'volume' => $v->role === CompanyDataExportVolume::INDEX ? 'index' : (int) $v->number, 'role' => $v->role, 'size_bytes' => (int) $v->size_bytes,
                'sha256' => $v->sha256, 'integrity' => $v->integrity_failed_at ? 'damaged' : 'published',
            ])->values()->all(),
            'downloads' => ['count' => (int) $e->download_count, 'last_at' => $e->downloaded_at?->toIso8601String()],
            'available' => $available, // the archive exists, is intact and not expired : says nothing of who may receive it
            'reason' => $available ? null : self::reason($e, $state, $damaged, $volumes->isEmpty()),
            // this person's access, as known when the resource is read : never a guarantee. The download decides on its own,
            // at the request (ticket) and again right before its first byte, with every check
            'access' => $access,
            // potential : what may be attempted. P2 : withdrawing an available archive (owner, data_extract.supervise) — never a download
            'actions' => [...($offered ? ['download'] : []),
                ...($audience === 'company' && $company && $viewer && $available && \App\Modules\Core\DataExport\Http\DataExtractController::supervises($company, $viewer) ? ['revoke'] : [])],
            'requires_step_up' => $offered, // every download proves a recent strong authentication (ADR-974.8)
        ];
    }

    public static function state(CompanyDataExport $e): string
    {
        return match ($e->status) {
            CompanyDataExport::PENDING => match (true) {
                $e->lock_deferred_at !== null => 'waiting_lock',
                (int) $e->recoveries > 0 => 'recovery_scheduled',
                default => 'queued',
            },
            CompanyDataExport::RUNNING => 'generating',
            CompanyDataExport::READY, CompanyDataExport::PARTIAL => match (true) {
                ! $e->isDownloadable() => 'expired',
                ArchiveConformity::provenanceUnproven($e->manifest ?? []) => 'regeneration_required',
                default => $e->status,
            },
            default => $e->status, // awaiting_approval, rejected, failed, revoked, expired
        };
    }

    /** a stable, non-sensitive reason why nothing can be downloaded (audience without a person : platform) */
    private static function reason(CompanyDataExport $e, string $state, bool $damaged, bool $unverifiable = false): ?string
    {
        return match (true) {
            $damaged && in_array($state, ['ready', 'partial'], true) => 'archive_damaged',
            $unverifiable && in_array($state, ['ready', 'partial'], true) => 'integrity_unverifiable', // published before ADR-974.4
            $state === 'failed' => 'generation_failed',
            in_array($state, ['expired', 'revoked', 'rejected', 'regeneration_required'], true) => $state,
            default => null,
        };
    }

    /**
     * check : full (every delivered document re-checked for this person) | summary (a list : every check but that one).
     * result : allowed (full check passed) | to_confirm (summary passed : the per-document check is still to run) | refused.
     * A refusal on the summary is final : the full check only adds checks.
     *
     * @return array{check: string, result: string, reason: ?string, decided_at_download: true}
     */
    private static function access(CompanyDataExport $e, Company $company, User $viewer, bool $full, bool $available): array
    {
        $check = $full ? 'full' : 'summary';
        if (! $available) {
            return ['check' => $check, 'result' => 'refused', 'reason' => null, 'decided_at_download' => true]; // see the resource's reason
        }
        $r = DownloadAdmission::check($company, $viewer, $e, null, null, audit: false, stepUp: false, documents: $full);
        $passed = isset($r['volume']) || ($r['reason'] ?? null) === 'volume_required'; // a multi-volume archive : every volume is offered

        return ['check' => $check, 'result' => $passed ? ($full ? 'allowed' : 'to_confirm') : 'refused',
            'reason' => $passed ? null : ($r['reason'] ?? 'refused'), 'decided_at_download' => true];
    }
}
