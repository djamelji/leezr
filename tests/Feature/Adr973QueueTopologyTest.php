<?php

namespace Tests\Feature;

use App\Core\Automation\Jobs\RunScheduledTaskJob;
use App\Core\Queue\QueueTopology;
use App\Core\Queue\QueueTopologyInspector;
use App\Jobs\Billing\ReconcileCompanyJob;
use App\Jobs\Documents\ProcessDocumentAiJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * ADR-973 — no asynchronous job can outlive its reservation (double execution / false failure), for every job, worker and
 * connection of the repository, present and future. Counter-proofs show each rule really bites.
 */
class Adr973QueueTopologyTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function test_the_repository_topology_is_sound(): void
    {
        $this->assertSame([], QueueTopologyInspector::inspectRepository($this->root()));
    }

    public function test_the_inspector_sees_every_job_and_every_worker(): void
    {
        $jobs = collect(QueueTopologyInspector::jobs($this->root()))->keyBy('class');
        $this->assertSame(['ai', 120], [$jobs[ProcessDocumentAiJob::class]['queue'], $jobs[ProcessDocumentAiJob::class]['timeout']]);
        $this->assertSame('long', $jobs[RunScheduledTaskJob::class]['queue']);
        $this->assertSame(300, $jobs[RunScheduledTaskJob::class]['timeout']);
        $this->assertSame('billing-slow', $jobs[ReconcileCompanyJob::class]['queue']);
        $this->assertGreaterThan(30, $jobs->count(), 'jobs AND queued notifications are inspected');

        $workers = collect(QueueTopologyInspector::workers($this->root()));
        $byQueue = fn (string $q) => $workers->filter(fn ($w) => in_array($q, $w['queues'], true));
        $this->assertTrue($byQueue('ai')->every(fn ($w) => $w['connection'] === 'database-long' && $w['timeout'] === 300), 'deploy unit AND the DEV runner');
        $this->assertCount(2, $byQueue('ai'));
        $this->assertTrue($byQueue('default')->every(fn ($w) => $w['connection'] === 'database' && $w['timeout'] === 60));
        $this->assertCount(1, $byQueue('billing'), 'the prepared (not wired) billing template is checked too');
    }

    public function test_counter_proof_each_rule_detects_an_invalid_configuration(): void
    {
        $connections = ['database' => ['driver' => 'database', 'table' => 'jobs', 'retry_after' => 90], 'database-long' => ['driver' => 'database', 'table' => 'jobs', 'retry_after' => 420]];
        $topology = ['default' => 'database', 'ai' => 'database-long'];
        $workers = [['source' => 'w1', 'connection' => 'database', 'queues' => ['default'], 'timeout' => 60], ['source' => 'w2', 'connection' => 'database-long', 'queues' => ['ai'], 'timeout' => 300]];
        $ok = [['class' => 'J', 'queue' => 'ai', 'timeout' => 120]];
        $this->assertSame([], QueueTopologyInspector::violations($ok, $workers, $connections, $topology, [], []));

        $cases = [
            'the pre-ADR-973 AI worker (default connection, 120 s)' => [$ok, [$workers[0], ['source' => 'old-ai', 'connection' => 'database', 'queues' => ['ai'], 'timeout' => 120]], $connections, $topology, [], [], 'old-ai'],
            'a job timeout above its connection' => [[['class' => 'Slow', 'queue' => 'default', 'timeout' => 300]], $workers, $connections, $topology, [], [], 'Slow : effective timeout 300'],
            'a job without timeout inherits a too long worker timeout' => [[['class' => 'Inherit', 'queue' => 'default', 'timeout' => null]], [['source' => 'w1', 'connection' => 'database', 'queues' => ['default'], 'timeout' => 80], $workers[1]], $connections, $topology, [], [], 'Inherit : effective timeout 80'],
            'an environment lowering retry_after' => [$ok, $workers, ['database-long' => ['driver' => 'database', 'table' => 'jobs', 'retry_after' => 130]] + $connections, $topology, [], [], 'J : effective timeout 120'],
            'an undeclared queue' => [[['class' => 'New', 'queue' => 'brand-new', 'timeout' => null]], $workers, $connections, $topology, [], [], 'New uses queue « brand-new »'],
            'a declared queue nobody consumes' => [$ok, [$workers[0]], $connections, $topology, [], [], 'queue « ai » has no worker'],
            'a missing profile connection' => [$ok, $workers, ['database' => $connections['database']], $topology, [], [], 'profile connection « database-long » is not configured'],
            'a bare onQueue' => [$ok, $workers, $connections, $topology, [], ['app/X.php:12'], 'bare onQueue() at app/X.php:12'],
        ];
        foreach ($cases as $label => [$jobs, $w, $c, $t, $p, $bare, $expected]) {
            $v = QueueTopologyInspector::violations($jobs, $w, $c, $t, $p, $bare);
            $this->assertNotEmpty(array_filter($v, fn ($x) => str_contains($x, $expected)), "not detected : {$label} — ".json_encode($v));
        }
    }

    public function test_counter_proof_on_the_real_deploy_script_reverted_to_the_old_ai_worker(): void
    {
        $tmp = sys_get_temp_dir().'/adr973-'.bin2hex(random_bytes(4));
        mkdir("$tmp/deploy/templates", 0777, true);
        mkdir("$tmp/scripts", 0777, true);
        $deploy = file_get_contents($this->root().'/deploy/deploy_release.sh');
        file_put_contents("$tmp/deploy/deploy_release.sh", str_replace('queue:work database-long --queue=ai,long --sleep=3 --tries=3 --timeout=300', 'queue:work --queue=ai --sleep=3 --tries=3 --timeout=120', $deploy));
        try {
            $v = QueueTopologyInspector::violations(QueueTopologyInspector::jobs($this->root()), QueueTopologyInspector::workers($tmp), (array) config('queue.connections'), QueueTopology::QUEUES, QueueTopology::PROOF_QUEUES, []);
            $this->assertNotEmpty(array_filter($v, fn ($x) => str_contains($x, 'pops « ai » with « database »')), json_encode($v));
            $this->assertNotEmpty(array_filter($v, fn ($x) => str_contains($x, ProcessDocumentAiJob::class.' : effective timeout 120 s')), 'the AI double execution itself is reported');
            $this->assertNotEmpty(array_filter($v, fn ($x) => str_contains($x, 'queue « long » has no worker')));
        } finally {
            @unlink("$tmp/deploy/deploy_release.sh");
            @rmdir("$tmp/deploy/templates");
            @rmdir("$tmp/deploy");
            @rmdir("$tmp/scripts");
            @rmdir($tmp);
        }
    }

    public function test_rollback_to_a_release_without_the_topology_restores_the_legacy_units_without_purging(): void
    {
        $tmp = sys_get_temp_dir().'/adr973-rb-'.bin2hex(random_bytes(4));
        mkdir("$tmp/old/config", 0777, true);
        mkdir("$tmp/new/config", 0777, true);
        mkdir("$tmp/units", 0777, true);
        copy($this->root().'/config/queue.php', "$tmp/new/config/queue.php");
        file_put_contents("$tmp/old/config/queue.php", "<?php return ['connections' => ['database' => ['retry_after' => 90]]];");
        // the units exactly as deploy_release.sh writes them now
        $deploy = file_get_contents($this->root().'/deploy/deploy_release.sh');
        preg_match('/^ExecStart=.*--queue=ai,long.*$/m', $deploy, $ai);
        file_put_contents("$tmp/units/leezr-queue-ai-web3.service", "[Service]\n{$ai[0]}\n");
        file_put_contents("$tmp/units/leezr-queue-exports-web3.service", "[Service]\nExecStart=x\n");
        $run = function (string $release) use ($tmp): array {
            exec('bash '.escapeshellarg($this->root().'/deploy/queue-units-compat.sh').' '.escapeshellarg("$tmp/$release").' '.escapeshellarg("$tmp/units").' web3 2>&1', $out, $code);

            return [$code, $out];
        };
        try {
            $this->assertSame([0, ['topology-ok']], $run('new'), 'rolling back to a release WITH the topology changes nothing');
            $this->assertStringContainsString('database-long --queue=ai,long', file_get_contents("$tmp/units/leezr-queue-ai-web3.service"));

            [$code, $out] = $run('old');
            $this->assertSame(0, $code);
            $this->assertSame(['rewritten leezr-queue-ai-web3.service', 'stop-and-disable leezr-queue-exports-web3', 'topology-legacy'], $out);
            $unit = file_get_contents("$tmp/units/leezr-queue-ai-web3.service");
            // the pre-ADR-973 line, verbatim (deploy_release.sh before ADR-973, e.g. commit 6bb42e92)
            $old = 'ExecStart=$PHP_BIN $CURRENT_LINK/artisan queue:work --queue=ai --sleep=3 --tries=3 --timeout=120 --max-jobs=100 --max-time=3600';
            $this->assertSame("[Service]\n{$old}\n", $unit, 'the AI unit is byte-identical to the pre-ADR-973 one');
            $this->assertFileExists("$tmp/units/leezr-queue-exports-web3.service", 'the caller stops / disables it ; nothing is deleted');
        } finally {
            exec('rm -rf '.escapeshellarg($tmp));
        }
    }

    public function test_a_manual_run_honours_the_scheduler_overlap_mutex_both_ways(): void
    {
        $event = RunScheduledTaskJob::scheduledEvent('billing:expire-trials');
        $this->assertNotNull($event, 'the manual run finds the scheduled event of its command');
        $this->assertTrue($event->withoutOverlapping);
        $newRun = fn () => \App\Core\Automation\ScheduledTaskRun::create(['task' => 'billing:expire-trials', 'status' => 'running', 'started_at' => now(), 'environment' => 'testing']);

        // a scheduled run holds the mutex : the manual run refuses, the scheduled run's mutex is untouched
        $this->assertTrue($event->mutex->create($event));
        $run = $newRun();
        (new RunScheduledTaskJob('billing:expire-trials', $run->id))->handle();
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertStringContainsString('scheduled run of this task is in progress', $run->fresh()->error);
        $this->assertTrue($event->mutex->exists($event), 'never released by the refused manual run');
        $event->mutex->forget($event);

        // free : the manual run executes WHILE holding it (the scheduler would skip), then releases it
        $run = $newRun();
        (new RunScheduledTaskJob('billing:expire-trials', $run->id))->handle();
        $this->assertSame('success', $run->fresh()->status, (string) $run->fresh()->error);
        $this->assertFalse($event->mutex->exists($event), 'released after the run');
        $this->assertNull(RunScheduledTaskJob::scheduledEvent('no:such-command'));
    }

    public function test_the_pre_deploy_check_blocks_the_switch_while_a_legacy_job_waits_on_its_old_queue(): void
    {
        $row = fn (string $queue, string $class, ?int $reserved = null, int $delay = 0) => \DB::table('jobs')->insert(['queue' => $queue,
            'payload' => json_encode(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'displayName' => $class, 'data' => ['command' => 'x']]), 'attempts' => 0,
            'reserved_at' => $reserved, 'available_at' => now()->timestamp + $delay, 'created_at' => now()->timestamp]);

        $this->artisan('queue:topology', ['--pre-deploy' => true])->assertSuccessful();
        $row('ai', ProcessDocumentAiJob::class);           // already on its queue : fine
        $row('exports', \App\Modules\Core\DataExport\Jobs\BuildCompanyDataExportJob::class, null, 600); // delayed, right queue
        $this->artisan('queue:topology', ['--pre-deploy' => true])->assertSuccessful();

        // the previous release dispatched an export and a manual task on `default` ; one is even running
        $row('default', \App\Modules\Core\DataExport\Jobs\BuildCompanyDataExportJob::class, now()->timestamp);
        $row('default', RunScheduledTaskJob::class);
        $row('legacy-queue', ProcessDocumentAiJob::class);
        $this->artisan('queue:topology', ['--pre-deploy' => true])
            ->expectsOutputToContain('BuildCompanyDataExportJob still on « default » (now routed to « exports »)')
            ->expectsOutputToContain('RunScheduledTaskJob still on « default » (now routed to « long »)')
            ->expectsOutputToContain('on undeclared queue « legacy-queue »')
            ->assertFailed();
        $this->assertSame(5, \DB::table('jobs')->count(), 'read only : nothing purged');

        // rollback report : counts, never a failure
        $this->artisan('queue:topology', ['--pending' => 'exports,long'])
            ->expectsOutputToContain('queue « exports » : 0 pending, 0 reserved, 1 delayed')
            ->assertSuccessful();
    }

    public function test_the_deploy_installs_worker_units_only_after_the_switch_and_gates_it_on_the_pre_deploy_check(): void
    {
        $sh = file_get_contents($this->root().'/deploy/deploy_release.sh');
        $switch = strpos($sh, 'mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"');
        $gate = strpos($sh, 'artisan queue:topology --pre-deploy');
        $install = strpos($sh, 'sudo cp "/tmp/${unit}.service" "/etc/systemd/system/${unit}.service"');
        $this->assertNotFalse($switch);
        $this->assertTrue($gate !== false && $gate < $switch, 'the pre-deploy check runs before the switch');
        $this->assertTrue($install !== false && $install > $switch, 'units installed after the switch');
        $this->assertSame(0, preg_match_all('#sudo cp /tmp/\$\{QUEUE#', substr($sh, 0, $switch)), 'no worker unit installed before the switch (a new command against the old release)');
        $this->assertLessThan(strpos($sh, 'restart --no-block "$QUEUE_SERVICE"'), $install, 'installed before the workers restart');
        $rb = file_get_contents($this->root().'/deploy/rollback.sh');
        $this->assertLessThan(strpos($rb, 'ln -sfn'), strpos($rb, 'TOOLING_DIR="$(cd "$(dirname "$0")" && pwd -P)"'), 'rollback resolves its tooling before moving current');
    }

    public function test_every_declared_queue_is_supervised(): void
    {
        $declared = array_values(array_diff(array_keys(QueueTopology::QUEUES), QueueTopology::PROOF_QUEUES));
        $this->assertEqualsCanonicalizing($declared, \App\Core\Automation\ScheduledTaskRegistry::QUEUES, 'a queue no supervision counts would look healthy while it piles up');
        $stats = \App\Core\Automation\ScheduledTaskRegistry::queueStats();
        foreach ($declared as $q) {
            $this->assertArrayHasKey('queue_'.str_replace('-', '_', $q).'_failed_24h', $stats);
        }
    }

    public function test_routing_dispatches_on_the_profile_connection_only_under_the_database_driver(): void
    {
        config(['queue.default' => 'database']);
        $this->assertSame('database-long', QueueTopology::connectionFor('ai'));
        $this->assertSame('database', QueueTopology::connectionFor('default'));
        $job = new ProcessDocumentAiJob(\App\Core\Documents\MemberDocument::class, 1, 1);
        $this->assertSame(['ai', 'database-long'], [$job->queue, $job->connection]);
        $this->assertSame(['long', 'database-long'], [(new RunScheduledTaskJob('x', 1))->queue, (new RunScheduledTaskJob('x', 1))->connection]);

        config(['queue.default' => 'sync']);
        $this->assertNull(QueueTopology::connectionFor('ai'), 'tests and any non-database default keep their own connection');
        $this->assertNull((new ProcessDocumentAiJob(\App\Core\Documents\MemberDocument::class, 1, 1))->connection);

        $this->expectException(\InvalidArgumentException::class);
        QueueTopology::connectionFor('undeclared');
    }

    public function test_a_real_database_dispatch_lands_on_the_ai_queue_with_the_long_profile(): void
    {
        config(['queue.default' => 'database']);
        ProcessDocumentAiJob::dispatch(\App\Core\Documents\MemberDocument::class, 987654, 1);
        $row = \DB::table('jobs')->where('queue', 'ai')->sole();
        $this->assertSame('database-long', unserialize(json_decode($row->payload, true)['data']['command'])->connection);
    }

    public function test_a_concurrent_duplicate_ai_delivery_is_skipped_without_any_analysis(): void
    {
        Log::spy();
        $lock = Cache::lock(ProcessDocumentAiJob::lockKey(\App\Core\Documents\MemberDocument::class, 4242), 60);
        $this->assertTrue($lock->get(), 'a first delivery is running');
        try {
            $service = $this->mock(\App\Modules\Core\Documents\Services\DocumentAiAnalysisService::class);
            $service->shouldNotReceive('analyze', 'analyzePdf', 'analyzeImage');
            (new ProcessDocumentAiJob(\App\Core\Documents\MemberDocument::class, 4242, 1))->handle($service);
            Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'duplicate delivery skipped'))->once();
        } finally {
            $lock->release();
        }
        $this->assertTrue(Cache::lock(ProcessDocumentAiJob::lockKey(\App\Core\Documents\MemberDocument::class, 4242), 1)->get(), 'the skipped duplicate never holds nor steals the lock');
    }

    public function test_the_same_ai_job_redelivered_after_success_is_recognised_while_a_new_analysis_still_runs(): void
    {
        config(['queue.default' => 'database']);
        Log::spy();
        $replayed = fn () => Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'replayed delivery skipped'));
        $work = fn () => $this->artisan('queue:work', ['connection' => 'database-long', '--queue' => 'ai', '--once' => true, '--sleep' => 0])->assertSuccessful();

        ProcessDocumentAiJob::dispatch(\App\Core\Documents\MemberDocument::class, 999999, 1); // missing document : completes at once
        $payload = \DB::table('jobs')->where('queue', 'ai')->sole()->payload;
        $work();
        $this->assertSame(0, \DB::table('jobs')->count(), 'done and deleted');
        $uuid = json_decode($payload, true)['uuid'];
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(ProcessDocumentAiJob::doneKey($uuid)));

        // the worker stopped after the result, before the delete : the queue hands the SAME job again
        \DB::table('jobs')->insert(['queue' => 'ai', 'payload' => $payload, 'attempts' => 1, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        $work();
        $replayed()->once();

        // a voluntary re-analysis is a new operation : it runs (not « replayed »)
        ProcessDocumentAiJob::dispatch(\App\Core\Documents\MemberDocument::class, 999999, 1);
        $work();
        $replayed()->once();
        $this->assertSame(0, \DB::table('jobs')->count());
    }

    public function test_a_run_that_did_not_complete_leaves_no_done_mark_so_its_retry_runs(): void
    {
        config(['queue.default' => 'database']);
        ProcessDocumentAiJob::dispatch(\App\Core\Documents\MemberDocument::class, 1, 1);
        $uuid = json_decode(\DB::table('jobs')->sole()->payload, true)['uuid'];
        \Illuminate\Support\Facades\Schema::rename('member_documents', 'member_documents_away'); // the run fails mid-way
        try {
            $this->artisan('queue:work', ['connection' => 'database-long', '--queue' => 'ai', '--once' => true, '--sleep' => 0]);
        } finally {
            \Illuminate\Support\Facades\Schema::rename('member_documents_away', 'member_documents');
        }
        $this->assertNotEmpty($uuid);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has(ProcessDocumentAiJob::doneKey($uuid)), 'no completion recorded : the retry runs');
        $this->assertSame(1, (int) \DB::table('jobs')->where('queue', 'ai')->value('attempts'), 'released for its retry (backoff), not lost');
        $this->assertTrue(Cache::lock(ProcessDocumentAiJob::lockKey(\App\Core\Documents\MemberDocument::class, 1), 1)->get(), 'and the lock was released');
    }

    public function test_the_lock_is_released_after_a_run_even_when_it_throws_so_a_retry_runs(): void
    {
        $service = $this->mock(\App\Modules\Core\Documents\Services\DocumentAiAnalysisService::class);
        (new ProcessDocumentAiJob(\App\Core\Documents\MemberDocument::class, 999999, 1))->handle($service); // missing document : returns
        $this->assertTrue(Cache::lock(ProcessDocumentAiJob::lockKey(\App\Core\Documents\MemberDocument::class, 999999), 1)->get());
    }
}
