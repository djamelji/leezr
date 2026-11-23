<?php

namespace App\Console\Commands;

use App\Core\Live\DomainEvent;
use App\Core\Live\LiveDispatcher;
use Illuminate\Console\Command;

/**
 * ADR-868 — outbox sweeper: dispatches events whose after-commit dispatch did not complete (crash, consumer error),
 * and prunes dispatched events older than the retention window (resync beyond it → `resync_required`).
 */
class LiveDispatchPendingCommand extends Command
{
    protected $signature = 'live:dispatch-pending {--retention-days=7}';

    protected $description = 'Dispatch pending domain events and prune old ones';

    public function handle(LiveDispatcher $dispatcher): int
    {
        $n = 0;
        foreach (DomainEvent::whereNull('dispatched_at')->where('occurred_at', '<', now()->subSeconds(30))->distinct()->pluck('company_id') as $companyId) {
            $n += $dispatcher->dispatchCompany((int) $companyId);
        }
        $pruned = DomainEvent::whereNotNull('dispatched_at')->where('occurred_at', '<', now()->subDays((int) $this->option('retention-days')))->delete();
        $this->info("dispatched={$n} pruned={$pruned}");

        return self::SUCCESS;
    }
}
