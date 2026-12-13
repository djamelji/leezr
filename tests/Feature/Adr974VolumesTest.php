<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\ArchiveVolumes;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\DataExtract\ExtractLimitExceeded;
use App\Core\DataExtract\ExtractMachineLock;
use App\Core\DataExtract\ExtractManifest;
use App\Core\DataExtract\ExtractSink;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoredFile;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\Jobs\BuildCompanyDataExportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-974.4 (P1c-5.5) — multi-volume extraction : a single volume stays EXACTLY the v2 archive ; beyond the target, standard
 * independent volumes each verifiable alone + an index (v3) ; CSV cut into complete parts ; absolute limits fail explicitly ;
 * capacity checked at each step (controlled injection, never a real full disk) ; one generation per machine (flock, real
 * independent PHP processes) with a deferral that rotates the delivery token atomically ; collective publication ;
 * logical revocation before physical release.
 */
class Adr974VolumesTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private Company $company;

    private User $owner;

    private CompanyDataExportService $service;

    private string $lockPath;

    /** @var list<resource> */
    private array $holders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        Storage::fake('local');
        Notification::fake();
        $this->company = Company::create(['name' => 'Volumes 974', 'slug' => 'volumes-974', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Volume']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->service = app(CompanyDataExportService::class);
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $this->lockPath]);
        ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX; // a test never depends on the real free space
        config(['queue.default' => 'database']); // the production queue : a deferral needs it (the request's connection)
    }

    protected function tearDown(): void
    {
        foreach ($this->holders as $p) {
            @proc_terminate($p, 9);
            @proc_close($p);
        }
        ExtractCapacity::$freeSpace = null;
        @unlink($this->lockPath);
        @rmdir(dirname($this->lockPath));
        parent::tearDown();
    }

    private function pending(string $token = 'tok'): CompanyDataExport
    {
        return CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING,
            'disk' => 'local', 'dispatch_token' => $token]);
    }

    /** enough business data for several volumes when the target is small */
    private function seedData(int $rows = 400): void
    {
        $c = $this->company->id;
        DB::table('workforce_employees')->insert(array_map(fn ($i) => ['company_id' => $c, 'first_name' => "Prénom$i", 'last_name' => sprintf('Nom%05d', $i), 'employee_number' => "V-$i",
            'status' => 'active', 'hire_date' => '2022-01-01', 'created_at' => now(), 'updated_at' => now()], range(1, 40)));
        DB::table('company_audit_logs')->insert(array_map(fn ($i) => ['id' => sprintf('01JVOL%020d', $i), 'company_id' => $c, 'actor_id' => $this->owner->id, 'actor_type' => 'user',
            'action' => 'member.updated', 'target_type' => 'employee', 'target_id' => (string) $i, 'severity' => 'info', 'created_at' => now()->subMinutes($i)], range(1, $rows)));
    }

    private function deliver(CompanyDataExport $e): CompanyDataExport
    {
        $this->service->deliver($e->id, $e->dispatch_token);

        return $e->fresh();
    }

    /** an array compared by content : keys sorted at every level (a MySQL JSON column normalises the key order) */
    private static function sortedKeys(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map(self::sortedKeys(...), $v);
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }

    private function exportFiles(CompanyDataExport $e): array
    {
        return Storage::disk('local')->allFiles('company-exports/'.$this->company->id.'/'.$e->id);
    }

    /** @return array<string, string> entry => content */
    private static function unzip(string $file): array
    {
        $z = new ZipArchive;
        self::assertTrue($z->open($file) === true, "open $file");
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $out[$z->getNameIndex($i)] = $z->getFromIndex($i);
        }
        $z->close();

        return $out;
    }

    /** an independent PHP process holding the lock until killed */
    private function holdInAnotherProcess(): void
    {
        @mkdir(dirname($this->lockPath), 0770, true);
        $code = '$f=fopen($argv[1],"c"); if(!flock($f,LOCK_EX|LOCK_NB)){echo "busy\n";exit(1);} echo "held\n"; fflush(STDOUT); sleep(60);';
        $p = proc_open([PHP_BINARY, '-r', $code, $this->lockPath], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $this->holders[] = $p;
    }

    // ── single volume : exactly v2 ──────────────────────────────────────────────────────────────────────────────────

    public function test_a_single_volume_extraction_is_exactly_the_v2_archive(): void
    {
        $e = $this->deliver($this->pending());
        $this->assertSame(CompanyDataExport::READY, $e->status, (string) $e->error);
        $volumes = CompanyDataExportVolume::where('company_data_export_id', $e->id)->get();
        $this->assertCount(1, $volumes);
        $this->assertSame(['data', 1, $e->attempt], [$volumes[0]->role, $volumes[0]->number, $volumes[0]->attempt]);
        $this->assertSame($e->path, $volumes[0]->path);
        $file = Storage::disk('local')->path($e->path);
        $this->assertSame(hash_file('sha256', $file), $volumes[0]->sha256);
        $entries = self::unzip($file);
        $this->assertArrayHasKey('manifest.json', $entries);
        $this->assertArrayHasKey(ExtractManifest::README, $entries);
        $this->assertArrayHasKey(ExtractManifest::CHECKSUMS, $entries);
        $this->assertEmpty(array_filter(array_keys($entries), fn ($p) => str_starts_with($p, ArchiveVolumes::INTEGRITY_DIR.'/')), 'no multi-volume control file in v2');
        $m = json_decode($entries['manifest.json'], true);
        $this->assertSame(2, $m['format_version']);
        $this->assertSame(2, $m['contract']['version']);
        $this->assertArrayNotHasKey('volumes', $m);
        // SHA256SUMS covers every entry but itself, as in v2
        $sums = self::sums($entries[ExtractManifest::CHECKSUMS]);
        $this->assertEqualsCanonicalizing(array_diff(array_keys($entries), [ExtractManifest::CHECKSUMS]), array_keys($sums));
        foreach ($sums as $p => $h) {
            $this->assertSame($h, hash('sha256', $entries[$p]), $p);
        }
        $this->assertSame(self::sortedKeys($m['files']), self::sortedKeys($e->manifest['files']), 'the row keeps the full v2 manifest'); // by content : a MySQL JSON column normalises the key order
        $this->assertSame(1, StoredFile::where('path_hash', StoredFile::hashOf('local', $e->path))->where('status', 'active')->count());
    }

    private static function sums(string $text): array
    {
        $out = [];
        foreach (array_filter(explode("\n", $text)) as $line) {
            [$h, $p] = explode('  ', $line, 2);
            $out[$p] = $h;
        }

        return $out;
    }

    // ── multi-volume : v3 ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_beyond_the_target_the_extraction_is_independent_volumes_and_an_index(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        $e = $this->deliver($this->pending());
        $this->assertContains($e->status, CompanyDataExport::AVAILABLE, (string) $e->error);
        $rows = CompanyDataExportVolume::where('company_data_export_id', $e->id)->orderBy('role')->orderBy('number')->get();
        $data = $rows->where('role', 'data')->values();
        $index = $rows->firstWhere('role', 'index');
        $this->assertGreaterThan(2, $data->count());
        $this->assertNotNull($index);
        $this->assertSame($e->path, $index->path, 'the row points at the index');
        $this->assertSame(range(1, $data->count()), $data->pluck('number')->all());
        $this->assertSame($rows->sum('size_bytes'), (int) $e->size_bytes);

        $all = [];
        foreach ($data as $v) {
            $file = Storage::disk('local')->path($v->path);
            $this->assertSame(sprintf('volume-%03d.zip', $v->number), $v->name);
            $this->assertSame(hash_file('sha256', $file), $v->sha256);
            $entries = self::unzip($file);
            $base = sprintf('%s/volume-%03d', ArchiveVolumes::INTEGRITY_DIR, $v->number);
            $this->assertArrayHasKey("$base/VOLUME.txt", $entries);
            // each volume checks ALONE : its SHA256SUMS lists exactly its own business entries
            $sums = self::sums($entries["$base/SHA256SUMS"]);
            $own = array_diff(array_keys($entries), ["$base/VOLUME.txt", "$base/SHA256SUMS"]);
            $this->assertEqualsCanonicalizing($own, array_keys($sums));
            foreach ($sums as $p => $h) {
                $this->assertSame($h, hash('sha256', $entries[$p]));
                $this->assertArrayNotHasKey($p, $all, "path « $p » in two volumes");
                $all[$p] = $entries[$p];
            }
            $this->assertSame(count($own), $v->entries);
        }
        $idx = self::unzip(Storage::disk('local')->path($index->path));
        $this->assertSame(['manifest.json', ExtractManifest::README, ExtractManifest::CHECKSUMS], array_keys($idx));
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path($index->path)), $index->sha256, 'the index fingerprint is stored outside it');
        $m = json_decode($idx['manifest.json'], true);
        $this->assertSame(3, $m['format_version']);
        $this->assertSame(3, $m['contract']['version']);
        $this->assertSame($data->map(fn ($v) => ['number' => $v->number, 'name' => $v->name, 'bytes' => $v->size_bytes, 'sha256' => $v->sha256, 'entries' => $v->entries])->all(), $m['volumes']['data']);
        // the global sums : every business file of every volume + manifest + readme of the index
        $global = self::sums($idx[ExtractManifest::CHECKSUMS]);
        $this->assertEqualsCanonicalizing([...array_keys($all), 'manifest.json', ExtractManifest::README], array_keys($global));
        $this->assertSame(hash('sha256', $idx['manifest.json']), $global['manifest.json']);
        $this->assertStringContainsString('VOLUMES', $idx[ExtractManifest::README]);
        // the row keeps a synthesis, the detailed manifest is in the index
        $this->assertSame('index.zip', $e->manifest['detailed_manifest']);
        $this->assertSame(count($m['files']), $e->manifest['files_total']);
        // every published file adopted
        foreach ($rows as $v) {
            $this->assertSame(1, StoredFile::where('path_hash', StoredFile::hashOf('local', $v->path))->where('status', 'active')->count(), $v->name);
        }
        // no build file left beside the volumes — only the engine's ownership marker (ADR-974.6), never published
        $dir = dirname($rows->first()->path);
        $this->assertSame([$dir.'/.leezr-owner.json'], array_values(array_diff($this->exportFiles($e), $rows->pluck('path')->all())), 'no build file left beside the volumes');
    }

    public function test_a_large_csv_is_cut_into_complete_parts_with_the_same_header(): void
    {
        $dir = sys_get_temp_dir().'/adr974-parts-'.Str::random(8);
        $volumes = new ArchiveVolumes($dir, 4000, 50, PHP_INT_MAX);
        $sink = new ExtractSink($volumes);
        $sink->partBytes = 4000;
        $rows = array_map(fn ($i) => ['a' => "ligne $i", 'b' => str_repeat('é', 30).";\"$i\"", 'c' => $i === 7 ? '=FORMULE()' : (string) $i], range(1, 300));
        $sink->csv('workforce/time.csv', 'audit', ['a', 'b', 'c'], $rows);
        $parts = array_values(array_filter($sink->files, fn ($f) => isset($f['part'])));
        $this->assertGreaterThan(2, count($parts));
        $done = $volumes->finish(fn () => null, fn ($index) => $index->addFromString('x', 'x'));
        $entries = [];
        foreach ($done['volumes'] as $v) {
            $entries += self::unzip($v['path']);
        }
        $header = null;
        $read = [];
        foreach ($parts as $i => $f) {
            $this->assertSame(sprintf('workforce/time.part-%04d.csv', $i + 1), $f['path']);
            $this->assertSame(['of' => 'workforce/time.csv', 'index' => $i + 1, 'count' => count($parts), 'total_rows' => 300], $f['part']);
            $csv = $entries[$f['path']];
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
            $this->assertLessThanOrEqual(4000, strlen($csv));
            $this->assertStringEndsWith("\n", $csv, 'whole lines only');
            $h = fopen('php://memory', 'w+');
            fwrite($h, substr($csv, 3));
            rewind($h);
            $first = fgetcsv($h, null, ';');
            $header ??= $first;
            $this->assertSame($header, $first, 'the same header in every part');
            $n = 0;
            while (($r = fgetcsv($h, null, ';')) !== false) {
                $read[] = $r;
                $n++;
            }
            $this->assertSame($f['rows'], $n);
            $this->assertSame($sink->entries[$f['path']]['sha256'], hash('sha256', $csv));
        }
        $this->assertCount(300, $read);
        $this->assertSame(['ligne 1', str_repeat('é', 30).';"1"', '1'], $read[0]);
        $this->assertSame("'=FORMULE()", $read[6][2], 'the formula guard applies in parts');
        $this->assertArrayNotHasKey('workforce/time.csv', $entries);
        $volumes->abandon();
    }

    public function test_a_csv_within_one_part_keeps_its_historical_name(): void
    {
        $volumes = new ArchiveVolumes(sys_get_temp_dir().'/adr974-one-'.Str::random(8), 1 << 20, 5, PHP_INT_MAX);
        $sink = new ExtractSink($volumes);
        $sink->partBytes = 1 << 20;
        $sink->csv('a/b.csv', 'audit', ['x'], [['x' => 1], ['x' => 2]]);
        $this->assertSame([['path' => 'a/b.csv', 'format' => 'csv', 'rows' => 2, 'description' => __('companyExport.files.audit')]], $sink->files);
        $volumes->abandon();
    }

    public function test_an_entry_is_never_split_and_two_entries_never_share_a_path(): void
    {
        $dir = sys_get_temp_dir().'/adr974-indiv-'.Str::random(8);
        $volumes = new ArchiveVolumes($dir, 100, 10, PHP_INT_MAX);
        $volumes->addString('a.json', str_repeat('{', 50));
        $volumes->addString('big.json', str_repeat('x', 500)); // larger than the target : alone in its volume, whole
        $volumes->addString('c.txt', 'c');
        try {
            $volumes->addString('a.json', 'again');
            $this->fail('a duplicate path must be refused');
        } catch (\LogicException) {
        }
        $done = $volumes->finish(fn () => null, fn ($i) => $i->addFromString('m', 'm'));
        $this->assertSame([1, 2, 3], array_column($done['volumes'], 'number'));
        $this->assertSame(str_repeat('x', 500), self::unzip($done['volumes'][1]['path'])['big.json']);
        $volumes->abandon();
    }

    // ── absolute limits, capacity, write failures ────────────────────────────────────────────────────────────────────

    public function test_reaching_an_absolute_limit_fails_explicitly_and_leaves_nothing(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000, 'company_lifecycle.export.max_volumes' => 2]);
        $e = $this->deliver($this->pending());
        $this->assertSame([CompanyDataExport::FAILED, 'max_volumes', 1], [$e->status, $e->error, $e->attempt]);
        $this->assertSame([], $this->exportFiles($e));
        $this->assertSame(0, CompanyDataExportVolume::count());
        $this->assertSame(0, StoredFile::where('category', 'exports')->count());

        config(['company_lifecycle.export.max_volumes' => 100, 'company_lifecycle.export.max_total_bytes' => 5000]);
        $e2 = $this->deliver($this->pending('tok2'));
        $this->assertSame([CompanyDataExport::FAILED, 'max_total_bytes'], [$e2->status, $e2->error]);
        $this->assertSame([], $this->exportFiles($e2));
    }

    public function test_insufficient_capacity_before_the_generation_creates_no_attempt(): void
    {
        Queue::fake();
        ExtractCapacity::$freeSpace = fn () => 1024.0; // controlled injection : never a real full disk
        $e = $this->deliver($this->pending());
        // no attempt (no claim, no fencing token) ; temporary (ADR-974.5) : one re-attempt scheduled, budget spent
        $this->assertSame([CompanyDataExport::PENDING, 'insufficient_disk', 0, null, 1], [$e->status, $e->last_error, $e->attempt, $e->lease_owner, $e->recoveries]);
        Queue::assertPushed(BuildCompanyDataExportJob::class, 1);
        $this->assertSame([], $this->exportFiles($e));
        // budget exhausted : FAILED with its stable code
        config(['company_lifecycle.export.max_attempts' => 2]);
        $e = $this->deliver($e);
        $this->assertSame([CompanyDataExport::FAILED, 'insufficient_disk', 0], [$e->status, $e->error, $e->attempt]);
        Queue::assertPushed(BuildCompanyDataExportJob::class, 1);
    }

    public function test_capacity_becoming_insufficient_during_the_generation_fails_without_publication(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        $calls = 0;
        ExtractCapacity::$freeSpace = function () use (&$calls) {
            return ++$calls > 4 ? 10.0 : (float) PHP_INT_MAX; // enough at first, then the disk fills up (another process)
        };
        config(['company_lifecycle.export.max_attempts' => 1]); // no recovery here : the failure itself (ADR-974.5 tests the re-attempts)
        $e = $this->deliver($this->pending());
        $this->assertSame([CompanyDataExport::FAILED, 'insufficient_disk', 1], [$e->status, $e->error, $e->attempt]);
        $this->assertGreaterThan(4, $calls, 'checked again during the generation');
        $this->assertSame([], $this->exportFiles($e), 'the attempt removed its own volumes');
        $this->assertSame(0, CompanyDataExportVolume::count());
        $this->assertSame(0, StoredFile::where('category', 'exports')->count());
    }

    public function test_capacity_counts_shared_file_systems_once_and_unknown_space_as_insufficient(): void
    {
        config(['company_lifecycle.export.disk_margin_bytes' => 1000]);
        $seen = [];
        ExtractCapacity::$freeSpace = function (string $dir) use (&$seen) {
            $seen[] = $dir;

            return 2 * (1000 * 1.01 + 65536) + 999.0; // just under 2 × need + margin
        };
        try {
            ExtractCapacity::assert(sys_get_temp_dir(), 1000); // same file system : build files + ZIP coexist
            $this->fail('two copies + margin needed on one file system');
        } catch (ExtractLimitExceeded $x) {
            $this->assertSame('insufficient_disk', $x->limit);
        }
        $this->assertCount(1, $seen);
        // a directory not created yet is measured on its nearest existing parent (never « unknown » for that alone)
        $asked = [];
        ExtractCapacity::$freeSpace = function (string $dir) use (&$asked) {
            $asked[] = $dir;

            return is_dir($dir) ? (float) PHP_INT_MAX : false;
        };
        ExtractCapacity::assert(sys_get_temp_dir().'/adr974-not-yet/'.Str::random(6).'/company-exports', 1000);
        $this->assertTrue(collect($asked)->every(fn ($d) => is_dir($d)));
        ExtractCapacity::$freeSpace = fn () => false;
        $this->expectException(ExtractLimitExceeded::class);
        ExtractCapacity::assert(sys_get_temp_dir(), 1);
    }

    public function test_a_failed_zip_close_or_write_fails_the_attempt_and_removes_its_files(): void
    {
        $dir = sys_get_temp_dir().'/adr974-close-'.Str::random(8);
        $volumes = new ArchiveVolumes($dir, 1 << 20, 5, PHP_INT_MAX);
        $src = sys_get_temp_dir().'/adr974-src-'.Str::random(8);
        file_put_contents($src, 'data');
        $volumes->addFile($src, 'doc.pdf', 4, hash('sha256', 'data'), false);
        unlink($src); // vanished before libzip reads it at the close
        try {
            $volumes->finish(fn () => null, fn () => null);
            $this->fail('the close must fail');
        } catch (\Throwable) {
        }
        $volumes->abandon();
        $this->assertDirectoryDoesNotExist($dir);
    }

    // ── machine lock ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_generator_per_machine_across_independent_processes_and_after_a_brutal_death(): void
    {
        $this->holdInAnotherProcess();
        $this->assertNull(ExtractMachineLock::tryAcquire(), 'held by another PHP process');
        $holder = array_pop($this->holders);
        proc_terminate($holder, 9); // brutal death of the holder : the kernel releases its lock
        proc_close($holder);
        $lock = ExtractMachineLock::tryAcquire();
        $this->assertNotNull($lock, 'acquired after the death of the holder');
        $this->assertNull(ExtractMachineLock::tryAcquire(), 'one holder at a time, even in the same process');
        $lock->release();
        $this->assertFileExists($this->lockPath, 'the lock file is never deleted (one inode)');
        $this->assertNotNull($again = ExtractMachineLock::tryAcquire());
        $again->release();
    }

    public function test_a_waiting_delivery_is_replaced_once_without_claim_attempt_or_failure(): void
    {
        Queue::fake();
        $this->holdInAnotherProcess();
        $e = $this->pending('first');
        $this->service->deliver($e->id, 'first');
        $e->refresh();
        $this->assertSame([CompanyDataExport::PENDING, 0, null, null], [$e->status, $e->attempt, $e->lease_owner, $e->started_at]);
        $this->assertNotSame('first', $e->dispatch_token, 'the token rotated');
        Queue::assertPushed(BuildCompanyDataExportJob::class, 1);
        Queue::assertPushed(BuildCompanyDataExportJob::class, fn ($j) => $j->dispatchToken === $e->dispatch_token && $j->exportId === $e->id
            && $j->delay >= 45 && $j->delay <= 60);

        // the old delivery is harmless : it neither claims, nor fails, nor re-queues
        $this->service->deliver($e->id, 'first');
        $this->assertFalse($this->service->deferDelivery($e->id, 'first'));
        $this->assertFalse($this->service->failUnclaimedDelivery($e->id, 'first'));
        (new BuildCompanyDataExportJob($e->id, 'first'))->failed(new \RuntimeException('x'));
        $this->assertSame(CompanyDataExport::PENDING, $e->fresh()->status);
        Queue::assertPushed(BuildCompanyDataExportJob::class, 1);

        // the current delivery, still blocked, is replaced again — once
        $this->service->deliver($e->id, $e->dispatch_token);
        Queue::assertPushed(BuildCompanyDataExportJob::class, 2);
        $this->assertSame(0, $e->fresh()->attempt);
    }

    public function test_a_revoked_or_published_request_is_never_requeued(): void
    {
        Queue::fake();
        $this->holdInAnotherProcess();
        $e = $this->pending('t1');
        $this->service->revoke($e);
        $this->service->deliver($e->id, 't1');
        $this->assertFalse($this->service->deferDelivery($e->id, 't1'));
        $done = $this->pending('t2');
        $done->update(['status' => CompanyDataExport::READY]);
        $this->assertFalse($this->service->deferDelivery($done->id, 't2'));
        Queue::assertNothingPushed();
    }

    public function test_the_rotation_and_the_queued_delivery_commit_together(): void
    {
        $this->holdInAnotherProcess();
        $e = $this->pending('t1');
        // the queue insert fails : the rotation is rolled back with it (never a rotated token without its delivery)
        $this->app->extend(\Illuminate\Contracts\Bus\Dispatcher::class, fn ($real) => new class($real) extends \Illuminate\Bus\Dispatcher
        {
            public function __construct(private $real) {}

            public function dispatch($command)
            {
                throw new \RuntimeException('queue insert failed');
            }
        });
        try {
            $this->service->deferDelivery($e->id, 't1');
            $this->fail('the insert must fail');
        } catch (\RuntimeException $x) {
            $this->assertSame('queue insert failed', $x->getMessage());
        }
        $this->assertSame('t1', $e->fresh()->dispatch_token);
        // on a synchronous queue a deferral is refused (never a loop)
        config(['queue.default' => 'sync']);
        $this->expectException(\LogicException::class);
        $this->service->deferDelivery($e->id, 't1');
    }

    public function test_a_lock_that_cannot_be_used_fails_the_delivery_explicitly(): void
    {
        $blocker = sys_get_temp_dir().'/adr974-blocker-'.Str::random(8);
        file_put_contents($blocker, 'a file, not a directory');
        config(['company_lifecycle.export.machine_lock' => $blocker.'/sub/generation.lock']);
        $e = $this->pending('t1');
        Queue::fake();
        try {
            (new BuildCompanyDataExportJob($e->id, 't1'))->handle($this->service); // never continued without protection
        } finally {
            unlink($blocker);
        }
        $e->refresh();
        // ADR-974.5 : a configuration error is definitive — no claim, no re-attempt
        $this->assertSame([CompanyDataExport::FAILED, 'lock_unavailable', 0, 0], [$e->status, $e->error, $e->attempt, $e->recoveries]);
        Queue::assertNothingPushed();
    }

    public function test_two_environments_with_distinct_databases_share_one_generator(): void
    {
        // the lock depends on neither the database nor the Redis prefix : another environment = another process, another
        // database, the same lock file
        $this->holdInAnotherProcess();
        Queue::fake();
        $e = $this->pending('t1');
        $this->service->deliver($e->id, 't1');
        $this->assertSame([CompanyDataExport::PENDING, 0], [$e->fresh()->status, $e->fresh()->attempt]);
        $holder = array_pop($this->holders);
        proc_terminate($holder, 9);
        proc_close($holder);
        $this->service->deliver($e->id, $e->fresh()->dispatch_token);
        $this->assertSame(CompanyDataExport::READY, $e->fresh()->status);
        $this->assertNotNull(ExtractMachineLock::tryAcquire(), 'released at the end of the attempt');
    }

    // ── download ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** ADR-974.8 : the owner's browser, with a recent strong authentication */
    private function fetch(string $url)
    {
        return $this->downloader($this->owner, $this->company->id)->get($url);
    }

    public function test_each_volume_is_downloaded_on_its_own_with_every_check_and_its_own_audit(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        $e = $this->deliver($this->pending());
        $url = "/api/company/data-exports/{$e->id}/download";
        $data = CompanyDataExportVolume::where('company_data_export_id', $e->id)->where('role', 'data')->orderBy('number')->get();

        $this->fetch($url)->assertStatus(422)->assertJsonPath('reason', 'volume_required');
        foreach (['abc', '0', '-1', '1.0', '01', '../index', 'INDEX', '99999', '1e1', '0x1'] as $bad) {
            $this->fetch($url.'?volume='.urlencode($bad))->assertStatus(422);
        }
        $this->fetch($url.'?volume[]=1')->assertStatus(422);
        $this->fetch($url.'?volume='.($data->count() + 1))->assertNotFound();

        $r = $this->fetch($url.'?volume=2')->assertOk();
        $this->assertStringContainsString('export-volumes-974-'.$e->created_at->format('Ymd').'-volume-002.zip', $r->headers->get('content-disposition'));
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path($data[1]->path)), hash('sha256', $r->streamedContent()));
        $r = $this->fetch($url.'?volume=index')->assertOk();
        $this->assertStringContainsString('-index.zip', $r->headers->get('content-disposition'));
        $r->streamedContent();

        // ADR-974.8 : one audit per volume and per stage ; counted once the server sent the whole verified file
        $audits = \App\Core\Audit\CompanyAuditLog::where('action', \App\Core\Audit\AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED)->where('target_id', (string) $e->id)->get();
        $this->assertSame([2, 'index'], $audits->where('metadata.result', 'started')->pluck('metadata.volume')->values()->all());
        $this->assertSame([2, 'index'], $audits->where('metadata.result', 'completed')->pluck('metadata.volume')->values()->all());
        $this->assertSame(2, $e->fresh()->download_count);
        $e->refresh();

        // another export's volume is never reachable through this one
        $other = $this->deliver($this->pending('other'));
        $theirs = hash('sha256', $this->fetch("/api/company/data-exports/{$other->id}/download?volume=2")->assertOk()->streamedContent());
        $this->assertSame(CompanyDataExportVolume::where('company_data_export_id', $other->id)->where('number', 2)->value('sha256'), $theirs, 'each export serves only its own published files');
        // a volume row of a NON-published attempt is never served : nothing published by THIS attempt can be verified
        CompanyDataExportVolume::where('company_data_export_id', $e->id)->update(['attempt' => 99]);
        $this->fetch($url.'?volume=2')->assertForbidden()->assertJsonPath('reason', 'regeneration_required');
        CompanyDataExportVolume::where('company_data_export_id', $e->id)->update(['attempt' => $e->attempt]);
        // the summary lists the files without any path
        $summary = $e->fresh()->summary();
        $this->assertSame(array_merge(range(1, $data->count()), ['index']), array_column($summary['volumes'], 'volume'));
        $this->assertStringNotContainsString('company-exports', json_encode($summary));

        // ADR-974.8 : a volume whose content is no longer the published one is NEVER served (not one byte), recorded as
        // damaged (kept, never deleted), and the archive is no longer offered as available
        Storage::disk('local')->put($data[1]->path, 'tampered');
        $refused = $this->fetch($url.'?volume=2')->assertStatus(409)->assertJsonPath('reason', 'volume_unavailable');
        $this->assertStringNotContainsString('tampered', $refused->getContent());
        $this->assertSame('volume_unavailable', $data[1]->fresh()->integrity_reason, 'another size : not the published file');
        $this->assertSame('tampered', Storage::disk('local')->get($data[1]->path), 'kept as found');
        $this->fetch($url.'?volume=1')->assertStatus(409)->assertJsonPath('reason', 'archive_damaged');
        $this->assertSame(2, $e->fresh()->download_count, 'nothing counted');
        // revoked : no volume any more
        $this->service->revoke($e->fresh());
        $this->fetch($url.'?volume=1')->assertStatus(410);
    }

    public function test_a_single_volume_export_keeps_its_historical_link(): void
    {
        $e = $this->deliver($this->pending());
        $r = $this->fetch("/api/company/data-exports/{$e->id}/download")->assertOk();
        $this->assertStringContainsString('export-volumes-974-'.$e->created_at->format('Ymd').'.zip', $r->headers->get('content-disposition'));
        $this->fetch("/api/company/data-exports/{$e->id}/download?volume=1")->assertOk();
        $this->fetch("/api/company/data-exports/{$e->id}/download?volume=index")->assertNotFound();
        $this->assertSame([], $e->fresh()->summary()['volumes']);
    }

    // ── revocation ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_revocation_closes_access_first_then_releases_every_volume_idempotently(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        $e = $this->deliver($this->pending());
        $paths = CompanyDataExportVolume::where('company_data_export_id', $e->id)->pluck('path')->all();
        $this->assertGreaterThan(2, count($paths));
        // a physical deletion that fails : access is closed anyway, the reference stays for the cleanup
        $this->app->instance(\App\Core\Storage\TenantStorage::class, new class extends \App\Core\Storage\TenantStorage
        {
            public function release(string $disk, string $path): bool
            {
                throw new \RuntimeException('disk error');
            }
        });
        $this->service->revoke($e->fresh());
        $this->assertSame([CompanyDataExport::REVOKED, null], [$e->fresh()->status, $e->fresh()->path]);
        $this->assertCount(count($paths), CompanyDataExportVolume::where('company_data_export_id', $e->id)->get(), 'references kept');
        $this->app->forgetInstance(\App\Core\Storage\TenantStorage::class);
        $this->service->revoke($e->fresh()); // idempotent, now succeeds
        $this->service->revoke($e->fresh());
        $this->assertSame([], $this->exportFiles($e));
        foreach ($paths as $p) {
            $this->assertSame('released', StoredFile::where('path_hash', StoredFile::hashOf('local', $p))->value('status'));
        }
    }

    public function test_the_prune_expires_multi_volume_exports_and_releases_every_file(): void
    {
        $this->seedData();
        config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        $e = $this->deliver($this->pending());
        $this->travel((int) config('company_lifecycle.export.ttl_days') + 1)->days();
        $this->assertSame(1, $this->service->pruneExpired());
        $this->assertSame([CompanyDataExport::EXPIRED, null], [$e->fresh()->status, $e->fresh()->path]);
        $this->assertSame([], $this->exportFiles($e));
        $this->assertSame(0, $this->service->pruneExpired());
    }
}
