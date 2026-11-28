<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Conventions\ConventionCatalogueSync;
use App\Modules\Workforce\Conventions\ConventionChangeAnalyzer;
use App\Modules\Workforce\Conventions\Sources\LegifranceKaliSource;
use App\Modules\Workforce\Conventions\Sources\SnapshotFileSource;
use Illuminate\Console\Command;

/**
 * ADR-915 — periodic synchronisation of the convention catalogue, then preparation of the impacts of what changed.
 * ISOLATED from the global scheduler (never registered in routes/console.php) : it is launched by its own entry
 * (scripts/conventions-sync.sh) where it was explicitly enabled (CONVENTIONS_SYNC_ENABLED), with its own lock.
 */
class ConventionsSyncCommand extends Command
{
    protected $signature = 'conventions:sync {--market=FR} {--source= : snapshot | legifrance | kali_archive} {--analyse-only : only prepare the impacts of open changes}';

    protected $description = 'Synchronise the convention catalogue with an official source and prepare the impacts (ADR-915)';

    public function handle(ConventionCatalogueSync $sync, ConventionChangeAnalyzer $analyzer): int
    {
        if (! config('conventions.sync.enabled')) {
            $this->error('Convention synchronisation is disabled here (CONVENTIONS_SYNC_ENABLED).');

            return self::FAILURE;
        }
        if (! $this->option('analyse-only')) {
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
            $run = $sync->run($source, (string) $this->option('market'));
            $this->line(json_encode(['run' => $run->id, 'status' => $run->status, 'error' => $run->error, 'stats' => $run->stats]));
            if ($run->status !== 'succeeded') {
                return self::FAILURE;
            }
        }
        $this->line(json_encode(['impacts_prepared' => $analyzer->analyseOpen()]));

        return self::SUCCESS;
    }
}
