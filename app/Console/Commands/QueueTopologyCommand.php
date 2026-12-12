<?php

namespace App\Console\Commands;

use App\Core\Queue\QueueTopology;
use App\Core\Queue\QueueTopologyInspector;
use Illuminate\Console\Command;

/**
 * ADR-973 — read-only diagnostic of the EFFECTIVE queue topology of this environment : the loaded configuration (cached
 * config included, so a server's env values are the ones shown), each profile's retry_after, each declared queue's
 * connection, the workers declared by the release, and the invariant's violations. Exit 1 when the topology is unsound.
 * It cannot see a worker started by hand or a systemd unit edited on the server : `systemctl cat leezr-queue-*` stays the
 * check for those (deployment file, §10).
 */
class QueueTopologyCommand extends Command
{
    protected $signature = 'queue:topology {--json : machine-readable output}
        {--pre-deploy : also read the jobs table ; fail on a job left on a queue its class is no longer routed to, or on an undeclared queue}
        {--pending= : comma-separated queues : only report their pending / reserved / delayed jobs (rollback), never fails}';

    protected $description = 'Show the effective queue topology (profiles, retry_after, workers) and check ADR-973 invariant';

    public function handle(): int
    {
        $root = base_path();
        if ($pending = $this->option('pending')) {
            $queues = array_filter(explode(',', (string) $pending));
            foreach (self::jobsByQueue() as $q => $c) {
                if (in_array($q, $queues, true) && array_sum($c) > 0) {
                    $this->warn("queue « {$q} » : {$c['pending']} pending, {$c['reserved']} reserved, {$c['delayed']} delayed — kept, never purged");
                }
            }

            return self::SUCCESS;
        }
        $connections = (array) config('queue.connections');
        $profiles = [];
        foreach (array_unique(array_values(QueueTopology::QUEUES)) as $p) {
            $profiles[$p] = ['retry_after' => $connections[$p]['retry_after'] ?? null, 'driver' => $connections[$p]['driver'] ?? null, 'queues' => array_keys(QueueTopology::QUEUES, $p, true)];
        }
        $report = [
            'default_connection' => (string) config('queue.default'),
            'config_cached' => app()->configurationIsCached(),
            'margin_seconds' => QueueTopology::MARGIN_SECONDS,
            'profiles' => $profiles,
            'workers' => QueueTopologyInspector::workers($root),
            'violations' => QueueTopologyInspector::inspectRepository($root),
        ];
        if ($this->option('pre-deploy')) {
            $report['jobs'] = self::jobsByQueue();
            $report['violations'] = array_merge($report['violations'], self::misplacedJobs(QueueTopologyInspector::jobs($root)));
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info("Default connection : {$report['default_connection']} (config cached : ".($report['config_cached'] ? 'yes' : 'no').')');
            $this->table(['Profile', 'Driver', 'retry_after', 'Queues'], collect($profiles)->map(fn ($v, $k) => [$k, $v['driver'] ?? '—', $v['retry_after'] ?? '—', implode(', ', $v['queues'])])->values()->all());
            $this->table(['Worker', 'Connection', 'Queues', '--timeout'], collect($report['workers'])->map(fn ($w) => [$w['source'], $w['connection'], implode(', ', $w['queues']), $w['timeout']])->all());
            if (isset($report['jobs'])) {
                $this->table(['Queue', 'Pending', 'Reserved', 'Delayed'], collect($report['jobs'])->map(fn ($c, $q) => [$q, $c['pending'], $c['reserved'], $c['delayed']])->values()->all());
            }
            $report['violations'] === [] ? $this->info('Invariant ADR-973 : OK') : collect($report['violations'])->each(fn ($v) => $this->error($v));
        }

        return $report['violations'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, array{pending: int, reserved: int, delayed: int}> the jobs table, per queue (database driver only) */
    private static function jobsByQueue(): array
    {
        $table = (string) config('queue.connections.database.table', 'jobs');
        if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            return [];
        }
        $now = now()->timestamp;
        $out = [];
        foreach (\DB::table($table)->selectRaw('queue, sum(case when reserved_at is not null then 1 else 0 end) as n_reserved, sum(case when reserved_at is null and available_at > ? then 1 else 0 end) as n_delayed, count(*) as n_total', [$now])->groupBy('queue')->get() as $r) {
            // aliases prefixed : DELAYED is a reserved word on MySQL (caught by the MySQL suite)
            $out[$r->queue] = ['pending' => (int) $r->n_total - (int) $r->n_reserved - (int) $r->n_delayed, 'reserved' => (int) $r->n_reserved, 'delayed' => (int) $r->n_delayed];
        }

        return $out;
    }

    /**
     * Jobs waiting (or running) on a queue their class is no longer routed to — e.g. an export dispatched on `default` by
     * the previous release — and jobs on a queue the topology does not declare. Read only : drained by their current
     * worker, never purged nor rewritten.
     *
     * @param  array<int, array{class: string, queue: string, timeout: ?int}>  $jobs
     * @return string[]
     */
    private static function misplacedJobs(array $jobs): array
    {
        $table = (string) config('queue.connections.database.table', 'jobs');
        if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            return [];
        }
        $expected = collect($jobs)->pluck('queue', 'class')->all();
        $found = [];
        foreach (\DB::table($table)->select(['id', 'queue', 'payload'])->orderBy('id')->lazyById(500) as $row) {
            $class = json_decode($row->payload, true)['displayName'] ?? null;
            if (! isset(QueueTopology::QUEUES[$row->queue])) {
                $found["undeclared|{$row->queue}|{$class}"] = ($found["undeclared|{$row->queue}|{$class}"] ?? 0) + 1;
            } elseif ($class && isset($expected[$class]) && $expected[$class] !== $row->queue) {
                $found["misplaced|{$row->queue}|{$class}"] = ($found["misplaced|{$row->queue}|{$class}"] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($found as $key => $n) {
            [$kind, $queue, $class] = explode('|', $key);
            $out[] = $kind === 'undeclared'
                ? "{$n} job(s) {$class} on undeclared queue « {$queue} » — drain them before the switch"
                : "{$n} job(s) {$class} still on « {$queue} » (now routed to « {$expected[$class]} ») — let the current worker drain them before the switch";
        }

        return $out;
    }
}
