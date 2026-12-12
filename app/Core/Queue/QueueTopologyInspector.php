<?php

namespace App\Core\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * ADR-973 — structural proof that no asynchronous job can outlive its reservation.
 *
 * It reads what really decides the reservation, not only the jobs' `$timeout` :
 *  - every ShouldQueue class of app/ (jobs, notifications, listeners) : its queue (routeTo literal, `$queue` property or
 *    `default`), its own `$timeout` (inherited values included, via reflection) ;
 *  - every deployed or prepared worker (`queue:work` lines of deploy/, deploy/templates/, scripts/dev-leezr.js) : the
 *    connection it pops with, its queues, its `--timeout` (Laravel's default 60 when absent) ;
 *  - the connections' `retry_after` (config, i.e. the environment's effective value when run there).
 *
 * Rule : for every (job, worker consuming its queue) : (job timeout ?? worker timeout) + MARGIN < retry_after of the
 * worker's connection ; every worker pops a queue with the connection QueueTopology declares ; every queue a job uses is
 * declared and consumed by a worker (proof queues excepted) ; queues are only chosen through RoutesQueue::routeTo (or a
 * dispatch-site onQueue paired with QueueTopology::connectionFor on the same line).
 *
 * Limits (documented in ADR-973) : static reading. A queue chosen from a variable at dispatch time, a worker started
 * outside these files, or an env value overriding retry_after on a server is outside what it can see — the topology
 * declaration, the routing trait and the refusal of bare onQueue() keep those cases from appearing silently.
 */
final class QueueTopologyInspector
{
    /** The connection `queue:work` uses when none is given, on DEV and PROD (QUEUE_CONNECTION=database, ADR-429/430). */
    public const DEPLOYED_DEFAULT_CONNECTION = 'database';

    public const LARAVEL_DEFAULT_WORKER_TIMEOUT = 60;

    /** Files declaring workers, relative to the repository root. */
    public const WORKER_SOURCES = ['deploy/deploy_release.sh', 'deploy/templates', 'scripts/dev-leezr.js'];

    /**
     * @param  array<int, array{class: string, queue: string, timeout: ?int}>  $jobs
     * @param  array<int, array{source: string, connection: string, queues: string[], timeout: int}>  $workers
     * @param  array<string, array<string, mixed>>  $connections  config('queue.connections')
     * @param  array<string, string>  $topology  queue => connection
     * @param  string[]  $proofQueues
     * @param  string[]  $bareOnQueue  "file:line" of onQueue() calls not routed through the topology
     * @return string[] violations, empty when the topology is sound
     */
    public static function violations(array $jobs, array $workers, array $connections, array $topology, array $proofQueues, array $bareOnQueue, int $margin = QueueTopology::MARGIN_SECONDS): array
    {
        $out = [];
        $retryAfter = fn (string $c): ?int => isset($connections[$c]['retry_after']) ? (int) $connections[$c]['retry_after'] : null;

        foreach (array_unique(array_values($topology)) as $profile) {
            $conf = $connections[$profile] ?? null;
            if (! $conf) {
                $out[] = "profile connection « {$profile} » is not configured";
            } elseif (($conf['driver'] ?? null) !== 'database' || ($conf['table'] ?? 'jobs') !== ($connections[self::DEPLOYED_DEFAULT_CONNECTION]['table'] ?? 'jobs')) {
                $out[] = "profile connection « {$profile} » must be a database connection on the shared jobs table";
            }
        }

        $consumers = [];
        foreach ($workers as $w) {
            $ra = $retryAfter($w['connection']);
            if ($ra === null) {
                $out[] = "worker {$w['source']} pops with « {$w['connection']} », a connection without retry_after";

                continue;
            }
            if ($ra <= $w['timeout'] + $margin) {
                $out[] = "worker {$w['source']} : --timeout {$w['timeout']} + {$margin} s ≥ retry_after {$ra} of « {$w['connection']} »";
            }
            foreach ($w['queues'] as $q) {
                if (! isset($topology[$q])) {
                    $out[] = "worker {$w['source']} pops queue « {$q} », not declared in QueueTopology";
                } elseif ($topology[$q] !== $w['connection']) {
                    $out[] = "worker {$w['source']} pops « {$q} » with « {$w['connection']} », QueueTopology declares « {$topology[$q]} »";
                }
                $consumers[$q][] = $w;
            }
        }

        foreach ($jobs as $j) {
            $q = $j['queue'];
            if (! isset($topology[$q])) {
                $out[] = "{$j['class']} uses queue « {$q} », not declared in QueueTopology";

                continue;
            }
            foreach ($consumers[$q] ?? [] as $w) {
                $ra = $retryAfter($w['connection']);
                $effective = $j['timeout'] ?? $w['timeout'];
                if ($ra !== null && $effective + $margin >= $ra) {
                    $out[] = "{$j['class']} : effective timeout {$effective} s + {$margin} s ≥ retry_after {$ra} of « {$w['connection']} » ({$w['source']}) — double execution possible";
                }
            }
        }

        foreach (array_keys($topology) as $q) {
            if (! in_array($q, $proofQueues, true) && empty($consumers[$q])) {
                $out[] = "queue « {$q} » has no worker in ".implode(', ', self::WORKER_SOURCES);
            }
        }

        foreach ($bareOnQueue as $where) {
            $out[] = "bare onQueue() at {$where} — route through RoutesQueue::routeTo() (ADR-973)";
        }

        return $out;
    }

    /** @return string[] the repository's violations, with the effective configuration. */
    public static function inspectRepository(string $root): array
    {
        return self::violations(self::jobs($root), self::workers($root), (array) config('queue.connections'), QueueTopology::QUEUES, QueueTopology::PROOF_QUEUES, self::bareOnQueue($root));
    }

    /** @return array<int, array{class: string, queue: string, timeout: ?int}> */
    public static function jobs(string $root): array
    {
        $jobs = [];
        foreach (self::phpFiles("$root/app") as $file) {
            $src = file_get_contents($file);
            if (! str_contains($src, 'ShouldQueue') || ! preg_match('/^namespace\s+([^;]+);/m', $src, $ns) || ! preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $cl)) {
                continue;
            }
            $class = $ns[1].'\\'.$cl[1];
            if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $props = (new \ReflectionClass($class))->getDefaultProperties();
            $queue = preg_match("/routeTo\('([a-z0-9-]+)'\)/", $src, $m) ? $m[1] : (is_string($props['queue'] ?? null) ? $props['queue'] : 'default');
            $jobs[] = ['class' => $class, 'queue' => $queue, 'timeout' => isset($props['timeout']) ? (int) $props['timeout'] : null];
        }

        return $jobs;
    }

    /** @return array<int, array{source: string, connection: string, queues: string[], timeout: int}> */
    public static function workers(string $root): array
    {
        $files = [];
        foreach (self::WORKER_SOURCES as $src) {
            $path = "$root/$src";
            $files = array_merge($files, is_dir($path) ? (glob("$path/*") ?: []) : (is_file($path) ? [$path] : []));
        }
        $workers = [];
        foreach ($files as $file) {
            foreach (file($file) as $i => $line) {
                if (preg_match('~^\s*(#|//|\*)~', $line)) {
                    continue; // a comment describes a worker, it does not start one
                }
                if (! preg_match('/queue:work(?:\s+([a-z][a-z0-9_-]*))?((?:\s+--[^\s\'"]+)*)/', $line, $m)) {
                    continue;
                }
                $connection = ($m[1] ?? '') !== '' ? $m[1] : self::DEPLOYED_DEFAULT_CONNECTION;
                $workers[] = [
                    'source' => str_replace("$root/", '', $file).':'.($i + 1),
                    'connection' => $connection,
                    // no --queue : the worker pops its connection's own default queue (a worker « of everything » is seen too)
                    'queues' => preg_match('/--queue=([a-z0-9,-]+)/', $m[2] ?? '', $q) ? explode(',', $q[1]) : [(string) (config("queue.connections.{$connection}.queue") ?? 'default')],
                    'timeout' => preg_match('/--timeout=(\d+)/', $m[2] ?? '', $t) ? (int) $t[1] : self::LARAVEL_DEFAULT_WORKER_TIMEOUT,
                ];
            }
        }

        return $workers;
    }

    /** @return string[] "file:line" of onQueue() calls outside RoutesQueue and not paired with QueueTopology::connectionFor. */
    public static function bareOnQueue(string $root): array
    {
        $out = [];
        foreach (self::phpFiles("$root/app") as $file) {
            if (str_ends_with($file, 'Core/Queue/RoutesQueue.php')) {
                continue;
            }
            foreach (file($file) as $i => $line) {
                if (preg_match('/->onQueue\(/', $line) && ! str_contains($line, 'QueueTopology::connectionFor(')) {
                    $out[] = str_replace("$root/", '', $file).':'.($i + 1);
                }
            }
        }

        return $out;
    }

    /** @return string[] */
    private static function phpFiles(string $dir): array
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $out = [];
        foreach ($it as $f) {
            if ($f->getExtension() === 'php') {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
