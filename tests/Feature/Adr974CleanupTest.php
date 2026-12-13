<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\ArchiveVolumes;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\DataExtract\ExtractLease;
use App\Core\DataExtract\ExtractMachineLock;
use App\Core\DataExtract\ExtractOwnership;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\ExtractTemp;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoragePurpose;
use App\Core\Storage\StoredFile;
use App\Core\Storage\TenantStorage;
use App\Modules\Core\DataExport\ArchiveConformity;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Core\DataExport\CompanyDataExportCleaner;
use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-974.6 (P1c-5.7) — secure cleanup of the Data Extract artefacts : S1 interrupted attempts, S2 the files of closed
 * extractions (always through TenantStorage), S3 a bounded physical sweep under ownership proof, S4 the engine's private
 * temporary root ; one engine, run by company-exports:reconcile ; dry-run strictly non mutating ; when in doubt, kept and
 * reported — and REAL interruptions (processes killed) of a generation and of a cleanup.
 */
class Adr974CleanupTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = 'adr976_kill';

    private Company $company;

    private User $owner;

    private string $lockPath;

    private string $tempRoot;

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
        $this->company = Company::create(['name' => 'Nettoyage 976', 'slug' => 'nettoyage-976', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        $this->tempRoot = sys_get_temp_dir().'/leezr-test-xtmp-'.Str::random(10);
        config(['company_lifecycle.export.machine_lock' => $this->lockPath, 'data_extract.temp_root' => $this->tempRoot, 'queue.default' => 'database',
            'company_lifecycle.export.cleanup.min_age_seconds' => 0]);
        ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX;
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
        exec('rm -rf '.escapeshellarg($this->tempRoot));
        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────────────────────────────────────────────

    private function fs()
    {
        return Storage::disk('local');
    }

    private function export(string $status, int $attempt = 1, array $attrs = []): CompanyDataExport
    {
        return CompanyDataExport::create(array_merge(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => $status,
            'disk' => 'local', 'attempt' => $attempt, 'dispatch_token' => 'tok-'.Str::random(6)], $attrs));
    }

    /** an attempt directory as the engine writes it (marker optional) ; returns its relative path */
    private function attemptDir(CompanyDataExport $e, int $attempt, string $owner, array $files = ['volume-001.zip' => 'v1'], bool $marker = true, ?array $markerAs = null): string
    {
        $dir = CompanyDataExportService::attemptDir($e->company_id, $e->id, $attempt, $owner);
        $this->fs()->makeDirectory($dir);
        if ($marker) {
            [$c, $x, $a] = $markerAs ?? [$e->company_id, $e->id, $attempt];
            ExtractOwnership::write($this->fs()->path($dir), $c, $x, $a, substr(hash('sha256', $owner), 0, 16));
        }
        foreach ($files as $name => $content) {
            $this->fs()->put("$dir/$name", $content);
        }

        return $dir;
    }

    /** a published attempt : volumes + index registered (TenantStorage) and recorded */
    private function published(CompanyDataExport $e, int $attempt = 1, string $owner = 'owner-1', int $volumes = 2): string
    {
        $names = [];
        for ($n = 1; $n <= $volumes; $n++) {
            $names[ArchiveVolumes::volumeName($n)] = str_repeat('v', 1000 * $n);
        }
        $names['index.zip'] = str_repeat('i', 500);
        $dir = $this->attemptDir($e, $attempt, $owner, $names);
        $n = 0;
        foreach ($names as $name => $content) {
            $index = $name === 'index.zip';
            CompanyDataExportVolume::create(['company_data_export_id' => $e->id, 'attempt' => $attempt, 'role' => $index ? 'index' : 'data', 'number' => $index ? 0 : ++$n,
                'name' => $name, 'disk' => 'local', 'path' => "$dir/$name", 'size_bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'entries' => 1]);
            app(TenantStorage::class)->adopt($this->company->id, 'local', "$dir/$name", 'exports', StoragePurpose::Temporary, 'system');
        }
        if (in_array($e->status, CompanyDataExport::AVAILABLE, true)) {
            $e->update(['path' => "$dir/index.zip", 'expires_at' => now()->addDays(3)]);
        }

        return $dir;
    }

    private function usage(): int
    {
        return (int) DB::table('company_storage_usage')->where('company_id', $this->company->id)->value('total_bytes');
    }

    private function lock(): ExtractMachineLock
    {
        $l = ExtractMachineLock::tryAcquire();
        $this->assertNotNull($l);

        return $l;
    }

    private function clean(bool $dry = false, bool $withLock = true): array
    {
        $lock = $withLock ? $this->lock() : null;
        try {
            return app(CompanyDataExportCleaner::class)->run($lock, $dry);
        } finally {
            $lock?->release();
        }
    }

    private function holdInAnotherProcess(): void
    {
        @mkdir(dirname($this->lockPath), 0770, true);
        $code = '$f=fopen($argv[1],"c"); if(!flock($f,LOCK_EX|LOCK_NB)){echo "busy\n";exit(1);} echo "held\n"; fflush(STDOUT); sleep(60);';
        $p = proc_open([PHP_BINARY, '-r', $code, $this->lockPath], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $this->holders[] = $p;
    }

    private function issue(string $subject): ?object
    {
        return DB::table('data_extract_cleanup_issues')->where('subject_hash', hash('sha256', $subject))->first();
    }

    // ── S2 : closed extractions ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_closed_extraction_whose_release_did_not_complete_is_released_once_through_tenant_storage(): void
    {
        $e = $this->export(CompanyDataExport::READY);
        $dir = $this->published($e);
        $before = $this->usage();
        $this->assertSame(3500, $before);
        CompanyDataExport::whereKey($e->id)->update(['status' => CompanyDataExport::REVOKED, 'path' => null]); // logical first ; the physical step never ran

        $r = $this->clean()['sources']['s2'];
        $this->assertSame([3, 3500, 3500], [$r['cleaned'], $r['bytes_removed'], $r['storage_reconciled_bytes']]);
        $this->assertSame(0, $this->usage());
        $this->assertSame(0, StoredFile::where('status', 'active')->count());
        $this->assertSame(3, CompanyDataExportVolume::whereNotNull('released_at')->count(), 'the rows stay, as the trace of what was published');
        $this->assertDirectoryDoesNotExist($this->fs()->path($dir), 'its marker alone was left : the directory is gone');

        $again = $this->clean()['sources']['s2'];
        $this->assertSame([0, 0], [$again['cleaned'], $again['storage_reconciled_bytes']], 'idempotent');
        $this->assertSame(0, $this->usage(), 'never decremented twice');
    }

    public function test_an_interruption_between_deletion_accounting_and_forgetting_is_reconciled_without_double_counting(): void
    {
        $e = $this->export(CompanyDataExport::EXPIRED);
        $dir = $this->published($e);
        // crash after the physical deletion of volume 1, before its accounting
        $this->fs()->delete("$dir/volume-001.zip");
        // crash after the accounting release of volume 2, before its reference was forgotten
        app(TenantStorage::class)->release('local', "$dir/volume-002.zip");
        $this->assertSame(1500, $this->usage(), 'volume 1 still counted (its file is gone), volume 2 already uncounted');

        $r = $this->clean()['sources']['s2'];
        $this->assertSame(3, $r['cleaned']);
        $this->assertSame(500, $r['bytes_removed'], 'only the index still had bytes on disk');
        $this->assertSame(1000 + 500, $r['storage_reconciled_bytes'], 'volume 1 (missing but counted) and the index : volume 2 is not counted twice');
        $this->assertSame(0, $this->usage());
        $this->assertSame(0, CompanyDataExportVolume::whereNull('released_at')->count());
    }

    public function test_a_failure_on_the_second_volume_is_retried_with_a_growing_delay_and_reported_after_three_real_failures(): void
    {
        Log::spy();
        $e = $this->export(CompanyDataExport::REVOKED);
        $dir = $this->published($e);
        $blocked = CompanyDataExportVolume::where('name', 'volume-002.zip')->first();
        $this->fs()->delete("$dir/volume-002.zip");
        $this->fs()->makeDirectory("$dir/volume-002.zip/stuck"); // a deletion that really fails (a directory in its place)
        $this->fs()->put("$dir/volume-002.zip/stuck/x", 'x');

        $r = $this->clean()['sources']['s2'];
        $this->assertSame([2, 1], [$r['cleaned'], $r['failed']], 'volume 1 and the index released, volume 2 failed');
        $issue = $this->issue('volume:'.$blocked->id);
        $this->assertSame(['failed', 1, null], [$issue->state, (int) $issue->failures, $issue->reported_at]);

        $r = $this->clean()['sources']['s2'];
        $this->assertSame([0, 1], [$r['failed'], $r['deferred']], 'within its delay : deferred, never counted as a failure');
        $this->travel(301)->seconds();
        $this->clean();
        $this->assertSame(2, (int) $this->issue('volume:'.$blocked->id)->failures);
        $this->travel(301)->seconds();
        $this->assertSame(0, $this->clean()['sources']['s2']['failed'], 'the delay grew (600 s)');
        $this->travel(300)->seconds();
        $out = $this->clean();
        $issue = $this->issue('volume:'.$blocked->id);
        $this->assertSame([3, 1], [(int) $issue->failures, $out['attention']]);
        $this->assertNotNull($issue->reported_at);
        Log::shouldHaveReceived('warning')->with('data-extract.cleanup.attention', \Mockery::on(fn ($c) => $c['failures'] === 3 && ! isset($c['path'])))->once();
        $this->assertSame(1, Artisan::call('company-exports:reconcile'), 'the automations health shows it (the task fails)');

        // once the cause is removed, the next due pass cleans and resolves it
        exec('rm -rf '.escapeshellarg($this->fs()->path("$dir/volume-002.zip")));
        $this->travel(2)->hours();
        $this->assertSame(1, $this->clean()['sources']['s2']['cleaned']);
        $this->assertNotNull($this->issue('volume:'.$blocked->id)->resolved_at);
        $this->assertSame(0, Artisan::call('company-exports:reconcile'));
    }

    public function test_available_extractions_and_business_files_are_never_released(): void
    {
        $ready = $this->export(CompanyDataExport::READY);
        $dir = $this->published($ready);
        // a historical single archive still served, and one whose path a business row uses (an original document)
        $served = 'company-exports/'.$this->company->id.'/'.Str::uuid().'.zip';
        $this->fs()->put($served, 'served');
        $this->export(CompanyDataExport::PARTIAL, 0, ['path' => $served, 'expires_at' => now()->addDay()]);
        $original = 'company-exports/'.$this->company->id.'/'.Str::uuid().'.zip';
        $this->fs()->put($original, 'original');
        foreach ([$served, $original] as $p) {
            app(TenantStorage::class)->adopt($this->company->id, 'local', $p, 'exports', StoragePurpose::Temporary, 'system');
        }
        StoredFile::query()->update(['created_at' => now()->subDays(30)]);
        DB::table('company_documents')->insert(['company_id' => $this->company->id, 'document_type_id' => $this->documentType(), 'file_path' => $original,
            'file_name' => 'x.zip', 'file_size_bytes' => 8, 'mime_type' => 'application/zip', 'uploaded_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->usage();

        $r = $this->clean()['sources'];
        $this->assertSame(0, $r['s2']['cleaned']);
        $this->assertSame(1, $r['s2']['unsafe'], 'a business reference is never bypassed — reported');
        $this->assertSame('business_reference', $this->issue('stored:'.StoredFile::where('path', $original)->value('id'))->reason);
        $this->assertSame($before, $this->usage());
        foreach ([$served, $original, "$dir/volume-001.zip", "$dir/index.zip"] as $p) {
            $this->assertTrue($this->fs()->exists($p), $p);
        }
        $this->assertSame(0, $r['s3']['cleaned'], 'the published directory is protected from the sweep too');
    }

    public function test_a_historical_single_archive_is_released_only_when_old_enough_and_unused(): void
    {
        $old = 'company-exports/'.$this->company->id.'/'.Str::uuid().'.zip';
        $recent = 'company-exports/'.$this->company->id.'/'.Str::uuid().'.zip';
        foreach ([$old, $recent] as $p) {
            $this->fs()->put($p, 'legacy');
            app(TenantStorage::class)->adopt($this->company->id, 'local', $p, 'exports', StoragePurpose::Temporary, 'system');
        }
        StoredFile::where('path', $old)->update(['created_at' => now()->subDays(9)]);
        $r = $this->clean()['sources']['s2'];
        $this->assertSame(1, $r['cleaned']);
        $this->assertFalse($this->fs()->exists($old));
        $this->assertTrue($this->fs()->exists($recent), 'within any availability window : kept');
    }

    // ── S1 : interrupted attempts ──────────────────────────────────────────────────────────────────────────────────

    public function test_an_abandoned_attempt_is_removed_one_level_and_forgotten_but_unexpected_content_is_kept_and_reported_at_once(): void
    {
        $e = $this->export(CompanyDataExport::FAILED, 2);
        $clean = $this->attemptDir($e, 1, 'o1', ['volume-001.zip' => 'a', 'volume-002.zip.Ab12Cd' => 'libzip temporary']);
        $odd = $this->attemptDir($e, 2, 'o2', ['volume-001.zip' => 'a', 'notes.txt' => 'not the engine\'s']);
        $e->update(['abandoned_artifacts' => [$clean, $odd]]);

        $out = $this->clean();
        $r = $out['sources']['s1'];
        $this->assertSame([1, 1], [$r['cleaned'], $r['unsafe']]);
        $this->assertDirectoryDoesNotExist($this->fs()->path($clean));
        $this->assertFileExists($this->fs()->path("$odd/notes.txt"), 'when in doubt : kept, whole');
        $this->assertFileExists($this->fs()->path("$odd/volume-001.zip"));
        $this->assertSame([$odd], $e->fresh()->abandoned_artifacts, 'its reference kept');
        $issue = $this->issue($odd);
        $this->assertSame(['unsafe', 'unexpected_file'], [$issue->state, $issue->reason]);
        $this->assertNotNull($issue->reported_at, 'reported at the first detection');
        $this->assertSame(1, $out['attention']);

    }

    public function test_an_acknowledgement_only_silences_that_finding_and_never_permits_a_deletion(): void
    {
        Log::spy();
        $e = $this->export(CompanyDataExport::FAILED, 1);
        $odd = $this->attemptDir($e, 1, 'o1', ['volume-001.zip' => 'a', 'notes.txt' => 'not the engine\'s']);
        $e->update(['abandoned_artifacts' => [$odd]]);
        $this->assertSame(1, Artisan::call('company-exports:reconcile'));
        $issue = $this->issue($odd);
        $this->assertSame(1, Artisan::call('company-exports:reconcile', ['--acknowledge' => 999999]), 'an unknown finding : nothing acknowledged');

        $this->assertSame(0, Artisan::call('company-exports:reconcile', ['--acknowledge' => $issue->id]));
        $this->assertSame(1, Artisan::call('company-exports:reconcile', ['--acknowledge' => $issue->id]), 'once');
        $this->assertFileExists($this->fs()->path("$odd/notes.txt"), 'nothing deleted by the acknowledgement');
        // the next due passes : re-inspected, still kept whole, the task healthy, never re-alerted
        foreach ([1, 2] as $_) {
            $this->travel(7)->hours();
            $this->assertSame(0, Artisan::call('company-exports:reconcile'));
            $this->assertFileExists($this->fs()->path("$odd/notes.txt"));
            $this->assertFileExists($this->fs()->path("$odd/volume-001.zip"));
            $this->assertSame([$odd], $e->fresh()->abandoned_artifacts);
        }
        $this->assertNotNull($this->issue($odd)->acknowledged_at);
        Log::shouldHaveReceived('warning')->with('data-extract.cleanup.attention', \Mockery::any())->once();

        // a DIFFERENT finding on the same directory : new, reported again, the task fails again
        $this->fs()->delete("$odd/notes.txt");
        symlink('/etc/hosts', $this->fs()->path("$odd/volume-002.zip"));
        $this->travel(7)->hours();
        $this->assertSame(1, Artisan::call('company-exports:reconcile'));
        $this->assertSame(['symlink', null], [$this->issue($odd)->reason, $this->issue($odd)->acknowledged_at]);
        Log::shouldHaveReceived('warning')->with('data-extract.cleanup.attention', \Mockery::any())->twice();
        $this->assertTrue(is_link($this->fs()->path("$odd/volume-002.zip")));

        // another subject is never covered by it
        $other = $this->attemptDir($this->export(CompanyDataExport::FAILED, 1), 1, 'x', ['x.txt' => 'x']);
        $this->travel(7)->hours();
        Artisan::call('company-exports:reconcile');
        $this->assertNull($this->issue($other)->acknowledged_at);

        // the operator removes the cause : the next pass cleans and resolves it
        unlink($this->fs()->path("$odd/volume-002.zip"));
        $this->travel(7)->hours();
        Artisan::call('company-exports:reconcile');
        $this->assertDirectoryDoesNotExist($this->fs()->path($odd));
        $this->assertNotNull($this->issue($odd)->resolved_at);
    }

    public function test_a_file_replaced_between_the_inspection_and_the_removal_stops_it(): void
    {
        $root = $this->fs()->path('');
        $dir = $this->attemptDir($this->export(CompanyDataExport::FAILED, 1), 1, 'o1', ['volume-001.zip' => 'a', 'volume-002.zip' => 'b']);
        $seen = \App\Core\DataExtract\SafeDirectory::inspect($root, $dir, CompanyDataExportCleaner::ATTEMPT_FILES);
        $this->assertSame('ok', $seen['state']);
        file_put_contents($this->fs()->path("$dir/swap"), 'someone else\'s');
        rename($this->fs()->path("$dir/swap"), $this->fs()->path("$dir/volume-002.zip")); // another inode under the same name

        $done = \App\Core\DataExtract\SafeDirectory::remove($root, $dir, $seen);
        $this->assertSame([false, 'changed'], [$done['removed'], $done['reason']]);
        $this->assertSame('someone else\'s', file_get_contents($this->fs()->path("$dir/volume-002.zip")));
    }

    public function test_a_closed_extraction_volume_still_served_by_an_available_one_is_never_released(): void
    {
        $closed = $this->export(CompanyDataExport::REVOKED);
        $dir = $this->published($closed, 1, 'o1', 1);
        $this->export(CompanyDataExport::READY, 1, ['path' => "$dir/volume-001.zip", 'expires_at' => now()->addDay()]); // contradictory, but served
        $r = $this->clean()['sources']['s2'];
        $this->assertSame(1, $r['cleaned'], 'its index only');
        $this->assertSame(2, $r['protected'], 'through its volume row, then through its registry entry');
        $this->assertTrue($this->fs()->exists("$dir/volume-001.zip"));
        $this->assertNull(CompanyDataExportVolume::where('name', 'volume-001.zip')->value('released_at'));
    }

    public function test_a_link_anywhere_is_never_followed(): void
    {
        $outside = sys_get_temp_dir().'/leezr-test-target-'.Str::random(8);
        mkdir($outside);
        file_put_contents("$outside/precious", 'keep');
        try {
            $e = $this->export(CompanyDataExport::FAILED, 3);
            $nested = $this->attemptDir($e, 1, 'o1');
            symlink("$outside/precious", $this->fs()->path("$nested/volume-002.zip"));
            $asDir = CompanyDataExportService::attemptDir($e->company_id, $e->id, 2, 'o2');
            symlink($outside, $this->fs()->path($asDir));
            $subdir = $this->attemptDir($e, 3, 'o3');
            $this->fs()->makeDirectory("$subdir/volume-003.zip"); // a directory, even under an expected name
            $this->fs()->put("$subdir/volume-003.zip/volume-001.zip", 'inside');
            // a link higher up : the extraction's own directory points elsewhere
            $other = $this->export(CompanyDataExport::FAILED, 1);
            mkdir("$outside/a1-".str_repeat('0', 16));
            file_put_contents("$outside/a1-".str_repeat('0', 16).'/volume-001.zip', 'keep too');
            symlink($outside, $this->fs()->path('company-exports/'.$this->company->id.'/'.$other->id));
            $higher = 'company-exports/'.$this->company->id.'/'.$other->id.'/a1-'.str_repeat('0', 16);
            $e->update(['abandoned_artifacts' => [$nested, $asDir, $subdir]]);
            $other->update(['abandoned_artifacts' => [$higher]]);

            $r = $this->clean()['sources']['s1'];
            $this->assertSame([0, 4], [$r['cleaned'], $r['unsafe']]);
            $this->assertSame('keep', file_get_contents("$outside/precious"));
            $this->assertSame('keep too', file_get_contents("$outside/a1-".str_repeat('0', 16).'/volume-001.zip'));
            $this->assertTrue(is_link($this->fs()->path($asDir)));
            $this->assertFileExists($this->fs()->path("$subdir/volume-003.zip/volume-001.zip"));
            $this->assertSame(['symlink', 'symlink', 'unexpected_directory', 'symlink'],
                [$this->issue($nested)->reason, $this->issue($asDir)->reason, $this->issue($subdir)->reason, $this->issue($higher)->reason], 'refused at the first check : the link itself');
        } finally {
            exec('rm -rf '.escapeshellarg($outside));
        }
    }

    public function test_an_abandoned_reference_that_names_a_published_or_foreign_place_is_never_followed(): void
    {
        $e = $this->export(CompanyDataExport::READY, 2);
        $published = $this->published($e, 2, 'o2');
        $other = $this->export(CompanyDataExport::RUNNING, 1, ['lease_owner' => 'o1', 'lease_expires_at' => now()->addMinutes(5)]); // alive : protected from S3 too
        $foreign = $this->attemptDir($other, 1, 'o1');
        $e->update(['abandoned_artifacts' => [$published, $foreign, '../../etc', 'company-exports/'.$this->company->id.'/'.$e->id.'/a9-0123456789abcdef']]);

        $r = $this->clean()['sources']['s1'];
        $this->assertSame(0, $r['cleaned']);
        $this->assertSame(4, $r['unsafe'], 'published (contradictory), another export\'s, a traversal, an attempt that never existed');
        $this->assertFileExists($this->fs()->path("$published/index.zip"));
        $this->assertFileExists($this->fs()->path("$foreign/volume-001.zip"));
        $this->assertSame([$published], $e->fresh()->abandoned_artifacts, 'invalid references forgotten, the contradictory one kept');
    }

    public function test_a_revocation_during_a_generation_records_its_directory_atomically_and_the_files_wait_for_the_lock(): void
    {
        $e = $this->export(CompanyDataExport::PENDING, 0, ['dispatch_token' => 't0']);
        $service = app(CompanyDataExportService::class);
        $lease = $service->claim($e, 't0');
        $dir = CompanyDataExportService::attemptDir($e->company_id, $e->id, $lease->attempt, $lease->owner);
        $this->fs()->put("$dir/volume-001.zip", 'half');
        ExtractOwnership::write($this->fs()->path($dir), $e->company_id, $e->id, 1, substr(hash('sha256', $lease->owner), 0, 16));

        $service->revoke($e->fresh());
        $row = $e->fresh();
        $this->assertSame([CompanyDataExport::REVOKED, [$dir], null], [$row->status, $row->abandoned_artifacts, $row->lease_owner]);
        $this->assertNull($service->claim($row, 't0'), 'no later delivery can claim it');
        $this->assertSame(0, CompanyDataExport::query()->where('id', $e->id)->where('status', 'running')->count(), 'its publication is fenced off');

        $this->holdInAnotherProcess(); // the worker may still be writing : nothing is removed
        $r = app(CompanyDataExportService::class)->reconcile();
        $this->assertTrue($r['cleanup_deferred']);
        $this->assertFileExists($this->fs()->path("$dir/volume-001.zip"));
        $this->assertNull($this->issue($dir), 'a deferral is never a failure');
        $h = array_pop($this->holders);
        proc_terminate($h, 9);
        proc_close($h);
        $this->assertSame(1, app(CompanyDataExportService::class)->reconcile()['cleanup']['sources']['s1']['cleaned']);
        $this->assertDirectoryDoesNotExist($this->fs()->path($dir));
        $this->assertNull($e->fresh()->abandoned_artifacts);
        $this->assertSame(0, DB::table('jobs')->count(), 'never re-queued');
    }

    // ── S3 : physical sweep ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_sweep_removes_only_directories_whose_ownership_is_demonstrated(): void
    {
        $ready = $this->export(CompanyDataExport::READY, 2);
        $this->published($ready, 2, 'cur');
        $old = $this->attemptDir($ready, 1, 'old');                                   // an older attempt of a live export : marker agrees
        $historical = $this->attemptDir($ready, 1, 'hist', ['volume-001.zip' => 'h'], false); // before markers : DB evidence (attempt 1 ≤ 2)
        $future = $this->attemptDir($ready, 7, 'fut');                                // an attempt the export never reached
        $liar = $this->attemptDir($ready, 1, 'liar', ['volume-001.zip' => 'l'], true, [$this->company->id, $ready->id + 50, 1]);
        $ghostId = $ready->id + 100;
        $ghost = 'company-exports/'.$this->company->id.'/'.$ghostId.'/a1-'.substr(hash('sha256', 'g'), 0, 16);
        $this->fs()->put("$ghost/volume-001.zip", 'g'); // export gone, no marker : unproven
        $marked = 'company-exports/'.$this->company->id.'/'.($ghostId + 1).'/a1-'.substr(hash('sha256', 'm'), 0, 16);
        $this->fs()->put("$marked/volume-001.zip", 'm'); // export gone, its marker agrees : the engine's
        ExtractOwnership::write($this->fs()->path($marked), $this->company->id, $ghostId + 1, 1, substr(hash('sha256', 'm'), 0, 16));
        $neighbour = 'company-exports/'.$this->company->id.'/'.$ready->id.'/a1-'.substr(hash('sha256', 'old'), 0, 16).'x';
        $this->fs()->put("$neighbour/volume-001.zip", 'n');
        $this->fs()->put('documents/'.$this->company->id.'/contract.pdf', 'original');

        $r = $this->clean()['sources']['s3'];
        $this->assertSame(3, $r['cleaned'], 'the older attempt, the historical one, the marked orphan');
        foreach ([$old, $historical, $marked] as $d) {
            $this->assertDirectoryDoesNotExist($this->fs()->path($d), $d);
        }
        foreach ([$future, $liar, $ghost, $neighbour] as $d) {
            $this->assertDirectoryExists($this->fs()->path($d), $d);
        }
        $this->assertSame(['attempt_unknown', 'marker_mismatch', 'owner_unproven'], [$this->issue($future)->reason, $this->issue($liar)->reason, $this->issue($ghost)->reason]);
        $this->assertSame(1, $r['unproven'], 'the neighbour with a similar name is not the engine\'s to judge');
        $this->assertSame(1, CompanyDataExportVolume::where('company_data_export_id', $ready->id)->where('name', 'index.zip')->whereNull('released_at')->count());
        $this->assertTrue($this->fs()->exists('documents/'.$this->company->id.'/contract.pdf'));
        $this->assertSame(3, StoredFile::where('status', 'active')->count(), 'the published archive untouched');
    }

    public function test_the_sweep_waits_for_old_enough_directories_and_never_touches_a_live_attempt(): void
    {
        config(['company_lifecycle.export.cleanup.min_age_seconds' => 3600]);
        $running = $this->export(CompanyDataExport::RUNNING, 3, ['lease_owner' => 'live', 'lease_expires_at' => now()->addMinutes(5)]);
        $live = $this->attemptDir($running, 3, 'live');
        $stale = $this->attemptDir($running, 2, 'gone');
        $r = $this->clean()['sources']['s3'];
        $this->assertSame([0, 1, 1], [$r['cleaned'], $r['deferred'], $r['protected']]);
        touch($this->fs()->path($stale), time() - 7200);
        $this->assertSame(1, $this->clean()['sources']['s3']['cleaned']);
        $this->assertDirectoryExists($this->fs()->path($live));
    }

    public function test_the_sweep_is_bounded_resumes_past_a_blocked_candidate_and_starts_new_cycles(): void
    {
        config(['company_lifecycle.export.cleanup.sweep_directories' => 1]);
        $dirs = [];
        foreach ([1, 2, 3] as $i) {
            $e = $this->export(CompanyDataExport::FAILED, 1);
            $dirs[$i] = $this->attemptDir($e, 1, "o$i", $i === 1 ? ['volume-001.zip' => 'a', 'odd.bin' => 'x'] : ['volume-001.zip' => 'a']);
        }
        $cursor = fn () => DB::table('data_extract_cleanup_cursors')->where('name', 's3')->first();
        $this->assertSame(1, $this->clean()['sources']['s3']['unsafe'], 'pass 1 : the blocked one, reported');
        $this->assertSame(0, (int) $cursor()->cycle);
        $this->assertSame(1, $this->clean()['sources']['s3']['cleaned'], 'pass 2 : the next one — never stuck on the blocked candidate');
        $this->assertSame(0, (int) $cursor()->cycle);
        $this->assertSame(1, $this->clean()['sources']['s3']['cleaned'], 'pass 3 : the last one — the cycle is complete');
        $this->assertSame([1, null], [(int) $cursor()->cycle, $cursor()->position]);
        $r = $this->clean()['sources']['s3'];
        $this->assertSame([0, 1, 2], [$r['cleaned'], $r['deferred'], (int) $cursor()->cycle], 'a new cycle from the start : the blocked one waits for its delay');
        $this->assertDirectoryExists($this->fs()->path($dirs[1]));
    }

    // ── S4 : the engine's temporary root ───────────────────────────────────────────────────────────────────────────

    public function test_the_temporary_root_is_private_swept_under_the_lock_and_never_beyond_it(): void
    {
        $zip = new \ZipArchive;
        $zip->open($zipPath = sys_get_temp_dir().'/leezr-test-zip-'.Str::random(8).'.zip', \ZipArchive::CREATE);
        $sink = new ExtractSink($zip);
        $sink->tempScope = 'e1-a1-'.str_repeat('a', 16);
        $sink->csv('x.csv', 'x', ['a'], [[1]]); // writes a private file
        $root = ExtractTemp::root();
        $this->assertSame('0700', substr(sprintf('%o', fileperms($root)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms("$root/e1-a1-".str_repeat('a', 16))), -4));
        $zip->close();
        unset($sink);
        @unlink($zipPath);
        $this->assertDirectoryDoesNotExist("$root/e1-a1-".str_repeat('a', 16), 'a sink that ends removes its own directory');
        // what a killed generation leaves : its scope directory with private files
        mkdir("$root/e9-a2-".str_repeat('b', 16), 0700);
        file_put_contents("$root/e9-a2-".str_repeat('b', 16).'/'.str_repeat('c', 24), 'left over');
        mkdir("$root/e9-a3-".str_repeat('d', 16), 0700);
        file_put_contents("$root/e9-a3-".str_repeat('d', 16).'/unexpected.txt', 'not a sink file');
        file_put_contents("$root/stray", 'not the engine\'s');
        $legacy = sys_get_temp_dir().'/leezr-extract-'.bin2hex(random_bytes(12));
        mkdir($legacy, 0700);

        $this->holdInAnotherProcess();
        $this->assertSame(1, app(CompanyDataExportCleaner::class)->run(null)['sources']['s4']['deferred'], 'lock busy : nothing touched');
        $h = array_pop($this->holders);
        proc_terminate($h, 9);
        proc_close($h);

        $out = $this->clean();
        $r = $out['sources']['s4'];
        $this->assertSame([1, 2], [$r['cleaned'], $r['unsafe']]);
        $this->assertDirectoryDoesNotExist("$root/e9-a2-".str_repeat('b', 16));
        $this->assertFileExists("$root/e9-a3-".str_repeat('d', 16).'/unexpected.txt');
        $this->assertFileExists("$root/stray");
        $this->assertDirectoryExists($legacy, 'the historical system temporaries : reported only');
        $this->assertGreaterThanOrEqual(1, $this->clean(true)['legacy_temp']['directories']);
        rmdir($legacy);
    }

    public function test_download_checks_create_nothing_in_the_protected_root_and_never_wait_for_the_generation_lock(): void
    {
        $this->holdInAnotherProcess(); // a generation runs
        $t = microtime(true);
        $withdrawn = ArchiveConformity::documentsWithdrawn($this->company, $this->owner, ['delivered_documents' => ['company_documents#999999']]);
        $this->assertTrue($withdrawn);
        $this->assertLessThan(2.0, microtime(true) - $t, 'no dependency on the generation lock');
        $this->assertFalse(is_dir(ExtractTemp::root()) && count(scandir(ExtractTemp::root())) > 2, 'no artefact created');
    }

    // ── dry-run and the command ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_dry_run_decides_like_a_real_pass_and_changes_nothing(): void
    {
        Queue::fake();
        $closed = $this->export(CompanyDataExport::REVOKED);
        $dir = $this->published($closed);
        $abandoned = $this->export(CompanyDataExport::FAILED, 1);
        $a = $this->attemptDir($abandoned, 1, 'a');
        $abandoned->update(['abandoned_artifacts' => [$a]]);
        $stale = $this->export(CompanyDataExport::RUNNING, 1, ['lease_owner' => 'dead', 'lease_expires_at' => now()->subMinute()]);
        mkdir(ExtractTemp::ensureRoot().'/x-'.str_repeat('e', 24), 0700);
        $odd = $this->attemptDir($this->export(CompanyDataExport::FAILED, 1), 1, 'odd', ['x.txt' => 'x']);
        $snapshot = fn () => [DB::table('company_data_exports')->orderBy('id')->get()->toArray(), DB::table('stored_files')->orderBy('id')->get()->toArray(),
            DB::table('company_data_export_volumes')->orderBy('id')->get()->toArray(), DB::table('company_storage_usage')->get()->toArray(),
            DB::table('data_extract_cleanup_issues')->count(), DB::table('data_extract_cleanup_cursors')->count(), DB::table('company_audit_logs')->count(),
            $this->fs()->allFiles('company-exports'), scandir(ExtractTemp::root())];
        $before = $snapshot();

        $this->assertSame(0, Artisan::call('company-exports:reconcile', ['--dry-run' => true]));
        $out = json_decode(trim(Artisan::output()), true);
        $this->assertTrue($out['dry_run']);
        $this->assertSame(1, $out['settled'], 'the stale build it would settle');
        $this->assertSame(3, $out['sources']['s2']['deletable']);
        $this->assertSame(1, $out['sources']['s1']['deletable']);
        $this->assertSame(1, $out['sources']['s4']['deletable']);
        $this->assertSame(1, $out['sources']['s3']['unsafe'], 'reported in the summary');
        $this->assertStringNotContainsString('company-exports/', Artisan::output(), 'no path in the output');
        $this->assertEquals($before, $snapshot(), 'nothing changed');
        $this->assertSame(CompanyDataExport::RUNNING, $stale->fresh()->status);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    // ── REAL interruptions ─────────────────────────────────────────────────────────────────────────────────────────

    private function fork(\Closure $what, string $mode): int
    {
        $default = DB::getDefaultConnection();
        DB::disconnect(self::CONN);
        $pid = pcntl_fork();
        if ($pid === 0) {
            putenv('ADR976_MODE='.$mode);
            DB::purge(self::CONN);
            DB::setDefaultConnection(self::CONN);
            try {
                $what();
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }
        pcntl_waitpid($pid, $status);
        clearstatcache(); // the child changed the file system : never trust this process's stat cache
        DB::purge(self::CONN);
        DB::setDefaultConnection($default);

        return pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : -1;
    }

    public function test_real_kills_of_a_revoked_generation_and_of_a_cleanup_are_recovered(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('real killed processes need a database shared between processes (MySQL) and pcntl');
        }
        config(['database.connections.'.self::CONN => config('database.connections.'.DB::getDefaultConnection())]);
        $db = DB::connection(self::CONN);
        $tag = Str::lower(Str::random(6));
        $company = $db->table('companies')->insertGetId(['name' => 'Kill 976 '.$tag, 'slug' => 'zz-kill-976-'.$tag, 'status' => 'active',
            'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'created_at' => now(), 'updated_at' => now()]);
        $id = $db->table('company_data_exports')->insertGetId(['company_id' => $company, 'status' => 'pending', 'disk' => 'local', 'dispatch_token' => 'kill',
            'created_at' => now(), 'updated_at' => now()]);
        // a generation that writes a private temporary file and a closed first volume, then is killed (SIGKILL)
        $this->app->bind(CompanyDataExportBuilder::class, fn ($app, $p) => new class($p['company']) extends CompanyDataExportBuilder
        {
            public function build(CompanyDataExport $export, ?ExtractLease $lease = null): array
            {
                $base = CompanyDataExportService::attemptDir($export->company_id, $export->id, $lease->attempt, $lease->owner);
                $dir = Storage::disk($export->disk)->path($base);
                @mkdir($dir, 0700, true);
                ExtractOwnership::write($dir, $export->company_id, $export->id, $lease->attempt, substr(hash('sha256', $lease->owner), 0, 16));
                $zip = new \ZipArchive;
                $zip->open($dir.'/scratch.zip', \ZipArchive::CREATE);
                $sink = new ExtractSink($zip);
                $sink->tempScope = ExtractTemp::scopeFor($export->id, $lease->attempt, substr(hash('sha256', $lease->owner), 0, 16));
                $sink->csv('t.csv', 't', ['a'], [[1]]); // a private file : the zip is never closed (killed first)
                $v = new ArchiveVolumes($dir, 10, 10, PHP_INT_MAX, fn (int $next) => $next === 2 ? posix_kill(getmypid(), SIGKILL) : null);
                $v->addString('a.csv', str_repeat('a', 20));
                $v->addString('b.csv', str_repeat('b', 20));

                throw new \LogicException('never reached');
            }
        });
        try {
            // 1. killed mid-generation ; then revoked (the operator) : its directory recorded with the revocation
            $this->assertSame(SIGKILL, $this->fork(fn () => app(CompanyDataExportService::class)->deliver($id, 'kill'), 'build'));
            $row = $db->table('company_data_exports')->find($id);
            $dir = CompanyDataExportService::attemptDir($company, $id, 1, $row->lease_owner);
            $scope = ExtractTemp::root().'/e'.$id.'-a1-'.substr(hash('sha256', $row->lease_owner), 0, 16);
            $this->assertDirectoryExists($scope, 'its private temporaries are left behind');
            $this->fork(fn () => app(CompanyDataExportService::class)->revoke(CompanyDataExport::findOrFail($id)), 'revoke');
            $this->assertSame([$dir], json_decode($db->table('company_data_exports')->where('id', $id)->value('abandoned_artifacts'), true));

            // 2. a cleanup (another process) removes the attempt and the temporaries — the kernel released the machine lock
            $this->fork(fn () => app(CompanyDataExportService::class)->reconcile(), 'clean');
            $this->assertDirectoryDoesNotExist(Storage::disk('local')->path($dir));
            $this->assertDirectoryDoesNotExist($scope);
            $this->assertNull($db->table('company_data_exports')->where('id', $id)->value('abandoned_artifacts'));

            // 3. a published archive later revoked ; the cleanup is killed between the physical deletion and the accounting
            $path = "company-exports/$company/$id/a1-".str_repeat('f', 16).'/volume-001.zip';
            Storage::disk('local')->put($path, str_repeat('z', 4000));
            $vol = $db->table('company_data_export_volumes')->insertGetId(['company_data_export_id' => $id, 'attempt' => 1, 'role' => 'data', 'number' => 1, 'name' => 'volume-001.zip',
                'disk' => 'local', 'path' => $path, 'size_bytes' => 4000, 'sha256' => str_repeat('0', 64), 'entries' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->fork(fn () => app(TenantStorage::class)->adopt($company, 'local', $path, 'exports', StoragePurpose::Temporary, 'system'), 'adopt');
            $this->assertSame(4000, (int) $db->table('company_storage_usage')->where('company_id', $company)->value('total_bytes'));
            $this->app->bind(TenantStorage::class, fn () => new class extends TenantStorage
            {
                public function release(string $disk, string $path): bool
                {
                    Storage::disk($disk)->delete($path);
                    posix_kill(getmypid(), SIGKILL); // the physical deletion happened, the accounting never will in this process
                }
            });
            $this->assertSame(SIGKILL, $this->fork(fn () => app(CompanyDataExportService::class)->reconcile(), 'clean-killed'));
            $this->assertFalse(Storage::disk('local')->exists($path));
            $this->assertSame(4000, (int) $db->table('company_storage_usage')->where('company_id', $company)->value('total_bytes'), 'still counted : the crash window');
            $this->app->forgetInstance(TenantStorage::class);
            $this->app->offsetUnset(TenantStorage::class);
            $this->fork(fn () => app(CompanyDataExportService::class)->reconcile(), 'clean-again');
            $this->assertSame(0, (int) $db->table('company_storage_usage')->where('company_id', $company)->value('total_bytes'), 'reconciled once');
            $this->assertNotNull($db->table('company_data_export_volumes')->where('id', $vol)->value('released_at'));
            $this->fork(fn () => app(CompanyDataExportService::class)->reconcile(), 'clean-third');
            $this->assertSame(0, (int) $db->table('company_storage_usage')->where('company_id', $company)->value('total_bytes'), 'never twice');
        } finally {
            $db->table('jobs')->where('payload', 'like', '%BuildCompanyDataExportJob%')->delete();
            $db->table('data_extract_cleanup_issues')->where('company_id', $company)->delete();
            $db->table('data_extract_cleanup_cursors')->delete();
            $db->table('company_data_export_volumes')->where('company_data_export_id', $id)->delete();
            $db->table('stored_files')->where('company_id', $company)->delete();
            $db->table('company_storage_usage')->where('company_id', $company)->delete();
            $db->table('company_data_exports')->where('id', $id)->delete();
            $db->table('company_audit_logs')->where('company_id', $company)->delete();
            $db->table('companies')->where('id', $company)->delete();
        }
    }

    private function documentType(): int
    {
        return (int) (DB::table('document_types')->value('id') ?? DB::table('document_types')->insertGetId(['code' => 'cleanup_976', 'scope' => 'company', 'label' => 'x', 'created_at' => now(), 'updated_at' => now()]));
    }
}
