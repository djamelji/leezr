<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Illuminate\Console\Command;

/**
 * ADR-903 — presence incident detection (every 5 min). Idempotent, one run per company at a time, catches up from the
 * last day done. `--since` only sets the activation day of a company detected for the first time (never earlier history
 * afterwards) ; `--no-notify` evaluates without sending.
 */
class WorkforceDetectPresenceIncidentsCommand extends Command
{
    protected $signature = 'workforce:detect-presence-incidents {--company= : one company id} {--since= : activation day for a first run (Y-m-d)} {--no-notify}';

    protected $description = 'Detect and re-evaluate presence incidents (lateness, presumed absence, forgotten clock-out)';

    public function handle(PresenceIncidentDetector $detector): int
    {
        $notify = ! $this->option('no-notify');
        if ($id = $this->option('company')) {
            $company = Company::query()->findOrFail((int) $id);
            $r = $detector->runCompany($company, null, $notify, $this->option('since') ?: null);
            $this->info($r === null ? 'skipped: another run holds the lock' : json_encode($r));

            return self::SUCCESS;
        }
        $this->info(json_encode($detector->runAll(null, $notify)));

        return self::SUCCESS;
    }
}
