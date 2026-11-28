<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Conventions\ConventionWatch;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use App\Modules\Workforce\Conventions\Sources\LegifranceKaliSource;
use App\Modules\Workforce\Conventions\Sources\SnapshotFileSource;
use Illuminate\Console\Command;

/**
 * ADR-921 — the recurring convention watch. ISOLATED from the global scheduler (never in routes/console.php) : run by
 * its own entry (scripts/conventions-watch.sh, cron / launchd / systemd timer) only where CONVENTIONS_WATCH_ENABLED was
 * set after a GO. Idempotent, locked, retried, supervised (run record + Platform alert).
 */
class ConventionsWatchCommand extends Command
{
    protected $signature = 'conventions:watch {--market=FR} {--source= : snapshot | legifrance}';

    protected $description = 'Watch the official convention sources, submit changes to legal review and propagate validated ones (ADR-921)';

    public function handle(ConventionWatch $watch): int
    {
        if (! config('conventions.watch.enabled')) {
            $this->error('The convention watch is disabled here (CONVENTIONS_WATCH_ENABLED).');

            return self::FAILURE;
        }
        $name = $this->option('source') ?: config('conventions.sync.default_source');
        $source = match ($name) {
            'snapshot' => new SnapshotFileSource(config('conventions.sources.snapshot.path')),
            'legifrance' => new LegifranceKaliSource((array) config('conventions.sources.legifrance')),
            default => null,
        };
        if (! $source) {
            $this->error("Unknown source {$name}.");

            return self::FAILURE;
        }
        $archive = config('conventions.kali_archive') ? new KaliArchiveReader((string) config('conventions.kali_archive')) : null;
        $run = $watch->run($source, (string) $this->option('market'), $archive);
        $this->line(json_encode(['run' => $run->id, 'status' => $run->status, 'error' => $run->error, 'steps' => $run->stats]));

        return $run->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }
}
