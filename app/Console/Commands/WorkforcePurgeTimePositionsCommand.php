<?php

namespace App\Console\Commands;

use App\Core\Workforce\TimeEntryPosition;
use Illuminate\Console\Command;

/** ADR-870 — deletes punctual positions past their Market retention (the punch itself is kept). */
class WorkforcePurgeTimePositionsCommand extends Command
{
    protected $signature = 'workforce:purge-time-positions';

    protected $description = 'Delete clock-time positions past their retention (punches are kept)';

    public function handle(): int
    {
        $n = TimeEntryPosition::withoutGlobalScopes()->whereDate('purge_after', '<', now()->toDateString())->delete();
        $this->info("purged {$n}");

        return self::SUCCESS;
    }
}
