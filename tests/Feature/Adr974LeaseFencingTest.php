<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\ExtractLease;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\LeaseLost;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoredFile;
use App\Core\Storage\TenantStorage;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\Jobs\BuildCompanyDataExportJob;
use App\Notifications\DataExport\CompanyDataExportReadyNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-974.2 (P1c-5.4b) — possession of an export build : atomic claim (PENDING only), monotone fencing token, lease
 * renewed by cooperative checkpoints (never revived once expired), the attempt's own deadline, fenced publication in
 * ONE transaction with the TenantStorage adoption, notification after commit by the winning transition only,
 * failed() without token never touching a RUNNING build, reconciliation of abandoned builds — and real MySQL races
 * between independent processes.
 */
class Adr974LeaseFencingTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = 'adr974_race';

    private Company $company;

    private User $owner;

    private CompanyDataExportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        Storage::fake('local');
        Notification::fake();
        $this->company = Company::create(['name' => 'Bail 974', 'slug' => 'bail-974', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->service = app(CompanyDataExportService::class);
    }

    private function pending(?string $token = 'tok'): CompanyDataExport
    {
        return CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING,
            'disk' => 'local', 'dispatch_token' => $token]);
    }

    /** a builder that writes its attempt's archive, lets the test act DURING the build, and returns a complete result */
    private function fakeBuilder(?\Closure $during = null): void
    {
        $this->app->bind(CompanyDataExportBuilder::class, fn ($app, $params) => new class($params['company'], $during) extends CompanyDataExportBuilder
        {
            public function __construct(Company $company, private readonly ?\Closure $during)
            {
                parent::__construct($company);
            }

            public function build(CompanyDataExport $export, ?ExtractLease $lease = null): array
            {
                $path = 'company-exports/'.$export->company_id.'/'.$export->id.'/a'.($lease?->attempt ?? 0).'-'.substr(hash('sha256', (string) $lease?->owner), 0, 16).'.zip';
                Storage::disk($export->disk)->put($path, str_repeat('z', 1000));
                if ($this->during) {
                    ($this->during)($export, $lease);
                }

                return ['path' => $path, 'size' => 1000, 'guarded' => [],
                    'manifest' => ['outcome' => 'complete', 'missing' => [], 'files' => [], 'errors' => []]];
            }
        });
    }

    /** ADR-974.5 — never a « ready » notice for a stale / failed attempt ; a definitive failure is told exactly once */
    private function onlyTheFailureNotice(int $failures): void
    {
        Notification::assertSentTimes(CompanyDataExportReadyNotification::class, 0);
        Notification::assertSentTimes(\App\Notifications\DataExport\CompanyDataExportFailedNotification::class, $failures);
        Notification::assertCount($failures);
    }

    private function exportFiles(CompanyDataExport $e): array
    {
        return Storage::disk('local')->allFiles('company-exports/'.$e->company_id.'/'.$e->id);
    }

    private function usage(): int
    {
        return (int) DB::table('company_storage_usage')->where('company_id', $this->company->id)->value('temporary_bytes');
    }

    private function lease(CompanyDataExport $e, int $lease = 600, int $renew = 30, int $deadline = 1740): ExtractLease
    {
        $fresh = $e->fresh();

        return new ExtractLease($e->id, (int) $fresh->attempt, (string) $fresh->lease_owner, $lease, $renew, $deadline);
    }

    // ── claim ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_claim_is_atomic_from_pending_only_and_bound_to_its_delivery(): void
    {
        $e = $this->pending('tok-a');
        $this->assertNull($this->service->claim($e, 'tok-other'), 'a delivery dispatched for another request cannot claim');
        $this->assertNull($this->service->claim($e, null), 'a pre-change delivery (no token) cannot claim a tokenised request');
        $lease = $this->service->claim($e, 'tok-a');
        $this->assertNotNull($lease);
        $this->assertSame(1, $lease->attempt);
        $row = $e->fresh();
        $this->assertSame('running', $row->status);
        $this->assertSame($lease->owner, $row->lease_owner);
        $this->assertTrue($row->lease_expires_at->isFuture());
        $this->assertNull($this->service->claim($e, 'tok-a'), 'a duplicate delivery claims nothing : not PENDING any more');
        $this->assertSame(1, $e->fresh()->attempt, 'the token is never bumped by a refused claim');

        $legacy = $this->pending(null);
        $this->assertNotNull($this->service->claim($legacy, null), 'a historical request is claimed by a historical delivery');

        // an expired RUNNING is never taken over
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subMinute()]);
        $this->assertNull($this->service->claim($e, 'tok-a'));
    }

    // ── heartbeat ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_checkpoints_are_cheap_between_renewals_and_renew_on_the_exact_attempt(): void
    {
        $e = $this->pending();
        $lease = $this->service->claim($e, 'tok');
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        for ($i = 0; $i < 20000; $i++) {
            $lease->checkpoint();
        }
        $this->assertSame(0, $queries, '20 000 checkpoints within the renewal interval : no SQL');
        $this->assertSame(0, $lease->renewals);

        $eager = $this->lease($e, 600, 0);
        $before = $e->fresh()->lease_expires_at;
        $this->travel(5)->seconds();
        $eager->checkpoint();
        $this->assertSame(1, $eager->renewals);
        $this->assertTrue($e->fresh()->lease_expires_at->gt($before), 'the lease is extended');
        $this->assertNotNull($e->fresh()->last_heartbeat_at);
    }

    public function test_an_expired_lease_is_never_revived_and_a_stale_attempt_cannot_renew(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $lease = $this->lease($e, 600, 0);
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);
        try {
            $lease->checkpoint();
            $this->fail('an expired lease must not be renewed');
        } catch (LeaseLost) {
        }
        $this->assertTrue($e->fresh()->lease_expires_at->isPast(), 'not revived');

        // reconciled meanwhile : the old attempt's heartbeat is refused
        $this->assertSame(1, $this->service->reconcileAbandoned());
        $this->expectException(LeaseLost::class);
        $lease->renew();
    }

    public function test_an_older_attempt_cannot_renew_the_lease_of_a_newer_one(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $old = $this->lease($e, 600, 0);
        CompanyDataExport::whereKey($e->id)->update(['attempt' => 2, 'lease_owner' => 'newer-attempt']); // a newer possession (P1c-5.6)
        $expires = $e->fresh()->lease_expires_at;
        $this->travel(5)->seconds();
        try {
            $old->checkpoint();
            $this->fail('stale heartbeat accepted');
        } catch (LeaseLost) {
        }
        $this->assertEquals($expires, $e->fresh()->lease_expires_at);
        $this->assertSame('newer-attempt', $e->fresh()->lease_owner);
    }

    public function test_the_fencing_token_alone_refuses_a_renewal(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $old = $this->lease($e, 600, 0);
        CompanyDataExport::whereKey($e->id)->update(['attempt' => 2]); // same identity string, newer token
        $this->expectException(LeaseLost::class);
        $old->renew();
    }

    public function test_a_lease_not_confirmed_for_its_whole_duration_stops_locally_and_the_deadline_is_its_own(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $this->expectException(LeaseLost::class);
        $this->lease($e, 0, 30)->checkpoint();
    }

    public function test_the_deadline_declares_the_attempts_own_failure_and_removes_only_its_file(): void
    {
        config(['company_lifecycle.export.deadline_seconds' => 0]);
        $e = $this->pending();
        $other = 'company-exports/'.$this->company->id.'/'.$e->id.'/a9-otherattempt000.zip';
        Storage::disk('local')->put($other, 'another attempt'); // never this attempt's to remove
        $this->service->build($e);
        $row = $e->fresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame('deadline', $row->error);
        $this->assertSame([$other], $this->exportFiles($e), 'only its own archive removed');
        $this->assertSame(0, StoredFile::count());
        $this->onlyTheFailureNotice(1); // ADR-974.5 : a definitive failure is told once
    }

    public function test_a_lost_lease_during_a_real_build_publishes_nothing_and_keeps_other_files(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $lease = $this->lease($e, 600, 0);
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);
        $other = 'company-exports/'.$this->company->id.'/'.$e->id.'/a9-otherattempt000.zip';
        Storage::disk('local')->put($other, 'another attempt');
        $this->travel(1)->seconds();
        try {
            (new CompanyDataExportBuilder($this->company))->build($e->fresh(), $lease);
            $this->fail('the build must stop');
        } catch (LeaseLost) {
        }
        $this->assertSame([$other], $this->exportFiles($e));
    }

    public function test_the_sink_checks_possession_within_a_long_dataset(): void
    {
        $zip = new \ZipArchive;
        $file = tempnam(sys_get_temp_dir(), 'z974');
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $sink = new ExtractSink($zip);
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        $sink->lease = $this->lease($e, 600, 0); // renews at every checkpoint : counts them
        $sink->csv('big.csv', 'audit', ['a'], (function () {
            for ($i = 0; $i < 5000; $i++) {
                yield ['a' => $i];
            }
        })());
        $this->assertSame(5, $sink->lease->renewals, 'one cooperative check every 1 000 rows inside the dataset');
        $zip->close();
        @unlink($file);
    }

    // ── publication ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_publication_adopts_counts_and_notifies_once_and_a_duplicate_delivery_does_nothing(): void
    {
        $this->fakeBuilder();
        $e = $this->pending();
        $this->service->build($e, 'tok', true);
        $this->assertSame('ready', $e->fresh()->status);
        $this->assertNull($e->fresh()->lease_expires_at);
        $this->assertSame(1, StoredFile::where('path', $e->fresh()->path)->count());
        $this->assertSame(1000, $this->usage());
        Notification::assertSentToTimes($this->owner, CompanyDataExportReadyNotification::class, 1);

        $this->service->build($e->fresh(), 'tok', true); // duplicated delivery
        (new BuildCompanyDataExportJob($e->id, 'tok'))->handle($this->service);
        $this->assertSame(1, StoredFile::count());
        $this->assertSame(1000, $this->usage(), 'never counted twice');
        Notification::assertSentToTimes($this->owner, CompanyDataExportReadyNotification::class, 1);
        $this->assertSame(1, CompanyAuditLog::where('action', 'company_export.ready')->count());
    }

    /** @return array<string, array{0: \Closure}> */
    public static function stalePublications(): array
    {
        return [
            'lease expired before the publication' => [fn (CompanyDataExport $e) => CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()])],
            'reconciled meanwhile' => [function (CompanyDataExport $e) {
                CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);
                app(CompanyDataExportService::class)->reconcileAbandoned();
            }],
            'revoked during the build' => [fn (CompanyDataExport $e) => app(CompanyDataExportService::class)->revoke($e->fresh())],
            'a newer attempt holds it' => [fn (CompanyDataExport $e) => CompanyDataExport::whereKey($e->id)->update(['attempt' => 2, 'lease_owner' => 'newer'])],
        ];
    }

    /** @dataProvider stalePublications */
    #[\PHPUnit\Framework\Attributes\DataProvider('stalePublications')]
    public function test_a_stale_attempt_never_publishes_adopts_counts_or_notifies(\Closure $meanwhile): void
    {
        $this->fakeBuilder(fn (CompanyDataExport $e) => $meanwhile($e));
        $e = $this->pending();
        $this->service->build($e, 'tok', true);
        $row = $e->fresh();
        $this->assertNotContains($row->status, ['ready', 'partial']);
        $this->assertNull($row->path);
        $this->assertSame([], $this->exportFiles($e), 'its own unpublished archive removed');
        $this->assertSame(0, StoredFile::count());
        $this->assertSame(0, $this->usage());
        $this->onlyTheFailureNotice($row->status === 'failed' ? 1 : 0); // never « ready » ; a failure told once (ADR-974.5)
        $this->assertSame(0, CompanyAuditLog::where('action', 'company_export.ready')->count());
        if ($row->attempt === 2) {
            $this->assertSame('running', $row->status, 'the newer attempt is untouched');
        }
    }

    public function test_a_failing_stale_attempt_never_fails_a_newer_one(): void
    {
        $this->fakeBuilder(function (CompanyDataExport $e) {
            CompanyDataExport::whereKey($e->id)->update(['attempt' => 2, 'lease_owner' => 'newer']);
            throw new \RuntimeException('boom');
        });
        $e = $this->pending();
        $this->service->build($e, 'tok', true);
        $this->assertSame('running', $e->fresh()->status);
        $this->assertSame(2, $e->fresh()->attempt);
        $this->assertSame(0, CompanyAuditLog::where('action', 'company_export.failed')->count());
    }

    public function test_a_failure_inside_the_publication_rolls_everything_back(): void
    {
        $this->fakeBuilder();
        $this->app->instance(TenantStorage::class, new class extends TenantStorage
        {
            public function adopt(?int $companyId, string $disk, string $path, string $category, \App\Core\Storage\StoragePurpose $purpose, string $source = 'backfill'): ?StoredFile
            {
                $file = parent::adopt($companyId, $disk, $path, $category, $purpose, $source); // registered and counted …

                throw new \RuntimeException('injected after the adoption'); // … then the transaction fails
            }
        });
        $e = $this->pending();
        $this->service->build($e, 'tok', true);
        $row = $e->fresh();
        $this->assertSame('failed', $row->status, 'the attempt declares its own failure');
        $this->assertNull($row->path, 'no final reference');
        $this->assertSame(0, StoredFile::count(), 'no orphan registry row');
        $this->assertSame(0, $this->usage(), 'nothing counted');
        $this->assertSame([], $this->exportFiles($e), 'the unpublished file removed by its owner');
        $this->onlyTheFailureNotice(1);
        $this->assertSame(0, CompanyAuditLog::where('action', 'company_export.ready')->count());
    }

    // ── failed() ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_failed_without_token_only_closes_its_own_never_claimed_request(): void
    {
        $e = $this->pending('tok-a');
        (new BuildCompanyDataExportJob($e->id, 'tok-old'))->failed(null);
        $this->assertSame('pending', $e->fresh()->status, 'a stale / duplicated delivery cannot condemn a request served by another');
        (new BuildCompanyDataExportJob($e->id, null))->failed(null);
        $this->assertSame('pending', $e->fresh()->status);

        $this->service->claim($e, 'tok-a');
        (new BuildCompanyDataExportJob($e->id, 'tok-a'))->failed(null);
        $this->assertSame('running', $e->fresh()->status, 'never a RUNNING build');
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);
        (new BuildCompanyDataExportJob($e->id, 'tok-a'))->failed(null);
        $this->assertSame('running', $e->fresh()->status, 'not even once its lease expired : the reconciliation decides');

        $this->fakeBuilder();
        $done = $this->pending('tok-b');
        $this->service->build($done, 'tok-b', true);
        (new BuildCompanyDataExportJob($done->id, 'tok-b'))->failed(null);
        $this->assertSame('ready', $done->fresh()->status, 'never after the publication');

        $lost = $this->pending('tok-c');
        (new BuildCompanyDataExportJob($lost->id, 'tok-c'))->failed(null);
        $this->assertSame('failed', $lost->fresh()->status, 'its own delivery, never claimed : closed');
    }

    public function test_a_redelivery_of_the_same_dispatch_can_only_close_a_request_whose_first_delivery_is_dead(): void
    {
        // the same dispatch delivered twice exists only as a redelivery after retry_after : the first delivery's own worker
        // timeout (+ margin) has killed it before — it can no longer legitimately claim (ADR-973 invariant, checked here)
        $retryAfter = (int) config('queue.connections.database-exports.retry_after');
        $this->assertGreaterThan((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS, $retryAfter);

        $this->fakeBuilder();
        $e = $this->pending('tok');
        (new BuildCompanyDataExportJob($e->id, 'tok'))->failed(null); // the redelivery, failed by Laravel (tries = 1)
        $this->assertSame('failed', $e->fresh()->status);
        // should the first delivery still run (a worker without its timeout) : its late claim is refused — nothing built,
        // published, adopted or notified ; the user requests again
        (new BuildCompanyDataExportJob($e->id, 'tok'))->handle($this->service);
        $this->assertSame('failed', $e->fresh()->status);
        $this->assertSame(0, (int) $e->fresh()->attempt);
        $this->assertSame([], $this->exportFiles($e));
        $this->assertSame(0, StoredFile::count());
        $this->onlyTheFailureNotice(1);
    }

    // ── reconciliation ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_reconciliation_and_historical_rows_without_lease(): void
    {
        $mk = fn (array $a) => tap(CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => 'running', 'disk' => 'local'] + $a), fn ($r) => $r->forceFill(['created_at' => $a['created_at'] ?? now()])->save());
        $oldStarted = $mk(['started_at' => now()->subSeconds(1816)]);
        $youngStarted = $mk(['started_at' => now()->subSeconds(1700)]);
        $oldNoStart = $mk(['created_at' => now()->subHour()]);
        $live = $mk(['attempt' => 1, 'lease_owner' => 'live', 'lease_expires_at' => now()->addMinutes(5), 'started_at' => now()->subHours(3)]);
        $expired = $mk(['attempt' => 1, 'lease_owner' => 'dead', 'lease_expires_at' => now()->subSecond(), 'started_at' => now()->subMinutes(15)]);
        $this->assertSame(3, $this->service->reconcileAbandoned());
        $this->assertSame(['failed', 'running', 'failed', 'running', 'failed'], array_map(fn ($r) => $r->fresh()->status, [$oldStarted, $youngStarted, $oldNoStart, $live, $expired]));
        $this->assertSame(0, $this->service->reconcileAbandoned(), 'idempotent');
        $this->assertSame('abandoned', $expired->fresh()->error);
    }

    public function test_the_reconciliation_transition_is_atomic_on_what_it_observed(): void
    {
        $e = $this->pending();
        $this->service->claim($e, 'tok');
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->subSecond()]);
        // observed expired with token 1 … then renewed by its owner before the UPDATE : no-op
        CompanyDataExport::whereKey($e->id)->update(['lease_expires_at' => now()->addMinutes(5)]);
        $this->assertFalse($this->service->reconcileOne($e->id, 1, false));
        $this->assertSame('running', $e->fresh()->status);
        // observed with token 1 … then a newer attempt holds it (expired or not) : no-op
        CompanyDataExport::whereKey($e->id)->update(['attempt' => 2, 'lease_owner' => 'newer', 'lease_expires_at' => now()->subSecond()]);
        $this->assertFalse($this->service->reconcileOne($e->id, 1, false));
        $this->assertSame('running', $e->fresh()->status);
        $this->assertTrue($this->service->reconcileOne($e->id, 2, false));
        $this->assertSame('failed', $e->fresh()->status);
        $this->assertFalse($this->service->reconcileOne($e->id, 2, false), 'once');
    }

    public function test_an_abandoned_build_no_longer_blocks_a_new_request(): void
    {
        \Illuminate\Support\Facades\Bus::fake([BuildCompanyDataExportJob::class]);
        $dead = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => 'running', 'disk' => 'local',
            'attempt' => 1, 'lease_owner' => 'dead', 'lease_expires_at' => now()->subSecond(), 'started_at' => now()->subMinutes(12)]);
        $dead->forceFill(['created_at' => now()->subMinutes(12)])->save();
        $new = $this->service->request($this->company, $this->owner);
        $this->assertSame('failed', $dead->fresh()->status);
        $this->assertSame('pending', $new->status);
        $this->assertNotNull($new->fresh()->dispatch_token);
        \Illuminate\Support\Facades\Bus::assertDispatched(BuildCompanyDataExportJob::class, fn ($j) => $j->exportId === $new->id && $j->dispatchToken === $new->fresh()->dispatch_token);
    }

    public function test_the_prune_command_reconciles_abandoned_builds(): void
    {
        $dead = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => 'running', 'disk' => 'local',
            'attempt' => 1, 'lease_owner' => 'dead', 'lease_expires_at' => now()->subSecond(), 'started_at' => now()->subMinutes(12)]);
        $this->artisan('company-exports:prune')->expectsOutputToContain('Abandoned builds reconciled: 1')->assertSuccessful();
        $this->assertSame('failed', $dead->fresh()->status);
    }

    // ── the real worker : tries = 1 ─────────────────────────────────────────────────────────────────────────────────

    public function test_with_tries_1_a_reclaimed_delivery_is_never_handled_again_only_failed(): void
    {
        config(['queue.connections.database-exports.retry_after' => 2100]);
        $claimed = $this->pending('tok-r');
        $lease = $this->service->claim($claimed, 'tok-r'); // the first worker claimed it, then died (OOM, machine)
        $never = $this->pending('tok-n'); // a delivery lost before its claim
        foreach ([[$claimed, 'tok-r'], [$never, 'tok-n']] as [$e, $t]) {
            \Illuminate\Support\Facades\Queue::connection('database-exports')->push(new BuildCompanyDataExportJob($e->id, $t), '', 'exports');
        }
        $this->assertSame(2, DB::table('jobs')->where('queue', 'exports')->count());
        // both were reserved by the dead worker, long ago : attempts 1, reservation older than retry_after
        DB::table('jobs')->where('queue', 'exports')->update(['attempts' => 1, 'reserved_at' => now()->subSeconds(2200)->getTimestamp()]);
        for ($k = 0; $k < 4 && DB::table('jobs')->where('queue', 'exports')->exists(); $k++) {
            Artisan::call('queue:work', ['connection' => 'database-exports', '--queue' => 'exports', '--once' => true, '--sleep' => 0, '--tries' => 1]);
        }

        $this->assertSame(0, DB::table('jobs')->where('queue', 'exports')->count());
        $this->assertSame(2, DB::table('failed_jobs')->count(), 'Laravel failed both deliveries');
        $this->assertSame('running', $claimed->fresh()->status, 'handle() never ran again ; failed() never touches a RUNNING build');
        $this->assertSame(1, $claimed->fresh()->attempt);
        $this->assertSame($lease->owner, $claimed->fresh()->lease_owner);
        $this->assertSame('failed', $never->fresh()->status, 'the never-claimed request is closed by its own delivery');
        // the abandoned claimed build becomes FAILED once its lease has expired — never taken over
        $this->travel(601)->seconds();
        $this->assertSame(1, $this->service->reconcileAbandoned());
        $this->assertSame('failed', $claimed->fresh()->status);
    }

    // ── real MySQL races between independent processes ─────────────────────────────────────────────────────────────

    /** @param \Closure(int $i, int $id): string $who */
    private function race(int $n, int $id, \Closure $who): array
    {
        $default = DB::getDefaultConnection();
        $dir = sys_get_temp_dir().'/adr974-race-'.Str::random(6);
        mkdir($dir);
        try {
            $startAt = microtime(true) + 1.0;
            DB::disconnect(self::CONN);
            $pids = [];
            for ($i = 0; $i < $n; $i++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::purge(self::CONN);
                    DB::setDefaultConnection(self::CONN);
                    usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                    try {
                        $r = $who($i, $id);
                    } catch (\Throwable $e) {
                        $r = 'error: '.class_basename($e).' '.Str::limit($e->getMessage(), 200);
                    }
                    file_put_contents("$dir/$i", $r);
                    posix_kill(getmypid(), SIGKILL); // never run the parent's shutdown handlers
                }
                $pids[] = $pid;
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[$i] = @file_get_contents("$dir/$i");
            }

            return $out;
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
            DB::purge(self::CONN);
            DB::setDefaultConnection($default);
        }
    }

    private function raceFixture(array $attrs): int
    {
        return DB::connection(self::CONN)->table('company_data_exports')->insertGetId(['company_id' => $this->raceCompany, 'requested_by_user_id' => null,
            'disk' => 'local', 'created_at' => now(), 'updated_at' => now()] + $attrs);
    }

    private ?int $raceCompany = null;

    public function test_real_mysql_races_claim_renewal_reconciliation_and_publication(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('real races need MySQL and pcntl (sqlite : one writer at a time by construction)');
        }
        config(['database.connections.'.self::CONN => config('database.connections.'.DB::getDefaultConnection())]);
        $tag = Str::lower(Str::random(6));
        $this->raceCompany = DB::connection(self::CONN)->table('companies')->insertGetId(['name' => 'Race 974 '.$tag, 'slug' => 'race-974-'.$tag, 'status' => 'active',
            'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'created_at' => now(), 'updated_at' => now()]);
        try {
            // 1. eight deliveries claim the same request at once : exactly one possession, attempt 1
            $id = $this->raceFixture(['status' => 'pending', 'dispatch_token' => 'tok']);
            $r = $this->race(8, $id, fn ($i, $id) => app(CompanyDataExportService::class)->claim(CompanyDataExport::findOrFail($id), 'tok')?->owner ?? 'none');
            $this->assertSame([], array_filter($r, fn ($x) => $x === false || str_starts_with($x, 'error')), json_encode($r));
            $owners = array_values(array_filter($r, fn ($x) => $x !== 'none'));
            $this->assertCount(1, $owners, 'exactly one claim wins : '.json_encode($r));
            $row = DB::connection(self::CONN)->table('company_data_exports')->find($id);
            $this->assertSame(1, (int) $row->attempt);
            $this->assertSame($owners[0], $row->lease_owner);

            // 2. at the lease's edge, its owner renews while the reconciliation runs : never both
            for ($k = 0; $k < 3; $k++) {
                $id = $this->raceFixture(['status' => 'running', 'attempt' => 1, 'lease_owner' => 'edge', 'started_at' => now(),
                    'lease_expires_at' => now()->addSecond()]);
                $r = $this->race(2, $id, function ($i, $id) {
                    usleep(1_000_000); // both act right at the expiry
                    if ($i === 0) {
                        try {
                            (new ExtractLease($id, 1, 'edge', 600, 0, 1740))->renew();

                            return 'renewed';
                        } catch (LeaseLost) {
                            return 'lost';
                        }
                    }

                    return 'reconciled:'.app(CompanyDataExportService::class)->reconcileAbandoned();
                });
                $row = DB::connection(self::CONN)->table('company_data_exports')->find($id);
                $renewed = $r[0] === 'renewed';
                $reconciled = $r[1] === 'reconciled:1';
                $this->assertFalse($renewed && $reconciled, 'renewed AND reconciled : '.json_encode($r));
                $this->assertSame($renewed ? 'running' : 'failed', $row->status, json_encode($r));
            }

            // 3. a fenced publication races a revocation : either published (and registered) or revoked (nothing registered)
            Storage::fake('local');
            $id = $this->raceFixture(['status' => 'running', 'attempt' => 1, 'lease_owner' => 'pub', 'started_at' => now(), 'lease_expires_at' => now()->addMinutes(10)]);
            $path = 'company-exports/'.$this->raceCompany.'/'.$id.'/a1-pub.zip';
            Storage::disk('local')->put($path, str_repeat('p', 500));
            $r = $this->race(2, $id, function ($i, $id) use ($path) {
                if ($i === 1) {
                    return 'revoked:'.DB::table('company_data_exports')->where('id', $id)->where('status', 'running')->update(['status' => 'revoked', 'expires_at' => now()]);
                }

                return DB::transaction(function () use ($id, $path) {
                    $ok = DB::table('company_data_exports')->where('id', $id)->where('status', 'running')->where('attempt', 1)->where('lease_owner', 'pub')
                        ->where('lease_expires_at', '>', now())->update(['status' => 'ready', 'path' => $path]);
                    if ($ok !== 1) {
                        return 'refused';
                    }
                    app(TenantStorage::class)->adopt($this->raceCompany, 'local', $path, 'exports', \App\Core\Storage\StoragePurpose::Temporary, 'system');

                    return 'published';
                });
            });
            $row = DB::connection(self::CONN)->table('company_data_exports')->find($id);
            $registered = DB::connection(self::CONN)->table('stored_files')->where('path', $path)->count();
            $this->assertContains($row->status, ['ready', 'revoked'], json_encode($r));
            $this->assertSame($row->status === 'ready' ? 1 : 0, $registered, 'registered only when published : '.json_encode($r));
            $this->assertNotSame(['published', 'revoked:1'], [$r[0], $r[1]], 'never both');
        } finally {
            $db = DB::connection(self::CONN);
            $ids = $db->table('company_data_exports')->where('company_id', $this->raceCompany)->pluck('id');
            $db->table('stored_files')->where('company_id', $this->raceCompany)->delete();
            $db->table('company_storage_usage')->where('company_id', $this->raceCompany)->delete();
            $db->table('company_data_exports')->whereIn('id', $ids)->delete();
            $db->table('company_audit_logs')->where('company_id', $this->raceCompany)->delete();
            $db->table('companies')->where('id', $this->raceCompany)->delete();
        }
    }
}
