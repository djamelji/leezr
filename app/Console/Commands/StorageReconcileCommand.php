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

    /** [table.column, category, recorded size column|null] — the business references of integrated producers */
    private const REFERENCES = [
        ['member_documents.file_path', 'documents', 'file_size_bytes'],
        ['company_documents.file_path', 'documents', 'file_size_bytes'],
        ['document_versions.file_path', 'document_versions', 'file_size_bytes'],
        ['generated_documents.file_path', 'generated', 'file_size_bytes'],
        ['workforce_signature_requests.signed_document_path', 'signed', null],
        ['workforce_absence_documents.path', 'absences', 'size'],
        ['workforce_expenses.receipt_path', 'expenses', 'receipt_size'],
        ['workforce_discipline_case_documents.path', 'discipline', 'size'],
        ['workforce_work_incident_documents.path', 'discipline', 'size'],
        ['payslip_import_items.file_path', 'payroll', null],
        ['payslip_import_items.source_file_path', 'payroll', null],
        ['published_payslips.file_path', 'payroll', null], // its recorded size is always 0 (inventory) : not compared
        ['dsn_declarations.file_path', 'dsn', null],
        ['dsn_declarations.technical_receipt_path', 'dsn', null],
        ['dsn_declarations.business_report_path', 'dsn', null],
    ];

    /** table => list of [JSON column, dotted node (a list or one object, null = root), path key, category] */
    private const JSON_REFERENCES = [
        'workforce_signature_requests' => [['metadata', 'revisions', 'path', 'signed']], // PAdES revisions
        'workforce_presence_incidents' => [['justification_document', null, 'path', 'presence']],
        'workforce_leave_requests' => [['metadata', 'justification', 'path', 'absences']], // lot 3 justification
        'dsn_declarations' => [['gateway_metadata', null, 'target_path', 'dsn']], // transmitted copy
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
        foreach (self::REFERENCES as [$source, $category, $sizeColumn]) {
            [$table, $column] = explode('.', $source);
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            DB::table($table)->when($only, fn ($q) => $q->where('company_id', $only))->whereNotNull($column)->where($column, '!=', '')
                ->select(array_filter(['id', 'company_id', $column.' as path', $sizeColumn ? $sizeColumn.' as size' : null]))->orderBy('id')
 ->chunk(500, function ($rows) use (&$byPath, $table, $category) {
                    foreach ($rows as $r) {
                        $byPath[$r->path][] = ['table' => $table, 'id' => $r->id, 'company_id' => (int) $r->company_id, 'size' => $r->size ?? null, 'category' => $category];
                    }
                });
        }
        foreach (self::JSON_REFERENCES as $table => $specs) {
            foreach ($specs as [$column, $node, $key, $category]) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    continue;
                }
                DB::table($table)->when($only, fn ($q) => $q->where('company_id', $only))->whereNotNull($column)->select(['id', 'company_id', $column])->orderBy('id')
                    ->chunk(500, function ($rows) use (&$byPath, $table, $column, $node, $key, $category) {
                        foreach ($rows as $r) {
                            $data = json_decode((string) $r->{$column}, true);
                            $items = $node === null ? $data : data_get($data, $node);
                            $items = is_array($items) && array_is_list($items) ? $items : [$items];
                            foreach ($items as $item) {
                                if (is_array($item) && is_string($item[$key] ?? null) && $item[$key] !== '') {
                                    $byPath[$item[$key]][] = ['table' => $table.'.'.$column, 'id' => $r->id, 'company_id' => (int) $r->company_id, 'size' => null, 'category' => $category];
                                }
                            }
                        }
                    });
            }
        }

        foreach ($byPath as $path => $refs) {
            $companies = array_values(array_unique(array_column($refs, 'company_id')));
            if (count($companies) > 1) {
                $add('contradictory_attribution', ['path' => $path, 'companies' => $companies]); // never attributed arbitrarily

                continue;
            }
            // the same physical file used by rows of DIFFERENT tables (vault copy of a generated document, published
            // payslip = its segment…) : counted ONCE, reported for information ; several rows of one table (segments of a
            // same source) are the normal case
            if (count(array_unique(array_map(fn ($r) => strtok($r['table'], '.'), $refs))) > 1) {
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
                    $category = collect(['signed', 'generated', 'documents', 'document_versions', 'payroll', 'dsn', 'discipline', 'absences', 'expenses', 'presence'])->first(fn ($c) => collect($refs)->contains('category', $c));
                    $storage->adopt($companies[0], 'local', $path, $category, StoragePurpose::Optional, 'backfill') && $report['registered']++;
                }
            }
        }

        // 2. Registry → references and disk
        StoredFile::query()->when($only, fn ($q) => $q->where('company_id', $only))->where('status', 'active')->orderBy('id')
            ->chunk(500, function ($files) use ($add, $apply, $storage, &$report) {
                foreach ($files as $f) {
                    $refs = StoredFileReferences::count($f->path);
                    if (! Storage::disk($f->disk)->exists($f->path)) {
                        $add('registered_file_missing', ['path' => $f->path, 'company_id' => $f->company_id]);
                    } elseif ($f->quota_exclusion && $refs > 0) {
                        // a document refers to it again (late reference, re-use) : back in the commercial quota
                        $add('excluded_but_referenced', ['path' => $f->path, 'company_id' => $f->company_id, 'exclusion' => $f->quota_exclusion]);
                        $apply && $storage->reinstate($f);
                    } elseif ($f->quota_exclusion === 'retained') {
                        $report['retained'] = ($report['retained'] ?? 0) + 1; // intentional (ADR-771), not an anomaly
                    } elseif ($refs === 0 && ! $f->temporary) {
                        $add('file_without_reference', ['path' => $f->path, 'company_id' => $f->company_id, 'bytes' => $f->size_bytes, 'exclusion' => $f->quota_exclusion]);
                    }
                }
            });
        StoredFile::query()->when($only, fn ($q) => $q->where('company_id', $only))->where('status', 'reserved')->where('reserved_until', '<', now())
            ->each(fn ($f) => $add('abandoned_reservation', ['path' => $f->path, 'company_id' => $f->company_id, 'reserved_until' => (string) $f->reserved_until]));

        // 3. Optional disk walk : files under documents/{company}/ nobody references (attributed by the path prefix only)
        if ($this->option('scan')) {
            foreach (Storage::disk('local')->allFiles('documents') as $path) {
                if (str_ends_with($path, '.part')) {
                    continue; // an upload in progress
                }
                if (! isset($byPath[$path]) && ! StoredFile::query()->where('path_hash', StoredFile::hashOf('local', $path))->exists()) {
                    $parts = explode('/', $path);
                    $seg = in_array($parts[1] ?? null, ['generated', 'signed'], true) ? ($parts[2] ?? null) : ($parts[1] ?? null);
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
