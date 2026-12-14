<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\RecentStepUp;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Core\DataExport\ArchiveConformity;
use Illuminate\Contracts\Session\Session;

/**
 * ADR-974.8 (P1c-5.9) — whether THIS person may receive THIS file of an extraction, now. One place, run in full at every
 * step : when a ticket is issued, when it is consumed, and once more right before the first byte (after the integrity
 * check, which may take a while). Never cached, never inferred from an earlier answer.
 *
 * In order (a refusal keeps its own reason) :
 *  1. the archive is delivered to this person (owner, or the designated recipient of an exceptional export) — 403 ;
 *  2. it is still available (status, expiry, revocation) — 410 ; no volume found damaged — 409 `archive_damaged` ;
 *  3. a recent strong authentication in this session (RecentStepUp : a fresh second-factor code, or for an account
 *     without one, a fresh password) — 403 `step_up_required` ;
 *  4. the requested file is well formed — 422 ;
 *  5. the content still complies with this person's rights : provenance, guarded/exposed datasets and their self
 *     scopes, every delivered document and historical version (P1b-7, P1c-1, P1c-5.8) — 403 ;
 *  6. the file is one this attempt PUBLISHED with a recorded SHA-256. An archive from before ADR-974.4 has no such
 *     record : no digest is ever invented from today's content — 403 `regeneration_required` (exports expire after
 *     `ttl_days`, so none is still downloadable in practice).
 */
final class DownloadAdmission
{
    /** accepted factors : the data export is the one place where an account without a second factor proves itself by password */
    public const FACTORS = [RecentStepUp::TOTP, RecentStepUp::PASSWORD];

    public const GUARD = 'web';

    /**
     * @return array{volume: CompanyDataExportVolume, multi: bool}|array{status: int, reason: string, message: string}
     */
    /**
     * @param  bool  $stepUp  false only to DESCRIBE what the person could do (P2 contract) : never to serve a byte
     * @param  bool  $documents  false : every check but the re-check of each delivered document (seconds on a large
     *                           archive, bench L) — for a list, or a first look before the integrity proof ; the FULL check
     *                           always runs when a ticket is issued and at the final point right before the first byte
     */
    public static function check(Company $company, User $user, CompanyDataExport $export, ?string $wanted, ?Session $session, bool $audit = true, bool $stepUp = true, bool $documents = true): array
    {
        if ((int) $export->company_id !== (int) $company->id || ! $export->isDeliveredTo($user, $company)) {
            return self::refuse(403, 'owner_only', 'companyExport.owner_only');
        }
        if (! $export->isDownloadable()) {
            return self::refuse(410, 'expired', 'companyExport.expired');
        }
        // P4-a (D-P4-4) — after the recovery window, only an archive requested BEFORE the deadline is still handed over (for
        // its normal availability) ; an authorised exceptional handover from Platform stays its own procedure
        if ($company->contract_recovery_until !== null && $export->origin !== CompanyDataExport::ORIGIN_EXCEPTIONAL
            && $export->created_at->gt($company->contract_recovery_until)
            && \App\Core\Billing\Closure\ContractClosureService::phase($company) === \App\Core\Billing\Closure\ContractClosure::CLOSED) {
            return self::refuse(403, 'contract_closed', 'contractClosure.export_after_deadline');
        }
        $published = $export->volumes()->get();
        if ($published->contains(fn ($v) => $v->integrity_failed_at !== null)) {
            return self::refuse(409, 'archive_damaged', 'companyExport.archive_damaged');
        }
        if ($stepUp && ($session === null || ! RecentStepUp::holds($session, $user, self::GUARD, self::FACTORS))) {
            return self::refuse(403, 'step_up_required', 'companyExport.step_up_required');
        }
        if ($wanted !== null && ! preg_match('/^(index|[1-9][0-9]{0,3})$/', $wanted)) {
            return self::refuse(422, 'volume_invalid', 'companyExport.volume_invalid');
        }
        $manifest = $export->manifest ?? [];
        if (ArchiveConformity::provenanceUnproven($manifest)) {
            return self::refuse(403, 'regeneration_required', 'companyExport.regeneration_required', $audit ? [$company, $export, ['result' => 'refused_provenance']] : null);
        }
        if (ArchiveConformity::rightsUnproven($company, $user, $manifest, $export->origin)) { // ADR-982 (O1)
            return self::refuse(403, 'regeneration_required', 'companyExport.regeneration_required', $audit ? [$company, $export, ['result' => 'refused_rights_unproven']] : null);
        }
        $datasets = collect(DataExtractRegistry::datasets())->keyBy('key');
        foreach ([...$manifest['guarded_datasets'] ?? [], ...$manifest['exposed_datasets'] ?? []] as $key) {
            $dataset = $datasets[$key] ?? null;
            $print = $manifest['self_scopes'][$key] ?? null; // ADR-966.13
            if ($dataset === null || ExposurePolicy::refusal($dataset, $company, $user, $export->origin) !== null
                || ($print !== null && ExposurePolicy::selfFingerprint($dataset, $company, $user->id) !== $print)) {
                return self::refuse(403, 'exposure_withdrawn', 'companyExport.exposure_withdrawn', $audit ? [$company, $export, ['result' => 'refused_exposure', 'dataset' => $key]] : null);
            }
        }
        if ($documents && ArchiveConformity::documentsWithdrawn($company, $user, $manifest, $export->origin)) {
            return self::refuse(403, 'exposure_withdrawn', 'companyExport.exposure_withdrawn', $audit ? [$company, $export, ['result' => 'refused_document']] : null);
        }
        if ($published->isEmpty()) {
            return self::refuse(403, 'regeneration_required', 'companyExport.regeneration_required', $audit ? [$company, $export, ['result' => 'refused_unverifiable']] : null);
        }
        $volume = match (true) {
            $wanted === null => $published->count() === 1 ? $published->first() : false,
            $wanted === 'index' => $published->firstWhere('role', CompanyDataExportVolume::INDEX),
            default => $published->first(fn ($v) => $v->role === CompanyDataExportVolume::DATA && $v->number === (int) $wanted),
        };
        if ($volume === false) {
            return self::refuse(422, 'volume_required', 'companyExport.volume_required');
        }
        if ($volume === null || ! is_string($volume->sha256) || ! preg_match('/^[0-9a-f]{64}$/', $volume->sha256)
            || ! str_starts_with($volume->path, 'company-exports/'.$company->id.'/')) { // this company's export area only
            return self::refuse(404, 'not_found', 'companyExport.volume_not_found');
        }

        return ['volume' => $volume, 'multi' => $published->count() > 1];
    }

    /** the stable name of the volume a ticket or an audit refers to */
    public static function volumeKey(CompanyDataExportVolume $volume): string
    {
        return $volume->role === CompanyDataExportVolume::INDEX ? 'index' : (string) $volume->number;
    }

    /** how an audit names the volume (as since ADR-974.4 : its number, or « index ») */
    public static function auditVolume(CompanyDataExportVolume $volume): int|string
    {
        return $volume->role === CompanyDataExportVolume::INDEX ? 'index' : (int) $volume->number;
    }

    public static function audit(Company $company, CompanyDataExport $export, array $metadata, string $severity = 'warning'): void
    {
        app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED, 'company_data_export', (string) $export->id, [
            'severity' => $severity, 'metadata' => $metadata,
        ]);
    }

    private static function refuse(int $status, string $reason, string $message, ?array $audit = null): array
    {
        if ($audit !== null) {
            self::audit(...$audit);
        }

        return ['status' => $status, 'reason' => $reason, 'message' => __($message)];
    }
}
