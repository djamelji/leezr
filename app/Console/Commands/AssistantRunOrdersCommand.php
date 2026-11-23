<?php

namespace App\Console\Commands;

use App\Modules\Core\Assistant\StandingOrderService;
use Illuminate\Console\Command;

/** ADR-872 — runs the AI standing orders that are due (weekly), capped, suspendable per company. */
class AssistantRunOrdersCommand extends Command
{
    protected $signature = 'assistant:run-orders {--force}';

    protected $description = 'Run due AI standing orders (capped, suspendable)';

    public function handle(StandingOrderService $orders): int
    {
        $this->info('ran '.$orders->runDue((bool) $this->option('force')));

        return self::SUCCESS;
    }
}
