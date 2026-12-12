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
    protected $signature = 'queue:topology {--json : machine-readable output}';

    protected $description = 'Show the effective queue topology (profiles, retry_after, workers) and check ADR-973 invariant';

    public function handle(): int
    {
        $root = base_path();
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

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info("Default connection : {$report['default_connection']} (config cached : ".($report['config_cached'] ? 'yes' : 'no').')');
            $this->table(['Profile', 'Driver', 'retry_after', 'Queues'], collect($profiles)->map(fn ($v, $k) => [$k, $v['driver'] ?? '—', $v['retry_after'] ?? '—', implode(', ', $v['queues'])])->values()->all());
            $this->table(['Worker', 'Connection', 'Queues', '--timeout'], collect($report['workers'])->map(fn ($w) => [$w['source'], $w['connection'], implode(', ', $w['queues']), $w['timeout']])->all());
            $report['violations'] === [] ? $this->info('Invariant ADR-973 : OK') : collect($report['violations'])->each(fn ($v) => $this->error($v));
        }

        return $report['violations'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
