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
    protected $signature = 'conventions:watch {--market=FR} {--source= : snapshot | legifrance | kali_archive} {--every= : seconds between two runs of the recurring job that calls this command (shown as the next run)} {--runner= : the recurring job (launchd, cron, systemd)}';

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
            'kali_archive' => new \App\Modules\Workforce\Conventions\Sources\KaliArchiveSource(new \App\Modules\Workforce\Conventions\Sources\KaliArchiveReader((string) config('conventions.kali_archive'))), // ADR-932
            default => null,
        };
        if (! $source) {
            $this->error("Unknown source {$name}.");

            return self::FAILURE;
        }
        // ADR-933 — the freshness of the official archive, BEFORE reading it : pending DILA increments applied where enabled
        $freshness = $name === 'kali_archive' ? $this->freshness() : null;
        $archive = config('conventions.kali_archive') ? new KaliArchiveReader((string) config('conventions.kali_archive')) : null;
        $run = $watch->run($source, (string) $this->option('market'), $archive);
        // ADR-932 — what the screen needs to say the truth about the automation : the source read and the job's rhythm
        $run->update(['stats' => (array) $run->stats + ['source' => $name, 'freshness' => $freshness,
            'edition' => $name === 'kali_archive' ? \App\Modules\Workforce\Conventions\Sources\KaliEditions::make()->installed()['edition'] : null,
            'schedule' => $this->option('every') ? ['every_seconds' => (int) $this->option('every'), 'runner' => (string) ($this->option('runner') ?: 'external')] : null]]);
        $this->line(json_encode(['run' => $run->id, 'status' => $run->status, 'error' => $run->error, 'steps' => $run->stats]));

        return $run->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }

    /** ADR-933 — checked and updated only where the outbound DILA source is enabled ; otherwise said « not verified » */
    private function freshness(): array
    {
        if (! config('conventions.kali_updates.enabled')) {
            return ['status' => 'not_checked', 'reason' => 'updates_disabled'];
        }
        try {
            return \App\Modules\Workforce\Conventions\Sources\KaliEditions::make()->update() + ['checked_at' => now()->toIso8601String()];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'checked_at' => now()->toIso8601String()];
        }
    }
}
