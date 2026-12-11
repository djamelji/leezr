<?php

namespace App\Core\Storage;

use App\Console\Commands\StorageReconcileCommand;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-963 addendum 3 — what the Platform sees of storage : the canonical counters (exact), the registry volumes by
 * nature (exact), and the last surveillance run (dated : anomalies, quarantine, volume capacity). Nothing walks the
 * disk when a screen opens ; no path, no document name, no content is projected.
 */
class StorageSupervisionReadModel
{
    public static function forCompany(Company $company): array
    {
        $u = CompanyStorageUsage::query()->find($company->id);
        $limit = TenantStorage::limitBytes($company);
        $active = StoredFile::query()->where('company_id', $company->id)->where('status', 'active');
        $run = self::lastRun();
        $anomalies = $run ? (json_decode($run->companies ?? '[]', true)[(string) $company->id] ?? []) : [];

        return [
            'commercial' => StorageQuotaService::describe($company, (int) ($u?->quota_bytes ?? 0), (int) ($u?->reserved_bytes ?? 0), $limit, (int) ($u?->quota_bytes ?? 0)),
            'physical_bytes' => (int) ($u?->total_bytes ?? 0),
            'retained_bytes' => (int) (clone $active)->where('quota_exclusion', 'retained')->sum('size_bytes'),
            'unreferenced_bytes' => (int) (clone $active)->where('quota_exclusion', 'unreferenced')->sum('size_bytes'),
            'temporary_bytes' => (int) ($u?->temporary_bytes ?? 0),
            'reserved_bytes' => (int) ($u?->reserved_bytes ?? 0),
            'categories' => collect($u?->by_category ?? [])->filter()->sortDesc()->map(fn ($b, $k) => ['key' => (string) $k, 'bytes' => (int) $b])->values()->all(),
            'anomalies' => self::anomalyList($anomalies),
            'measured_at' => $run?->ran_at,
            'canonical' => (bool) config('documents.storage_canonical'),
        ];
    }

    public static function overview(): array
    {
        $run = self::lastRun();
        $summary = $run ? json_decode($run->summary, true) : null;
        $perCompanyAnomalies = $run ? json_decode($run->companies ?? '[]', true) : [];

        $rows = CompanyStorageUsage::query()->get()->keyBy('company_id');
        $ids = $rows->keys()->merge(array_keys($perCompanyAnomalies))->unique()->values();
        $companies = Company::query()->whereIn('id', $ids)->get(['id', 'name', 'slug', 'plan_key'])->keyBy('id');
        $list = $ids->map(function ($id) use ($rows, $companies, $perCompanyAnomalies) {
            $company = $companies->get($id);
            if (! $company) {
                return null;
            }
            $used = (int) ($rows->get($id)?->quota_bytes ?? 0);
            $limit = TenantStorage::limitBytes($company);

            return [
                'id' => (int) $id, 'name' => $company->name,
                'used_bytes' => $used, 'limit_bytes' => $limit,
                'physical_bytes' => (int) ($rows->get($id)?->total_bytes ?? 0),
                'percentage' => $limit > 0 ? round($used / $limit * 100, 1) : null,
                'state' => StorageQuotaService::state($used, $limit),
                'anomalies' => array_sum($perCompanyAnomalies[(string) $id] ?? []),
            ];
        })->filter()->sortByDesc('used_bytes')->values();

        $active = StoredFile::query()->where('status', 'active');

        return [
            'totals' => [ // exact : the registry, now
                'commercial_bytes' => (int) (clone $active)->where('counts_quota', true)->sum('size_bytes'),
                'attributable_bytes' => (int) (clone $active)->whereNotNull('company_id')->sum('size_bytes'),
                'platform_bytes' => (int) (clone $active)->whereNull('company_id')->sum('size_bytes'),
                'temporary_bytes' => (int) (clone $active)->where('temporary', true)->sum('size_bytes'),
                'retained_bytes' => (int) (clone $active)->where('quota_exclusion', 'retained')->sum('size_bytes'),
                'unreferenced_bytes' => (int) (clone $active)->where('quota_exclusion', 'unreferenced')->sum('size_bytes'),
                'reserved_bytes' => (int) StoredFile::query()->where('status', 'reserved')->sum('size_bytes'),
                'companies_over_quota' => $list->where('state', 'over')->count(),
                'companies_full' => $list->where('state', 'full')->count(),
                'companies_near' => $list->where('state', 'near')->count(),
            ],
            'last_run' => $summary ? [ // measured : dated, from the last surveillance run
                'ran_at' => $run->ran_at, 'mode' => $run->mode, 'scanned' => (bool) ($summary['scanned'] ?? false),
                'quarantine_bytes' => $summary['quarantine_bytes'] ?? null,
                'orphan_bytes' => (int) ($summary['orphan_bytes'] ?? 0),
                'volume_free_bytes' => $summary['volume_free_bytes'] ?? null,
                'volume_total_bytes' => $summary['volume_total_bytes'] ?? null,
                'anomalies' => self::anomalyList($summary['anomalies'] ?? []),
            ] : null,
            'companies' => $list->all(),
            'canonical' => (bool) config('documents.storage_canonical'),
        ];
    }

    /** [{type, count, severity}] — severity : info (expected, counted once) | metadata | anomaly. */
    private static function anomalyList(array $counts): array
    {
        return collect($counts)->map(fn ($n, $type) => ['type' => (string) $type, 'count' => (int) $n,
            'severity' => StorageReconcileCommand::SEVERITY[$type] ?? 'anomaly'])->sortByDesc('count')->values()->all();
    }

    private static function lastRun(): ?object
    {
        return Schema::hasTable('storage_reconcile_runs')
            ? DB::table('storage_reconcile_runs')->orderByDesc('ran_at')->orderByDesc('id')->first() : null;
    }
}
