<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\Alerts\PlatformAlert;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\Models\Company;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * ADR-974.8 (browser recipe) — a published volume that cannot be read is signalled to the platform ONCE per cause and
 * volume (the storage root : once for the whole storage), never once per click : the alert is raised, or reopened when
 * it had been closed ; while it is open, further attempts add nothing to it (each attempt stays in the audit trail).
 * Its metadata names the extraction and the volume, never a path, a file name or a person.
 */
final class UnreachableVolumeAlert
{
    public const SOURCE = 'data_extract';

    /** @return bool true : raised now (or reopened) ; false : already open */
    public static function raise(Company $company, CompanyDataExportVolume $volume, string $reason): bool
    {
        $storageWide = $reason === VolumeFile::STORAGE_UNAVAILABLE;
        $targetType = $storageWide ? null : 'company_data_export_volume';
        $targetId = $storageWide ? null : (int) $volume->id;
        $fingerprint = PlatformAlert::fingerprint(self::SOURCE, $reason, $targetType, $targetId);
        try {
            PlatformAlert::create([
                'source' => self::SOURCE,
                'type' => $reason,
                'severity' => 'critical',
                'status' => 'active',
                'company_id' => $storageWide ? null : $company->id,
                'title' => match ($reason) {
                    VolumeFile::STORAGE_UNAVAILABLE => 'Data extract storage unavailable: published archives cannot be served',
                    VolumeFile::MISSING => 'A published data extract volume is missing',
                    default => 'A published data extract volume cannot be read',
                },
                'description' => 'Downloads are refused without sending any byte; the volume is NOT recorded as damaged and every check runs again at the next attempt. Check the storage mount, its configuration and permissions.',
                'metadata' => ['company_data_export_id' => (int) $volume->company_data_export_id, 'volume' => $volume->role === CompanyDataExportVolume::INDEX ? 'index' : (int) $volume->number, 'reason' => $reason],
                'target_type' => $targetType,
                'target_id' => $targetId,
                'fingerprint' => $fingerprint,
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return PlatformAlert::where('fingerprint', $fingerprint)->whereIn('status', ['resolved', 'dismissed'])
                ->update(['status' => 'active', 'resolved_at' => null, 'acknowledged_at' => null, 'acknowledged_by' => null, 'updated_at' => now()]) > 0;
        }
    }
}
