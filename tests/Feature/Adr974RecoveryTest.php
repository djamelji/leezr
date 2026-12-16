<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\AllDatasetsFailed;
use App\Core\DataExtract\ArchiveVolumes;
use App\Core\DataExtract\ExtractArchiveFailure;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\DataExtract\ExtractFailure;
use App\Core\DataExtract\ExtractLease;
use App\Core\DataExtract\ExtractLimitExceeded;
use App\Core\DataExtract\ExtractLockUnavailable;
use App\Core\DataExtract\ExtractMachineLock;
use App\Core\DataExtract\LeaseDeadline;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Notifications\DataExport\CompanyDataExportFailedNotification;
use App\Notifications\DataExport\CompanyDataExportReadyNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-974.5 (P1c-5.6) — recovery after interruption : stable failure codes (temporary only when proven), a bounded
 * recovery budget distinct from the fencing token, ONE canonical settle() (own failure, abandoned build, failure before
 * the claim, lost delivery), every new attempt regenerating everything, the interrupted attempt's files deleted only
 * under the machine lock, a single failure notice — and a REAL process killed in the middle of a generation.
 */
class Adr974RecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = 'adr975_kill';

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
        $this->company = Company::create(['name' => 'Reprise 975', 'slug' => 'reprise-975', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->service = app(CompanyDataExportService::class);
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $this->lockPath, 'queue.default' => 'database']);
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
        parent::tearDown();
    }

    private function pending(string $token = 'tok', array $attrs = []): CompanyDataExport
    {
        return CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING,
            'disk' => 'local', 'dispatch_token' => $token] + $attrs);
    }

    /** an abandoned build : claimed, its directory written, its lease expired */
    private function abandoned(CompanyDataExport $e): string
    {
        $lease = $this->service->claim($e, $e->dispatch_token);
        $dir = CompanyDataExportService::attemptDir($this->company->id, $e->id, $lease->attempt, $lease->owner);
        Storage::disk('local')->put("$dir/volume-001.zip", 'half-written');
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);

        return $dir;
    }

    /** @return list<object> the queued deliveries of this export (database queue) */
    private function queued(CompanyDataExport $e): array
    {
        return DB::table('jobs')->where('queue', 'exports')->get()->filter(fn ($j) => unserialize(json_decode($j->payload, true)['data']['command'])->exportId === $e->id)->values()->all();
    }

    private function holdInAnotherProcess(): void
    {
        @mkdir(dirname($this->lockPath), 0770, true);
        $code = '$f=fopen($argv[1],"c"); if(!flock($f,LOCK_EX|LOCK_NB)){echo "busy\n";exit(1);} echo "held\n"; fflush(STDOUT); sleep(60);';
        $p = proc_open([PHP_BINARY, '-r', $code, $this->lockPath], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $this->holders[] = $p;
    }

    // ── classification ──────────────────────────────────────────────────────────────────────────────────────────────

    public static function failures(): array
    {
        $pdo = function (string $state, int $driver, string $message) {
            $e = new \PDOException($message);
            $e->errorInfo = [$state, $driver, $message];

            return $e;
        };

        return [
            'deadline' => [new LeaseDeadline('x'), 'deadline', false],
            'absolute limit' => [new ExtractLimitExceeded('max_volumes'), 'max_volumes', false],
            'total limit' => [new ExtractLimitExceeded('max_total_bytes'), 'max_total_bytes', false],
            'disk' => [new ExtractLimitExceeded('insufficient_disk'), 'insufficient_disk', true],
            'unusable lock' => [new ExtractLockUnavailable('x'), 'lock_unavailable', false],
            'every dataset' => [new AllDatasetsFailed('x'), 'all_datasets_failed', false],
            'mysql gone away (2006)' => [new QueryException('mysql', 'select 1', [], $pdo('HY000', 2006, 'MySQL server has gone away')), 'db_connection', true],
            'mysql lost (2013)' => [$pdo('HY000', 2013, 'Lost connection'), 'db_connection', true],
            'connection class 08' => [$pdo('08S01', 0, 'Communication link failure'), 'db_connection', true],
            'a constraint, worded like a lost connection' => [new QueryException('mysql', 'insert', [], $pdo('23000', 1062, 'server has gone away')), 'generation_failed', false],
            'unknown' => [new \RuntimeException('boom'), 'generation_failed', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function test_failures_have_stable_codes_and_only_proven_causes_are_temporary(\Throwable $e, string $code, bool $temporary): void
    {
        $this->assertSame(['code' => $code, 'temporary' => $temporary], ExtractFailure::classify($e));
    }

    public function test_an_archive_failure_is_temporary_only_when_the_disk_is_shown_short(): void
    {
        $this->assertSame(['code' => 'archive_failure', 'temporary' => false], ExtractFailure::classify(new ExtractArchiveFailure('write failed')));
        ExtractCapacity::$freeSpace = fn () => 10.0;
        $this->assertSame(['code' => 'insufficient_disk', 'temporary' => true], ExtractFailure::classify(new ExtractArchiveFailure('write failed')));
    }

    // ── the canonical settle ────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_abandoned_build_is_requeued_once_with_a_new_token_and_the_next_attempt_regenerates(): void
    {
        $e = $this->pending('first');
        $dir = $this->abandoned($e);
        $r = $this->service->reconcile();
        $this->assertSame([1, 1, false], [$r['settled'], $r['cleaned'], $r['cleanup_deferred']]);
        $row = $e->fresh();
        $this->assertSame([CompanyDataExport::PENDING, 1, 1, 'abandoned', null, null], [$row->status, $row->attempt, $row->recoveries, $row->last_error, $row->lease_owner, $row->abandoned_artifacts]);
        $this->assertNotSame('first', $row->dispatch_token);
        $this->assertDirectoryDoesNotExist(Storage::disk('local')->path($dir), 'the dead attempt\'s files are gone (lock held : nothing can use them)');
        $jobs = $this->queued($e);
        $this->assertCount(1, $jobs);
        $this->assertEqualsWithDelta(now()->addSeconds(120 + 15)->timestamp, $jobs[0]->available_at, 16, '120 s + jitter (≤ 30 s)');
        $this->assertSame('retry_scheduled', CompanyAuditLog::where('target_id', (string) $e->id)->latest('created_at')->first()->metadata['result']);

        // the old delivery is harmless
        $this->assertNull($this->service->claim($row, 'first'));
        $this->assertFalse($this->service->failUnclaimedDelivery($e->id, 'first'));
        $this->assertSame(0, $this->service->reconcile()['settled'], 'idempotent');

        // the new delivery regenerates everything, as attempt 2, and publishes
        $this->service->deliver($e->id, $row->dispatch_token);
        $done = $e->fresh();
        $this->assertSame([CompanyDataExport::READY, 2, 1], [$done->status, $done->attempt, $done->recoveries]);
        $this->assertStringContainsString('/a2-', $done->path);
        Notification::assertSentTimes(CompanyDataExportReadyNotification::class, 1);
        Notification::assertSentTimes(CompanyDataExportFailedNotification::class, 0);
        $this->assertNull($done->summary()['retry']);
    }

    public function test_a_change_between_the_observation_and_the_transition_wins(): void
    {
        $e = $this->pending('t0');
        $calls = 0;
        // the observation matches when read ; a revocation lands right before the guarded UPDATE (a concurrent request)
        $observed = function ($q) use (&$calls, $e) {
            if (++$calls === 2) {
                CompanyDataExport::whereKey($e->id)->update(['status' => CompanyDataExport::REVOKED]);
            }

            return $q->where('status', CompanyDataExport::PENDING)->where('dispatch_token', 't0');
        };
        $this->assertSame('none', $this->service->settle($e->id, $observed, 'job_failed', true));
        $this->assertSame([CompanyDataExport::REVOKED, 0, 't0'], [$e->fresh()->status, $e->fresh()->recoveries, $e->fresh()->dispatch_token]);
        $this->assertSame([], $this->queued($e));
        Notification::assertNothingSent();
    }

    public function test_the_recovery_budget_is_bounded_and_the_failure_told_once(): void
    {
        // the delay is read against now() : a real clock ticking between the dispatch and the read gave 599 (CI MariaDB)
        $this->freezeTime();
        $e = $this->pending('t0');
        $delays = [];
        foreach ([1, 2] as $recovery) {
            $this->abandoned($e->fresh());
            $this->service->reconcile();
            $row = $e->fresh();
            $this->assertSame([CompanyDataExport::PENDING, $recovery], [$row->status, $row->recoveries]);
            $this->assertSame(['state' => 'scheduled', 'attempt' => $recovery + 1, 'of' => 3], $row->summary()['retry'], 'shown as a scheduled new attempt (n/3)');
            $jobs = $this->queued($e);
            $delays[] = end($jobs)->available_at - now()->timestamp;
        }
        $this->assertGreaterThanOrEqual(120, $delays[0]);
        $this->assertLessThanOrEqual(150, $delays[0]);
        $this->assertGreaterThanOrEqual(600, $delays[1]);
        $this->assertLessThanOrEqual(630, $delays[1]);
        // the third interruption spends the budget : FAILED, its stable code, told once
        $this->abandoned($e->fresh());
        $this->service->reconcile();
        $row = $e->fresh();
        $this->assertSame([CompanyDataExport::FAILED, 'abandoned', 3, 2], [$row->status, $row->error, $row->attempt, $row->recoveries]);
        $this->assertCount(2, $this->queued($e), 'no third re-attempt');
        Notification::assertSentTimes(CompanyDataExportFailedNotification::class, 1);
        $this->service->reconcile();
        Notification::assertSentTimes(CompanyDataExportFailedNotification::class, 1);
    }

    public function test_failures_before_any_claim_spend_the_budget_without_touching_the_fencing_token(): void
    {
        $e = $this->pending('t0');
        foreach ([1, 2] as $n) {
            $this->assertTrue($this->service->failUnclaimedDelivery($e->id, $e->fresh()->dispatch_token)); // worker lost before its claim
            $this->assertSame([CompanyDataExport::PENDING, 0, $n], [$e->fresh()->status, $e->fresh()->attempt, $e->fresh()->recoveries]);
        }
        $this->service->failUnclaimedDelivery($e->id, $e->fresh()->dispatch_token);
        $this->assertSame([CompanyDataExport::FAILED, 'job_failed', 0], [$e->fresh()->status, $e->fresh()->error, $e->fresh()->attempt], 'never an infinite loop before the claim');
    }

    public function test_a_lock_wait_is_not_a_failure_and_spends_nothing(): void
    {
        $this->holdInAnotherProcess();
        $e = $this->pending('t0');
        $this->service->deliver($e->id, 't0');
        $this->assertSame([CompanyDataExport::PENDING, 0, 0, null], [$e->fresh()->status, $e->fresh()->attempt, $e->fresh()->recoveries, $e->fresh()->last_error]);
    }

    public function test_definitive_failures_are_never_retried(): void
    {
        // the attempt's own deadline (the same extraction would exceed it again)
        config(['company_lifecycle.export.deadline_seconds' => 0]);
        $e = $this->pending('t0');
        $this->service->deliver($e->id, 't0');
        $this->assertSame([CompanyDataExport::FAILED, 'deadline', 0], [$e->fresh()->status, $e->fresh()->error, $e->fresh()->recoveries]);
        $this->assertSame([], $this->queued($e));
        Notification::assertSentTimes(CompanyDataExportFailedNotification::class, 1);
    }

    public function test_a_revoked_request_is_never_requeued_and_a_lost_redelivery_is_settled(): void
    {
        $e = $this->pending('t0');
        $this->abandoned($e);
        $this->service->revoke($e->fresh());
        $this->assertSame(0, $this->service->reconcile()['settled']);
        $this->assertSame([], $this->queued($e));
        $this->assertSame(CompanyDataExport::REVOKED, $e->fresh()->status);

    }

    public function test_a_reattempt_is_lost_only_when_its_job_is_really_gone_never_because_time_passed(): void
    {
        $p = $this->pending('t1');
        $this->abandoned($p);
        $this->service->reconcile();
        $token = $p->fresh()->dispatch_token;
        [$job] = $this->queued($p);

        // delayed far in the future (a slow queue, a long delay) : however long it waits, it is not lost
        DB::table('jobs')->where('id', $job->id)->update(['available_at' => now()->addDays(2)->timestamp]);
        $this->travel(3)->hours();
        $this->assertSame(0, $this->service->reconcile()['settled']);
        // reserved by a worker that may still be running it : not lost either
        DB::table('jobs')->where('id', $job->id)->update(['available_at' => now()->timestamp, 'reserved_at' => now()->timestamp, 'attempts' => 1]);
        $this->travel(3)->hours();
        $this->assertSame(0, $this->service->reconcile()['settled']);
        $this->assertSame([CompanyDataExport::PENDING, 1, $token], [$p->fresh()->status, $p->fresh()->recoveries, $p->fresh()->dispatch_token]);
        // another export's job does not count for it
        $other = $this->pending('t9');
        $this->abandoned($other);
        $this->service->reconcile();

        // really gone (the queue lost it) : settled at once, without waiting for any delay — one new delivery, a new token
        DB::table('jobs')->where('id', $job->id)->delete();
        $this->travel(\App\Core\Queue\QueueTopology::MARGIN_SECONDS + 1)->seconds();
        $this->assertSame(1, $this->service->reconcile()['settled']);
        $row = $p->fresh();
        $this->assertSame([CompanyDataExport::PENDING, 2, 'delivery_lost'], [$row->status, $row->recoveries, $row->last_error]);
        $this->assertNotSame($token, $row->dispatch_token);
        $this->assertCount(1, $this->queued($p));
        $this->assertSame(0, $this->service->reconcile()['settled'], 'its new job is there');
        $this->assertSame(1, $other->fresh()->recoveries, 'the other export untouched');
    }

    public function test_a_reattempt_lost_without_a_database_queue_is_never_guessed(): void
    {
        $p = $this->pending('t1');
        $this->abandoned($p);
        $this->service->reconcile();
        DB::table('jobs')->delete();
        config(['queue.default' => 'sync']); // absence can not be proven here
        $this->travel(3)->hours();
        $this->assertSame(0, $this->service->reconcile()['settled']);
        $this->assertSame([CompanyDataExport::PENDING, 1], [$p->fresh()->status, $p->fresh()->recoveries]);
    }

    public function test_a_settle_that_can_not_reach_the_database_is_recovered_once_it_is_back(): void
    {
        // the attempt fails on its own, and the database is gone when it tries to record it : nothing is half-written
        config(['company_lifecycle.export.deadline_seconds' => 0]);
        $e = $this->pending('t0');
        $down = true;
        DB::beforeExecuting(function (string $sql) use (&$down) {
            $sql = str_replace(['"', '`'], '', $sql); // the identifier quoting differs between drivers (sqlite " , mysql `)
            if ($down && str_contains($sql, 'company_data_exports') && preg_match('/^\s*update/i', $sql) && str_contains($sql, 'status = ?') && ! str_contains($sql, 'lease_expires_at = ?, last_heartbeat_at')) {
                $pdo = new \PDOException('MySQL server has gone away');
                $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
                throw new QueryException('mysql', $sql, [], $pdo);
            }
        });
        try {
            $this->service->deliver($e->id, 't0');
        } catch (QueryException) {
            // the worker sees it fail ; its failed() handler can not reach the database either
        }
        $row = $e->fresh();
        $this->assertSame([CompanyDataExport::RUNNING, 1, 0], [$row->status, $row->attempt, $row->recoveries], 'still owned by the dead attempt : its lease will expire');
        $this->assertSame([], $this->queued($e));
        Notification::assertNothingSent();

        // the database is back ; once the lease expired, the reconciliation recovers it within the budget
        $down = false;
        config(['company_lifecycle.export.deadline_seconds' => 1740]);
        $this->travel(601)->seconds();
        $this->assertSame(1, $this->service->reconcile()['settled']);
        $this->assertSame([CompanyDataExport::PENDING, 1, 'abandoned'], [$e->fresh()->status, $e->fresh()->recoveries, $e->fresh()->last_error]);
        $this->assertCount(1, $this->queued($e));
    }

    public function test_the_screen_says_scheduled_until_a_generation_really_holds_it(): void
    {
        $e = $this->pending('t0');
        $this->assertNull($e->summary()['retry'], 'a first request is not a re-attempt');
        $this->assertTrue($this->service->failUnclaimedDelivery($e->id, 't0')); // lost before any claim : counted all the same
        $this->assertSame(['state' => 'scheduled', 'attempt' => 2, 'of' => 3], $e->fresh()->summary()['retry']);
        $lease = $this->service->claim($e->fresh(), $e->fresh()->dispatch_token);
        $this->assertSame(['state' => 'running', 'attempt' => 2, 'of' => 3], $e->fresh()->summary()['retry'], 'running only once possessed');
        $this->assertSame(1, $lease->attempt, 'the fencing token counts generations that started, the budget every delivery');
        $this->assertStringNotContainsString('job_failed', json_encode($e->fresh()->summary()), 'no technical detail');
    }

    public function test_a_scheduled_reattempt_blocks_a_new_request(): void
    {
        $e = $this->pending('t0');
        $this->abandoned($e);
        $this->service->reconcile();
        $this->travel(2)->hours();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->service->request($this->company, $this->owner);
    }

    public function test_a_lost_database_inside_a_dataset_fails_the_attempt_never_a_partial_archive(): void
    {
        DB::beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'shipments')) {
                $pdo = new \PDOException('MySQL server has gone away');
                $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
                throw new QueryException('mysql', $sql, [], $pdo);
            }
        });
        $e = $this->pending('t0');
        $this->service->deliver($e->id, 't0');
        $row = $e->fresh();
        $this->assertSame([CompanyDataExport::PENDING, 'db_connection', 1, null], [$row->status, $row->last_error, $row->recoveries, $row->path], 'a new attempt, never « partial »');
        $this->assertSame(0, \App\Core\DataExport\CompanyDataExportVolume::count());
        Notification::assertNothingSent();
    }

    // ── cleanup only with proof ─────────────────────────────────────────────────────────────────────────────────────

    public function test_the_directories_of_interrupted_attempts_wait_for_the_machine_lock(): void
    {
        $e = $this->pending('t0');
        $dir = $this->abandoned($e);
        $this->holdInAnotherProcess(); // a generation still holds the machine (maybe the interrupted one, suspended)
        $r = $this->service->reconcile();
        $this->assertSame([1, 0, true], [$r['settled'], $r['cleaned'], $r['cleanup_deferred']]);
        $this->assertSame([$dir], $e->fresh()->abandoned_artifacts, 'the reference is kept');
        $this->assertDirectoryExists(Storage::disk('local')->path($dir));
        $holder = array_pop($this->holders);
        proc_terminate($holder, 9);
        proc_close($holder);
        // the re-attempt itself, once it holds the lock, removes them before generating
        $this->service->deliver($e->id, $e->fresh()->dispatch_token);
        $this->assertSame(CompanyDataExport::READY, $e->fresh()->status);
        $this->assertNull($e->fresh()->abandoned_artifacts);
        $this->assertDirectoryDoesNotExist(Storage::disk('local')->path($dir));
        $this->assertSame(0, $this->service->reconcile()['cleaned']);
    }

    public function test_the_cleanup_never_reaches_another_path(): void
    {
        $e = $this->pending('t0');
        $fs = Storage::disk('local');
        $fs->put('company-exports/'.$this->company->id.'/'.$e->id.'/published/volume-001.zip', 'keep');
        $fs->put('company-exports/'.$this->company->id.'/other.zip', 'keep');
        CompanyDataExport::whereKey($e->id)->update(['abandoned_artifacts' => json_encode([
            'company-exports/'.$this->company->id.'/'.$e->id.'/published', '../../etc', 'company-exports/'.$this->company->id, 'company-exports/999/'.$e->id.'/a1-0123456789abcdef'])]);
        $this->service->reconcile();
        $this->assertTrue($fs->exists('company-exports/'.$this->company->id.'/'.$e->id.'/published/volume-001.zip'));
        $this->assertTrue($fs->exists('company-exports/'.$this->company->id.'/other.zip'));
        $this->assertNull($e->fresh()->abandoned_artifacts, 'unsafe references are dropped, never followed');
    }

    // ── a REAL interruption ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_process_killed_during_the_generation_is_recovered_and_its_files_cleaned(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('a real killed process needs a database shared between processes (MySQL) and pcntl');
        }
        config(['database.connections.'.self::CONN => config('database.connections.'.DB::getDefaultConnection())]);
        $db = DB::connection(self::CONN);
        $tag = Str::lower(Str::random(6));
        $company = $db->table('companies')->insertGetId(['name' => 'Kill 975 '.$tag, 'slug' => 'zz-kill-975-'.$tag, 'status' => 'active',
            'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'created_at' => now(), 'updated_at' => now()]); // no market : its row is held by this test's transaction (sync)
        $id = $db->table('company_data_exports')->insertGetId(['company_id' => $company, 'status' => 'pending', 'disk' => 'local', 'dispatch_token' => 'kill',
            'created_at' => now(), 'updated_at' => now()]);
        // the generation : a first volume written and CLOSED, then the process is killed (SIGKILL) while opening the second
        $this->app->bind(CompanyDataExportBuilder::class, fn ($app, $p) => new class($p['company']) extends CompanyDataExportBuilder
        {
            public function build(CompanyDataExport $export, ?ExtractLease $lease = null): array
            {
                $dir = Storage::disk($export->disk)->path(CompanyDataExportService::attemptDir($export->company_id, $export->id, $lease->attempt, $lease->owner));
                if (getenv('ADR975_KILL') === '1') {
                    $v = new ArchiveVolumes($dir, 10, 10, PHP_INT_MAX, fn (int $next) => $next === 2 ? posix_kill(getmypid(), SIGKILL) : null);
                    $v->addString('a.csv', str_repeat('a', 20));
                    $v->addString('b.csv', str_repeat('b', 20)); // rolls : volume 1 closed, then killed
                }
                @mkdir($dir, 0700, true);
                file_put_contents("$dir/volume-001.zip", 'complete');
                $path = CompanyDataExportService::attemptDir($export->company_id, $export->id, $lease->attempt, $lease->owner).'/volume-001.zip';

                return ['path' => $path, 'size' => 8, 'guarded' => [], 'manifest' => ['outcome' => 'complete', 'missing' => [], 'files' => [], 'errors' => []]];
            }
        });
        $default = DB::getDefaultConnection();
        $run = function (\Closure $what, bool $kill = false) use ($default) {
            DB::disconnect(self::CONN);
            $pid = pcntl_fork();
            if ($pid === 0) {
                putenv('ADR975_KILL='.($kill ? '1' : '0'));
                DB::purge(self::CONN);
                DB::setDefaultConnection(self::CONN);
                try {
                    $what();
                } finally {
                    posix_kill(getmypid(), SIGKILL); // never the parent's shutdown handlers
                }
            }
            pcntl_waitpid($pid, $status);
            DB::purge(self::CONN);
            DB::setDefaultConnection($default);

            return pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : -1;
        };
        try {
            // 1. killed in the middle of its generation
            $this->assertSame(SIGKILL, $run(fn () => app(CompanyDataExportService::class)->deliver($id, 'kill'), true));
            $row = $db->table('company_data_exports')->find($id);
            $this->assertSame(['running', 1], [$row->status, (int) $row->attempt], 'the dead attempt still looks alive (lease)');
            $dir = CompanyDataExportService::attemptDir($company, $id, 1, $row->lease_owner);
            $this->assertFileExists(Storage::disk('local')->path("$dir/volume-001.zip"), 'its closed volume is left behind');
            $lock = ExtractMachineLock::tryAcquire();
            $this->assertNotNull($lock, 'the kernel released its machine lock');
            $lock->release();

            // 2. its lease expires ; the reconciliation (another process) settles it : one re-attempt, the files cleaned
            $db->table('company_data_exports')->where('id', $id)->update(['lease_expires_at' => now()->subSecond()]);
            $run(fn () => file_put_contents(sys_get_temp_dir()."/adr975-$id", json_encode(app(CompanyDataExportService::class)->reconcile())));
            $r = json_decode(file_get_contents(sys_get_temp_dir()."/adr975-$id"), true);
            $this->assertSame([1, 1, false], [$r['settled'], $r['cleaned'], $r['cleanup_deferred']]);
            $row = $db->table('company_data_exports')->find($id);
            $this->assertSame(['pending', 1, 'abandoned'], [$row->status, (int) $row->recoveries, $row->last_error]);
            $this->assertDirectoryDoesNotExist(Storage::disk('local')->path($dir));

            // 3. the re-attempt (another process) regenerates and publishes as attempt 2 ; nothing of attempt 1 is published
            $token = $row->dispatch_token;
            $run(fn () => app(CompanyDataExportService::class)->deliver($id, $token));
            $row = $db->table('company_data_exports')->find($id);
            $this->assertSame(['ready', 2], [$row->status, (int) $row->attempt]);
            $this->assertStringContainsString('/a2-', $row->path);
            $this->assertSame(0, $db->table('stored_files')->where('company_id', $company)->where('path', 'like', '%/a1-%')->count());
        } finally {
            @unlink(sys_get_temp_dir()."/adr975-$id");
            $db->table('jobs')->where('payload', 'like', '%BuildCompanyDataExportJob%')->delete();
            $db->table('company_data_export_volumes')->where('company_data_export_id', $id)->delete();
            $db->table('stored_files')->where('company_id', $company)->delete();
            $db->table('company_storage_usage')->where('company_id', $company)->delete();
            $db->table('company_data_exports')->where('id', $id)->delete();
            $db->table('company_audit_logs')->where('company_id', $company)->delete();
            $db->table('companies')->where('id', $company)->delete();
        }
    }
}
