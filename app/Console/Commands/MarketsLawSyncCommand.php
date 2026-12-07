<?php

namespace App\Console\Commands;

use App\Modules\Platform\Markets\Law\CdtnLabourCodeSource;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use Illuminate\Console\Command;

/**
 * ADR-925 — feed a Market's rules from its official labour code (proposals « to review », the existing legal review
 * decides). Source : the official publication (needs `conventions.law.enabled`) or a dated capture (`--snapshot=`).
 * Gated like every convention automation : nothing runs where `conventions.sync.enabled` is off.
 */
class MarketsLawSyncCommand extends Command
{
    protected $signature = 'markets:law-sync {market=FR} {--snapshot= : path of a dated capture of the official articles} {--simulate : compare only, nothing written}';

    protected $description = 'Propose Market rules from the official labour code (to the legal review)';

    public function handle(MarketLawSync $sync): int
    {
        if (! config('conventions.sync.enabled')) {
            $this->warn('Convention automation is disabled here (CONVENTIONS_SYNC_ENABLED).');

            return self::SUCCESS;
        }
        $path = $this->option('snapshot') ?: config('conventions.law.snapshot_path');
        $source = $path ? new SnapshotLabourCodeSource((string) $path) : new CdtnLabourCodeSource;
        $run = $sync->run(strtoupper((string) $this->argument('market')), $source, (bool) $this->option('simulate'));
        $this->line(json_encode(['run' => $run->id, 'status' => $run->status, 'error' => $run->error, 'counts' => $run->stats['counts'] ?? null], JSON_UNESCAPED_UNICODE));

        return in_array($run->status, ['succeeded', 'simulated'], true) ? self::SUCCESS : self::FAILURE;
    }
}
