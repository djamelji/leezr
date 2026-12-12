<?php

namespace App\Console\Commands;

use App\Core\Devices\DeviceRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * ADR-967.3 — retention purge of device technical data (daily). Runs whatever the module state : retention obligations
 * do not stop when the module is switched off. One run at a time (lock, on top of withoutOverlapping). Device identities
 * are never deleted.
 */
class DevicesPruneCommand extends Command
{
    protected $signature = 'devices:prune {--dry-run : count what would be deleted, delete nothing}';

    protected $description = 'Purge expired device pairings, closed token families and old sessions';

    public function handle(DeviceRetention $retention): int
    {
        $lock = Cache::lock('devices:prune', 3600);
        if (! $lock->get()) {
            $this->warn('Another devices:prune is running : skipped.');

            return self::SUCCESS;
        }
        try {
            $dry = (bool) $this->option('dry-run');
            $r = $retention->purge($dry);
            $line = sprintf('%s pairings %d, tokens %d, sessions %d', $dry ? '[dry run] would delete' : 'deleted', $r['pairings'], $r['tokens'], $r['sessions']);
            $this->info($line);
            Log::info('[devices] prune', ['dry_run' => $dry, ...$r]);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
