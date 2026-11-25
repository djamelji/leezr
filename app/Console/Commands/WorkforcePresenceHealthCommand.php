<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Presence\PresenceDetectionHealth;
use Illuminate\Console\Command;

/** C3.1 (ADR-907) — read-only health of the presence detection : installed · executed · active (per company). */
class WorkforcePresenceHealthCommand extends Command
{
    protected $signature = 'workforce:presence-health {--company= : one company id} {--json : machine-readable output}';

    protected $description = 'Presence detection health : engine installed, scheduled tasks executed, detection really active (read only)';

    public function handle(PresenceDetectionHealth $health): int
    {
        $r = $health->report($this->option('company') ? (int) $this->option('company') : null);
        if ($this->option('json')) {
            $this->line(json_encode($r));

            return self::SUCCESS;
        }
        $this->line('Global status : '.$r['status']);
        $this->line(sprintf('1. Installed : %s (tables %s, command %s, scheduled %s)', $r['installed']['ok'] ? 'yes' : 'NO', $r['installed']['tables'] ? 'yes' : 'no', $r['installed']['command'] ? 'yes' : 'no', $r['installed']['scheduled'] ? 'yes' : 'no'));
        $this->line(sprintf('2. Executed  : %s (scheduler %s, detector last run %s)', $r['executed']['ok'] ? 'yes' : 'NO', $r['executed']['scheduler'], $r['executed']['detector_last_run_at'] ?? 'never'));
        if ($r['company']) {
            $this->line(sprintf('3. Active    : %s (since %s, last day done %s, open incidents %d)', $r['company']['status'], $r['company']['since'] ?? '—', $r['company']['last_day_done'] ?? '—', $r['company']['open_incidents']));
        }

        return self::SUCCESS;
    }
}
