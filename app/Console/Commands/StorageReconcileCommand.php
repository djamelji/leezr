<?php

namespace App\Console\Commands;

use App\Core\Storage\StoragePurpose;
use App\Core\Storage\StoredFile;
use App\Core\Storage\StoredFileReferences;
use App\Core\Storage\TenantStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-963 — reconciles the canonical storage registry with the business references and the disk.
 *
 * PREVIEW by default (writes nothing). --apply registers the referenced files that exist and are not yet registered
 * (backfill, attributed ONLY through the company of the business row that references them) and recomputes each counter
 * from the registry under the company's lock. It NEVER deletes a physical file and never guesses an owner : an
 * unattributable or contradictory file stays an explicit anomaly.
 *
 * Concurrency : registration is idempotent on the physical identity (a file confirmed meanwhile by an upload is not
 * registered twice) and each counter is recomputed under the same lock the uploads take, so an upload made during the
 * run is neither lost nor counted twice.
 */
class StorageReconcileCommand extends Command
{
    protected $signature = 'storage:reconcile {--company= : one company id} {--apply : register missing files and fix the counters (never deletes)} {--scan : also walk documents/{company}/ on disk for unreferenced files} {--json}';

    protected $description = 'Reconcile the canonical storage registry with business references and the disk (preview by default)';

    /** table => [path column, category] — the business references integrated in 5bis-1 (5bis-2 extends the list) */
    private const REFERENCES = [
        'member_documents' => ['file_path', 'documents'],
        'company_documents' => ['file_path', 'documents'],
        'document_versions' => ['file_path', 'document_versions'],
    ];

    public function handle(TenantStorage $storage): int
    {
        $apply = (bool) $this->option('apply');
        $only = $this->option('company') ? (int) $this->option('company') : null;
        $report = ['mode' => $apply ? 'apply' : 'preview', 'registered' => 0, 'anomalies' => [], 'counters' => []];
        $add = function (string $type, array $data) use (&$report) {
            $report['anomalies'][] = ['type' => $type] + $data;
        };

        // 1. Business references → registry (one physical identity may be referenced by several rows : counted once)
        $byPath = [];
        foreach (self::REFERENCES as $table => [$column, $category]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            DB::table($table)->when($only, fn ($q) => $q->where('company_id', $only))->whereNotNull($column)
                ->select(['id', 'company_id', $column.' as path', 'file_size_bytes'])->orderBy('id')
                ->chunk(500, function ($rows) use (&$byPath, $table, $category) {
                    foreach ($rows as $r) {
                        $byPath[$r->path][] = ['table' => $table, 'id' => $r->id, 'company_id' => (int) $r->company_id, 'size' => $r->file_size_bytes, 'category' => $category];
                    }
                });
        }

        foreach ($byPath as $path => $refs) {
            $companies = array_values(array_unique(array_column($refs, 'company_id')));
            if (count($companies) > 1) {
                $add('contradictory_attribution', ['path' => $path, 'companies' => $companies]); // never attributed arbitrarily

                continue;
            }
            if (count($refs) > 1) {
                $add('multiple_references', ['path' => $path, 'references' => array_map(fn ($r) => $r['table'].'#'.$r['id'], $refs)]);
            }
            $fs = Storage::disk('local');
            if (! $fs->exists($path)) {
                $add('reference_without_file', ['path' => $path, 'company_id' => $companies[0], 'references' => array_map(fn ($r) => $r['table'].'#'.$r['id'], $refs)]);

                continue;
            }
            $size = (int) $fs->size($path);
            foreach ($refs as $r) {
                if ($r['size'] !== null && (int) $r['size'] !== $size) {
                    $add('size_mismatch', ['path' => $path, 'reference' => $r['table'].'#'.$r['id'], 'recorded' => (int) $r['size'], 'on_disk' => $size]);
                }
            }
            $registered = StoredFile::query()->where('path_hash', StoredFile::hashOf('local', $path))->first();
            if ($registered && (int) $registered->company_id !== $companies[0]) {
                $add('contradictory_attribution', ['path' => $path, 'registry_company' => $registered->company_id, 'reference_company' => $companies[0]]);
            } elseif (! $registered) {
                $add('unregistered_file', ['path' => $path, 'company_id' => $companies[0], 'bytes' => $size]);
                if ($apply) {
                    // a version is the category of the file if ANY reference is only a version
                    $category = collect($refs)->contains(fn ($r) => $r['category'] === 'documents') ? 'documents' : 'document_versions';
                    $storage->adopt($companies[0], 'local', $path, $category, StoragePurpose::Optional, 'backfill') && $report['registered']++;
                }
            }
        }

        // 2. Registry → references and disk
        StoredFile::query()->when($only, fn ($q) => $q->where('company_id', $only))->where('status', 'active')->orderBy('id')
            ->chunk(500, function ($files) use ($add) {
                foreach ($files as $f) {
                    if (! Storage::disk($f->disk)->exists($f->path)) {
                        $add('registered_file_missing', ['path' => $f->path, 'company_id' => $f->company_id]);
                    } elseif (StoredFileReferences::count($f->path) === 0 && ! $f->temporary) {
                        $add('file_without_reference', ['path' => $f->path, 'company_id' => $f->company_id, 'bytes' => $f->size_bytes]);
                    }
                }
            });
        StoredFile::query()->when($only, fn ($q) => $q->where('company_id', $only))->where('status', 'reserved')->where('reserved_until', '<', now())
            ->each(fn ($f) => $add('abandoned_reservation', ['path' => $f->path, 'company_id' => $f->company_id, 'reserved_until' => (string) $f->reserved_until]));

        // 3. Optional disk walk : files under documents/{company}/ nobody references (attributed by the path prefix only)
        if ($this->option('scan')) {
            foreach (Storage::disk('local')->allFiles('documents') as $path) {
                if (str_starts_with($path, 'documents/generated/') || str_starts_with($path, 'documents/signed/')) {
                    continue; // system producers : 5bis-2
                }
                if (! isset($byPath[$path]) && ! StoredFile::query()->where('path_hash', StoredFile::hashOf('local', $path))->exists()) {
                    $seg = explode('/', $path)[1] ?? null;
                    $add(ctype_digit((string) $seg) ? 'orphan_file' : 'unattributable_file', ['path' => $path, 'company_id' => ctype_digit((string) $seg) ? (int) $seg : null]);
                }
            }
        }

        // 4. Counters recomputed from the registry (written under the lock with --apply)
        $companyIds = $only ? [$only] : DB::table('companies')->pluck('id')->all();
        foreach ($companyIds as $cid) {
            [$before, $after] = TenantStorage::recount((int) $cid, $apply);
            $drift = ($before['quota_bytes'] ?? 0) !== $after['quota_bytes'] || ($before['total_bytes'] ?? 0) !== $after['total_bytes'];
            if ($drift) {
                $add('counter_drift', ['company_id' => (int) $cid, 'recorded' => $before['quota_bytes'] ?? 0, 'registry' => $after['quota_bytes']]);
            }
            $report['counters'][] = ['company_id' => (int) $cid, 'quota_bytes' => $after['quota_bytes'], 'total_bytes' => $after['total_bytes'],
                'legacy_bytes' => (int) DB::table('member_documents')->where('company_id', $cid)->sum('file_size_bytes') + (int) DB::table('company_documents')->where('company_id', $cid)->sum('file_size_bytes')];
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info(sprintf('%s — %d anomalies, %d files registered.', strtoupper($report['mode']), count($report['anomalies']), $report['registered']));
            foreach (collect($report['anomalies'])->groupBy('type') as $type => $items) {
                $this->line(sprintf('  %-28s %d', $type, $items->count()));
            }
        }

        return self::SUCCESS;
    }
}
