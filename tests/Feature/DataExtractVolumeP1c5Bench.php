<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoredFile;
use App\Modules\Core\DataExport\ArchiveConformity;
use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;
use ZipArchive;

/**
 * P1c-5.2 (ADR-974) — reproducible volume benchmark of the Data Extract engine. NOT part of the suite (suffix Bench) :
 * run one tier per PROCESS, on an ephemeral base only (the test bootstrap refuses any other) :
 *
 *   BENCH_TIER=s BENCH_OUT=/path/s.json php -d memory_limit=-1 vendor/bin/phpunit tests/Feature/DataExtractVolumeP1c5Bench.php
 *
 * The generator is deterministic (fixed seed, fixed clock) : same tier, same data, same archive. Synthetic and fictive
 * (no business data). Measures the real request → archive path (CompanyDataExportService::build, the job's handle), then
 * the independent integrity check and the download-time conformity check.
 */
class DataExtractVolumeP1c5Bench extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    /** employees, time entries per employee, documents, bytes per document, versions per document, audit rows */
    public const TIERS = [
        's' => ['employees' => 50, 'time_per_employee' => 200, 'documents' => 200, 'doc_bytes' => 50_000, 'versions' => 1, 'audit' => 2_000],
        'm' => ['employees' => 300, 'time_per_employee' => 400, 'documents' => 1_500, 'doc_bytes' => 100_000, 'versions' => 2, 'audit' => 20_000],
        'l' => ['employees' => 1_000, 'time_per_employee' => 500, 'documents' => 4_000, 'doc_bytes' => 100_000, 'versions' => 3, 'audit' => 100_000],
    ];

    /** ADR-974.7 — what the generator produced : versions with their own file, without SHA-256, sharing the current file */
    private array $versionShape = ['own' => 0, 'no_sha' => 0, 'shared' => 0];

    private int $versionBytes = 0;

    public function test_measure(): void
    {
        $tier = getenv('BENCH_TIER') ?: null;
        if (! $tier || ! isset(self::TIERS[$tier])) {
            $this->markTestSkipped('Manual benchmark — set BENCH_TIER=s|m|l (and BENCH_OUT) ; see ADR-974.');
        }
        $p = self::TIERS[$tier];
        config(['company_lifecycle.export.max_document_bytes' => 2 * 1024 ** 3]); // the bench measures the engine, not the budget
        mt_srand(974);

        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));

        $t0 = microtime(true);
        [$company, $owner, $docBytes] = $this->generate($p);
        $generation = microtime(true) - $t0;

        $export = CompanyDataExport::create(['company_id' => $company->id, 'requested_by_user_id' => $owner->id, 'status' => CompanyDataExport::PENDING, 'disk' => 'local']);

        // ── the build, as the job runs it ─────────────────────────────────────────────
        $queries = 0;
        $sqlMs = 0.0;
        $templates = null; // [template => [count, ms]] only while profiling the admission
        DB::listen(function ($q) use (&$queries, &$sqlMs, &$templates) {
            $queries++;
            $sqlMs += $q->time;
            if (is_array($templates)) {
                $t = preg_replace(['/\bin \([^)]*\)/i', '/\d+/', "/'[^']*'/", '/\s+/'], ['in (…)', '?', '?', ' '], $q->sql);
                $templates[$t] = [($templates[$t][0] ?? 0) + 1, ($templates[$t][1] ?? 0) + $q->time];
            }
        });
        gc_collect_cycles();
        $rssBefore = getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
        memory_reset_peak_usage();
        $base = memory_get_usage(true);
        $tmpBefore = self::tmpBytes();
        $tmpPeak = 0;
        // temp-space sampler : SIGALRM every second, across the engine's own code (ticks would only see this file)
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use (&$tmpPeak, $tmpBefore) {
            $tmpPeak = max($tmpPeak, self::tmpBytes() - $tmpBefore);
            pcntl_alarm(1);
        });
        pcntl_alarm(1);
        if ($target = getenv('BENCH_VOLUME_TARGET')) { // ADR-974.4 : multi-volume measure at a reduced target
            config(['company_lifecycle.export.volume_target_bytes' => (int) $target]);
        }
        $t1 = microtime(true);
        app(CompanyDataExportService::class)->build($export);
        $build = microtime(true) - $t1;
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        $peak = memory_get_peak_usage(true);
        $rss = getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
        $buildQueries = $queries;
        $buildSqlMs = $sqlMs;

        $export->refresh();
        $this->assertContains($export->status, [CompanyDataExport::READY, CompanyDataExport::PARTIAL], (string) $export->error);
        $zipPath = Storage::disk('local')->path($export->path);
        $manifestColumn = strlen((string) DB::table('company_data_exports')->where('id', $export->id)->value('manifest'));
        $volumeRows = \App\Core\DataExport\CompanyDataExportVolume::where('company_data_export_id', $export->id)->orderBy('number')->get();
        $dataVolumes = $volumeRows->where('role', 'data')->values();

        // ── independent integrity check (streamed hash of every entry against the manifest, every volume) ──
        $t2 = microtime(true);
        $zip = new ZipArchive;
        $zip->open($zipPath); // the single archive, or the index
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $zip->close();
        $declared = collect($manifest['integrity']['files'] ?? [])->keyBy('path');
        $checked = 0;
        $entries = 0;
        $versionEntries = 0;
        $versionEntryBytes = 0;
        foreach ($dataVolumes as $v) {
            $file = Storage::disk('local')->path($v->path);
            $this->assertSame($v->sha256, hash_file('sha256', $file), "volume {$v->number}");
            $zip = new ZipArchive;
            $zip->open($file);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $path = $zip->getNameIndex($i);
                if (str_starts_with($path, 'documents/versions/')) {
                    $versionEntries++;
                    $versionEntryBytes += $zip->statIndex($i)['size'];
                }
                if (! $declared->has($path)) {
                    continue; // root SHA256SUMS (v2) / per-volume control files (v3)
                }
                $h = hash_init('sha256');
                $s = $zip->getStream($path);
                while (! feof($s)) {
                    hash_update($h, fread($s, 1 << 20));
                }
                fclose($s);
                $this->assertSame($declared[$path]['sha256'], hash_final($h), "integrity of $path");
                $checked++;
            }
            $entries += $zip->numFiles;
            $zip->close();
        }
        $this->assertSame($declared->count(), $checked, 'every declared entry found in a volume');
        $integrity = microtime(true) - $t2;

        // ADR-974.6 — every CSV cut into parts, checked independently : its parts read from their volumes, the same header
        // in each, the rows counted by a CSV parser against the declared ones, and the fingerprint of the cumulated content
        $split = [];
        foreach (collect($manifest['files'] ?? [])->filter(fn ($f) => isset($f['part']))->groupBy('part.of') as $of => $parts) {
            $header = null;
            $sameHeader = true;
            $counted = 0;
            $body = hash_init('sha256');
            $detail = [];
            foreach ($parts->sortBy('part.index') as $f) {
                foreach ($dataVolumes as $v) {
                    $zip = new ZipArchive;
                    $zip->open(Storage::disk('local')->path($v->path));
                    if (($s = $zip->getStream($f['path'])) !== false) {
                        $rows = 0;
                        $first = fgetcsv($s, null, ';', '"', '');
                        $header ??= $first;
                        $sameHeader = $sameHeader && $first === $header;
                        while (($line = fgetcsv($s, null, ';', '"', '')) !== false) {
                            if ($line === [null]) {
                                continue;
                            }
                            $rows++;
                            hash_update($body, json_encode($line)."\n");
                        }
                        fclose($s);
                        $detail[] = ['path' => $f['path'], 'volume' => $v->number, 'rows_declared' => $f['rows'], 'rows_counted' => $rows];
                        $counted += $rows;
                    }
                    $zip->close();
                }
            }
            $split[] = ['of' => $of, 'parts' => $detail, 'total_rows_declared' => $parts->first()['part']['total_rows'], 'rows_counted' => $counted,
                'same_header' => $sameHeader, 'content_sha256' => hash_final($body)];
            $this->assertSame($parts->first()['part']['total_rows'], $counted, "$of : every row in its parts");
            $this->assertTrue($sameHeader, "$of : the same header in each part");
        }

        // ── download-time conformity (rebuilds the document gate, as the controller does) ──
        $queries = 0;
        $t3 = microtime(true);
        $withdrawn = ArchiveConformity::documentsWithdrawn($company, $owner, (array) $export->manifest);
        $download = microtime(true) - $t3;
        $downloadQueries = $queries;

        // ── ADR-974.8 : the real cost of a secure download before its first byte — the whole admission (provenance,
        // exposure, documents, published volume ; without the step-up, a session flag) then the integrity proof of the
        // largest volume (one handle, full SHA-256), the time-to-first-byte a person waits for ──
        $queries = 0;
        $templates = [];
        $ta = microtime(true);
        $admitted = \App\Modules\Core\DataExport\Download\DownloadAdmission::check($company, $owner, $export->fresh(), $dataVolumes->count() > 1 ? (string) $dataVolumes->sortByDesc('size_bytes')->first()->number : null, null, audit: false, stepUp: false);
        $admission = microtime(true) - $ta;
        $admissionQueries = $queries;
        uasort($templates, fn ($a, $b) => $b[0] <=> $a[0]);
        $profile = array_map(fn ($v, $k) => ['count' => $v[0], 'ms' => (int) round($v[1]), 'sql' => mb_substr($k, 0, 160)], array_slice($templates, 0, 12), array_keys(array_slice($templates, 0, 12)));
        $templates = null;
        $largest = $dataVolumes->sortByDesc('size_bytes')->first();
        $th = microtime(true);
        $opened = \App\Modules\Core\DataExport\Download\VolumeFile::open($largest, $company->id);
        $verify = microtime(true) - $th;
        $this->assertIsNotString($opened, 'the published volume verifies');
        fclose($opened->handle);
        $secureDownload = ['admitted' => isset($admitted['volume']), 'admission_s' => round($admission, 3), 'admission_queries' => $admissionQueries,
            'largest_volume_mb' => round($largest->size_bytes / 1048576, 1), 'verify_before_first_byte_s' => round($verify, 2),
            'verify_mb_per_s' => $verify > 0 ? (int) round($largest->size_bytes / 1048576 / $verify) : null, 'admission_profile' => $profile];
        // the P2 contract : one entry of the list (summary check) and the detail (full check), loaded as the API loads them
        foreach (['list' => false, 'detail' => true] as $what => $full) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $m0 = memory_get_usage();
            $queries = 0;
            $tr = microtime(true);
            \App\Modules\Core\DataExport\Contract\DataExtractResource::make(CompanyDataExport::find($export->id), 'company', $company, $owner, $full);
            $secureDownload['contract_'.$what] = ['s' => round(microtime(true) - $tr, 3), 'queries' => $queries, 'php_peak_mb' => round((memory_get_peak_usage() - $m0) / 1048576, 1)];
        }

        // ── ADR-974.7 : the version rule alone, over every version (its real per-version cost, no cache) ──
        $queries = 0;
        $sqlMs = 0.0;
        $tv = microtime(true);
        $refusals = [];
        foreach (DB::table('document_versions')->where('company_id', $company->id)->orderBy('id')->cursor() as $v) {
            $r = \App\Modules\Core\Documents\Extract\VersionAccess::refusal($company, $owner, $v) ?? 'receivable';
            $refusals[$r] = ($refusals[$r] ?? 0) + 1;
        }
        $versionRule = microtime(true) - $tv;
        $versionRuleQueries = $queries;
        // delivered_documents = every reference the archive exposes (its metadata row at least), re-checked at download ;
        // the FILES delivered are the candidates minus the versions declared missing (per reason)
        $referencedVersions = count(array_filter($export->manifest['delivered_documents'] ?? [], fn ($d) => str_starts_with($d, 'document_versions#')));
        $candidates = array_sum($this->versionShape);
        $versionMissing = collect($export->manifest['missing'] ?? [])->where('part', 'document_versions')->mapWithKeys(fn ($m) => [$m['reason'] => $m['count']])->all();
        $deliveredVersions = $candidates - array_sum($versionMissing);

        // ── contributors : each dataset produced alone (fresh sink, own archive), outside the measured build — profiling only,
        // no instrumentation added to the engine. Time, queries, PHP peak, and the archive close (compression + copies).
        $perDataset = [];
        foreach (\App\Core\DataExtract\DataExtractRegistry::datasets() as $dataset) {
            $tmpZip = tempnam(sys_get_temp_dir(), 'bench974-');
            $z = new ZipArchive;
            $z->open($tmpZip, ZipArchive::OVERWRITE);
            $sink = new \App\Core\DataExtract\ExtractSink($z);
            $sink->holderId = $owner->id;
            $sink->dataset = $dataset->key;
            $queries = 0;
            $sqlMs = 0.0;
            gc_collect_cycles();
            memory_reset_peak_usage();
            $m0 = memory_get_usage();
            $t = microtime(true);
            $error = null;
            try {
                ($dataset->produce)($company, $sink);
            } catch (\Throwable $e) {
                $error = class_basename($e);
            }
            $produce = microtime(true) - $t;
            $mem = memory_get_peak_usage() - $m0;
            $q = $queries;
            $sq = $sqlMs;
            $tc = microtime(true);
            $z->close();
            $close = microtime(true) - $tc;
            $perDataset[$dataset->key] = ['produce_s' => round($produce, 3), 'queries' => $q, 'sql_ms' => (int) $sq, 'php_peak_mb' => round($mem / 1048576, 1),
                'zip_close_s' => round($close, 3), 'entries' => count($sink->entries), 'rows' => array_sum(array_column($sink->files, 'rows'))] + ($error ? ['error' => $error] : []);
            unset($sink);
            @unlink($tmpZip);
        }
        uasort($perDataset, fn ($a, $b) => ($b['produce_s'] + $b['zip_close_s']) <=> ($a['produce_s'] + $a['zip_close_s']));

        $delivered = count($export->manifest['delivered_documents'] ?? []);
        $result = [
            'tier' => $tier, 'params' => $p, 'driver' => DB::getDriverName(), 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY,
            'generation_s' => round($generation, 2),
            'build_s' => round($build, 2), 'php_peak_mb' => round(($peak - $base) / 1048576, 1), 'php_peak_total_mb' => round($peak / 1048576, 1),
            'process_rss_max_mb' => round($rss / 1048576, 1), 'process_rss_max_before_build_mb' => round($rssBefore / 1048576, 1), 'queries' => $buildQueries, 'sql_ms' => (int) $buildSqlMs,
            'tmp_peak_mb' => round($tmpPeak / 1048576, 1), 'archive_mb' => round($volumeRows->sum('size_bytes') / 1048576, 1), 'entries' => $entries,
            'volume_target_mb' => round((int) config('company_lifecycle.export.volume_target_bytes') / 1048576, 1), 'volumes' => $dataVolumes->count(),
            'index' => $volumeRows->contains('role', 'index'), 'format_version' => $manifest['format_version'] ?? null,
            'largest_volume_mb' => round((int) $dataVolumes->max('size_bytes') / 1048576, 1),
            'manifest_column_parts_kb' => array_map(fn ($v) => round(strlen(json_encode($v)) / 1024, 1), (array) $export->manifest),
            'source_document_mb' => round($docBytes / 1048576, 1), 'documents_delivered' => $delivered, 'status' => $export->status,
            'manifest_column_kb' => round($manifestColumn / 1024, 1),
            'integrity_check_s' => round($integrity, 2), 'integrity_entries' => $checked,
            'secure_download' => $secureDownload,
            'download_check_s' => round($download, 2), 'download_check_queries' => $downloadQueries, 'documents_withdrawn' => $withdrawn,
            'rows_exported' => array_sum(array_column($manifest['files'] ?? [], 'rows')), 'files' => count($manifest['files'] ?? []),
            'exclusions' => count($manifest['exclusions'] ?? []), 'errors' => count($manifest['errors'] ?? []), 'split_files' => $split,
            'mysql_version' => DB::getDriverName() === 'mysql' ? DB::selectOne('select version() as v')->v : null,
            'memory_limit' => ini_get('memory_limit'),
            'top_datasets' => array_slice($perDataset, 0, 12, true),
            'versions' => ['generated' => $this->versionShape, 'candidates' => $candidates, 'authorised' => $refusals['receivable'] ?? 0, 'refusals' => $refusals,
                'referenced_rechecked_at_download' => $referencedVersions, 'files_delivered' => $deliveredVersions, 'files_in_archive' => $versionEntries,
                'deduplicated' => $deliveredVersions - $versionEntries, 'not_delivered' => $versionMissing, 'source_mb' => round($this->versionBytes / 1048576, 1), 'archive_mb' => round($versionEntryBytes / 1048576, 1),
                'rule_s' => round($versionRule, 2), 'rule_queries' => $versionRuleQueries, 'rule_ms_per_version' => $candidates ? round($versionRule * 1000 / $candidates, 2) : null],
        ];
        if ($out = getenv('BENCH_OUT')) {
            file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT));
        }
        fwrite(STDERR, json_encode($result).PHP_EOL);
        $this->assertSame($p['documents'] + $candidates, $delivered, 'every generated document and version is referenced (the bench measures the real path)');
        $this->assertSame($this->versionShape['own'] + $this->versionShape['shared'], $deliveredVersions, 'every verifiable version delivered');
        $this->assertSame(['integrity_unverifiable' => $this->versionShape['no_sha']], array_filter($versionMissing), 'only the versions without a recorded SHA-256 are not');
        $this->assertSame($this->versionShape['own'], $versionEntries, 'one file per own version ; a shared one is deduplicated');
    }

    /** Bytes under the system temp dir owned by the engine (its verified copies) and libzip (its temp archive). */
    private static function tmpBytes(): int
    {
        $n = 0;
        // ADR-974 : the engine's private attempt directories (leezr-extract-*/…) as well as the former loose copies
        foreach (array_merge(glob(sys_get_temp_dir().'/leezr-extract-*') ?: [], glob(sys_get_temp_dir().'/leezr-extract-*/*') ?: [],
            glob(Storage::disk('local')->path('company-exports').'/*/*.zip.*') ?: []) as $f) {
            if (is_dir($f)) {
                continue;
            }
            $n += @filesize($f) ?: 0;
        }

        return $n;
    }

    /** @return array{Company, User, int} */
    private function generate(array $p): array
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $company = Company::create(['name' => 'Banc Volume', 'slug' => 'banc-volume', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->activateCompanyModules($company);
        $this->setUpCompanyRbac($company);
        $owner = User::factory()->create(['first_name' => 'Bea', 'last_name' => 'Banc']);
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $c = $company->id;

        $employees = [];
        foreach (array_chunk(range(1, $p['employees']), 500) as $chunk) {
            DB::table('workforce_employees')->insert(array_map(fn ($i) => ['company_id' => $c, 'first_name' => "Prénom$i", 'last_name' => sprintf('Nom%05d', $i), 'employee_number' => "B-$i",
                'status' => 'active', 'hire_date' => '2022-01-01'] + $at, $chunk));
        }
        $employees = DB::table('workforce_employees')->where('company_id', $c)->orderBy('id')->pluck('id')->all();

        $rows = [];
        $flush = function () use (&$rows) {
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('workforce_time_entries')->insert($chunk);
            }
            $rows = [];
        };
        foreach ($employees as $k => $e) {
            for ($d = 0; $d < $p['time_per_employee']; $d++) {
                $day = Carbon::parse('2025-01-01')->addDays($d)->toDateString();
                $rows[] = ['company_id' => $c, 'employee_id' => $e, 'date' => $day, 'clock_in' => "$day 08:00:00", 'clock_out' => "$day 16:30:00", 'status' => 'completed',
                    'total_worked_minutes' => 480, 'total_break_minutes' => 30] + $at;
            }
            if (count($rows) >= 20_000) {
                $flush();
            }
        }
        $flush();

        // one document per (person, type) : as many types as needed to spread the documents over the employees
        $types = [];
        for ($t = 0; $t < (int) ceil($p['documents'] / count($employees)); $t++) {
            $types[] = DB::table('document_types')->insertGetId(['company_id' => $c, 'code' => "piece-$t", 'scope' => 'member', 'label' => "Pièce $t", 'requires_expiration' => false] + $at);
        }
        $disk = Storage::disk('local');
        $bytes = 0;
        for ($i = 1; $i <= $p['documents']; $i++) {
            $content = '%PDF-1.4 '.random_bytes($p['doc_bytes'] - 9); // incompressible, like real scans
            $path = "documents/$c/bench/doc-$i.pdf";
            $disk->put($path, $content);
            $bytes += strlen($content);
            DB::table('stored_files')->insert(['company_id' => $c, 'disk' => 'local', 'path' => $path, 'path_hash' => StoredFile::hashOf('local', $path), 'size_bytes' => strlen($content),
                'category' => 'documents', 'purpose' => 'optional'] + $at);
            $doc = DB::table('member_documents')->insertGetId(['company_id' => $c, 'document_subject_type' => 'employee', 'document_subject_id' => $employees[($i - 1) % count($employees)],
                'document_type_id' => $types[intdiv($i - 1, count($employees))], 'file_path' => $path, 'file_name' => "piece-$i.pdf", 'file_size_bytes' => strlen($content), 'mime_type' => 'application/pdf',
                'file_sha256' => hash('sha256', $content), 'uploaded_by' => $owner->id] + $at);
            // ADR-974.7 — real historical versions : their own file (half a document), ~10 % recorded without a SHA-256
            // (never delivered), ~5 % sharing the current file (delivered once, deduplicated). Deterministic (mt_srand).
            for ($v = 1; $v <= $p['versions']; $v++) {
                $r = mt_rand(1, 100);
                if ($r <= 5) {
                    [$vPath, $vSha, $vSize] = [$path, hash('sha256', $content), strlen($content)];
                    $this->versionShape['shared']++;
                } else {
                    $vContent = '%PDF-1.4 '.random_bytes(intdiv($p['doc_bytes'], 2) - 9);
                    $vPath = "documents/$c/bench/doc-$i-v$v.pdf";
                    $disk->put($vPath, $vContent);
                    $bytes += strlen($vContent);
                    $this->versionBytes += strlen($vContent);
                    DB::table('stored_files')->insert(['company_id' => $c, 'disk' => 'local', 'path' => $vPath, 'path_hash' => StoredFile::hashOf('local', $vPath), 'size_bytes' => strlen($vContent),
                        'category' => 'documents', 'purpose' => 'optional'] + $at);
                    [$vSha, $vSize] = [$r <= 15 ? null : hash('sha256', $vContent), strlen($vContent)];
                    $this->versionShape[$vSha === null ? 'no_sha' : 'own']++;
                }
                DB::table('document_versions')->insert(['company_id' => $c, 'documentable_type' => 'member_document', 'documentable_id' => $doc, 'member_document_id' => $doc, 'version_no' => $v,
                    'subject_type' => 'employee', 'subject_id' => $employees[($i - 1) % count($employees)], 'file_path' => $vPath, 'file_name' => "piece-$i-v$v.pdf",
                    'file_size_bytes' => $vSize, 'mime_type' => 'application/pdf', 'file_sha256' => $vSha, 'source' => 'upload', 'uploaded_by' => $owner->id,
                    'metadata' => json_encode(['archived_from' => 'replacement']), 'created_at' => now()]);
            }
        }

        foreach (array_chunk(range(1, $p['audit']), 2000) as $chunk) {
            DB::table('company_audit_logs')->insert(array_map(fn ($i) => ['id' => sprintf('01JBENCH%018d', $i), 'company_id' => $c, 'actor_id' => $owner->id, 'actor_type' => 'user', 'action' => 'member.updated',
                'target_type' => 'employee', 'target_id' => (string) $employees[$i % count($employees)], 'severity' => 'info', 'created_at' => now()->subMinutes($i)], $chunk));
        }

        return [$company, $owner, $bytes];
    }
}
