<?php

namespace App\Core\Storage;

use App\Core\Billing\CompanyEntitlements;
use App\Core\Documents\CompanyDocument;
use App\Core\Documents\MemberDocument;
use App\Core\Models\Company;

/**
 * ADR-169 Phase 4 / ADR-174: Storage quota enforcement.
 * Sums both member_documents and company_documents.
 */
class StorageQuotaService
{
    public static function usage(Company $company): array
    {
        if (config('documents.storage_canonical')) {
            // ADR-963 — the canonical counter (every physical file of the company, counted once ; reservations aside)
            $u = CompanyStorageUsage::query()->find($company->id);
            $limit = TenantStorage::limitBytes($company);

            return self::describe($company, (int) ($u?->quota_bytes ?? 0), (int) ($u?->reserved_bytes ?? 0), $limit, (int) ($u?->quota_bytes ?? 0)) + [
                'temporary_bytes' => (int) ($u?->temporary_bytes ?? 0), 'total_bytes' => (int) ($u?->total_bytes ?? 0),
                'by_category' => $u?->by_category ?? [], 'canonical' => true,
                'categories' => self::commercialCategories($company),
            ];
        }
        $usedBytes = self::totalUsedBytes($company);
        $limitGb = CompanyEntitlements::storageQuotaGb($company);
        $limitBytes = $limitGb * 1024 * 1024 * 1024;

        return [
            'used_bytes' => $usedBytes,
            'limit_bytes' => $limitBytes,
            'used_display' => self::formatBytes($usedBytes),
            'limit_display' => "{$limitGb} GB",
            'percentage' => $limitBytes > 0 ? round($usedBytes / $limitBytes * 100, 1) : 0,
            'warning' => $limitBytes > 0 && ($usedBytes / $limitBytes) >= 0.8,
            'blocked' => $limitBytes > 0 && $usedBytes >= $limitBytes,
            'remaining_bytes' => $limitBytes > 0 ? max(0, $limitBytes - $usedBytes) : null,
            'over_bytes' => $limitBytes > 0 ? max(0, $usedBytes - $limitBytes) : 0,
            'state' => self::state($usedBytes, $limitBytes),
        ];
    }

    /**
     * ADR-963 addendum 3 — the one quota state every screen shows (no competing computation in the frontend) :
     * unlimited | empty | normal | near (≥ 80 %) | full (= limit) | over (above : optional deposits refused,
     * mandatory documents still accepted).
     */
    public static function state(int $usedBytes, int $limitBytes): string
    {
        return match (true) {
            $limitBytes <= 0 => 'unlimited',
            $usedBytes > $limitBytes => 'over',
            $usedBytes === $limitBytes => 'full',
            $usedBytes === 0 => 'empty',
            $usedBytes >= 0.8 * $limitBytes => 'near',
            default => 'normal',
        };
    }

    /** Commercial consumption by category (active files counted in the quota), largest first — an indexed SQL sum. */
    public static function commercialCategories(Company $company): array
    {
        return StoredFile::query()->where('company_id', $company->id)->where('status', 'active')->where('counts_quota', true)
            ->groupBy('category')->selectRaw('category, SUM(size_bytes) as bytes')->orderByDesc('bytes')->get()
            ->map(fn ($r) => ['key' => (string) $r->category, 'bytes' => (int) $r->bytes, 'display' => self::formatBytes((int) $r->bytes)])
            ->filter(fn ($c) => $c['bytes'] > 0)->values()->all();
    }

    /**
     * ADR-173: Check if a delta (bytes change) is allowed by the storage quota.
     *
     * Convention: limitBytes = 0 means unlimited (never blocked).
     * A negative delta (smaller replacement) is always allowed.
     * The check is on the PROJECTED final state, not the current usage.
     */
    public static function checkDelta(Company $company, int $delta): array
    {
        $usedBytes = self::totalUsedBytes($company);
        $limitGb = CompanyEntitlements::storageQuotaGb($company);
        $limitBytes = $limitGb * 1024 * 1024 * 1024;

        $projectedBytes = $usedBytes + $delta;
        $remainingBytes = $limitBytes > 0 ? max(0, $limitBytes - $usedBytes) : PHP_INT_MAX;

        // Convention: 0 = unlimited → always allowed
        // Negative delta → always allowed (replacement with smaller file)
        $allowed = $limitBytes === 0 || $delta <= 0 || $projectedBytes <= $limitBytes;

        return [
            'allowed' => $allowed,
            'used_bytes' => $usedBytes,
            'limit_bytes' => $limitBytes,
            'projected_bytes' => $projectedBytes,
            'remaining_bytes' => $remainingBytes,
            'used_display' => self::formatBytes($usedBytes),
            'limit_display' => $limitBytes > 0 ? "{$limitGb} GB" : 'Unlimited',
        ];
    }

    /**
     * ADR-963 — the legacy decision used by TenantStorage until the canonical switch : the WHOLE new file counts
     * (replaced files are kept as versions, so a replacement grows storage by its full size).
     */
    public static function legacyCheck(Company $company, int $bytes): array
    {
        $used = self::totalUsedBytes($company);
        $limit = TenantStorage::limitBytes($company);

        return self::describe($company, $used, 0, $limit, $used + $bytes);
    }

    /** Shape shared by the quota answers (422 payload, Company display). */
    public static function describe(Company $company, int $usedBytes, int $reservedBytes, int $limitBytes, int $projectedBytes): array
    {
        return [
            'allowed' => $limitBytes === 0 || $projectedBytes <= $limitBytes,
            'used_bytes' => $usedBytes,
            'reserved_bytes' => $reservedBytes,
            'limit_bytes' => $limitBytes,
            'projected_bytes' => $projectedBytes,
            'remaining_bytes' => $limitBytes > 0 ? max(0, $limitBytes - $usedBytes - $reservedBytes) : PHP_INT_MAX,
            'used_display' => self::formatBytes($usedBytes),
            'limit_display' => $limitBytes > 0 ? (int) ($limitBytes / 1073741824).' GB' : 'Unlimited',
            'percentage' => $limitBytes > 0 ? round($usedBytes / $limitBytes * 100, 1) : 0,
            'warning' => $limitBytes > 0 && ($usedBytes / $limitBytes) >= 0.8,
            'blocked' => $limitBytes > 0 && $usedBytes >= $limitBytes,
            'over_bytes' => $limitBytes > 0 ? max(0, $usedBytes - $limitBytes) : 0,
            'remaining_display' => $limitBytes > 0 ? self::formatBytes(max(0, $limitBytes - $usedBytes - $reservedBytes)) : null,
            'over_display' => self::formatBytes($limitBytes > 0 ? max(0, $usedBytes - $limitBytes) : 0),
            'state' => self::state($usedBytes, $limitBytes),
        ];
    }

    private static function totalUsedBytes(Company $company): int
    {
        $memberBytes = (int) MemberDocument::where('company_id', $company->id)->sum('file_size_bytes');
        $companyBytes = (int) CompanyDocument::where('company_id', $company->id)->sum('file_size_bytes');

        return $memberBytes + $companyBytes;
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }
        if ($bytes < 1024 * 1024 * 1024) {
            return round($bytes / (1024 * 1024), 1).' MB';
        }

        return round($bytes / (1024 * 1024 * 1024), 2).' GB';
    }
}
