<?php

namespace App\Console\Commands;

use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\Closure\ContractClosureReminders;
use App\Core\Billing\Closure\ContractClosureService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Log;

/**
 * P4 — daily, idempotent : records the ends of contract (catch-up), the windows over and the reopenings, then sends the
 * end-of-contract notices due (D-P4-3). Access never depends on this run : it is decided live from the frozen deadline.
 */
class CompanyClosuresRunCommand extends Command implements Isolatable
{
    protected $signature = 'company-closures:run';

    protected $description = 'End of contract : reconcile the closures and send the notices due';

    public function handle(): int
    {
        BillingJobHeartbeat::start('company-closures:run');
        $stats = ContractClosureService::reconcile() + ContractClosureReminders::run();
        BillingJobHeartbeat::finish('company-closures:run', 'ok', $stats);
        Log::channel('billing')->info('[company-closures:run] done', $stats);
        $this->info(json_encode($stats));

        return self::SUCCESS;
    }
}
