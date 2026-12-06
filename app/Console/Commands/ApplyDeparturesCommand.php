<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Departures\DepartureService;
use Illuminate\Console\Command;

/** ADR-940 — applies the departures whose end date has passed (idempotent ; also triggered when people are read). */
class ApplyDeparturesCommand extends Command
{
    protected $signature = 'workforce:apply-departures {--company= : one company}';

    protected $description = 'Apply the employee departures whose end date has passed (status, contract, account policy) — idempotent (ADR-940)';

    public function handle(DepartureService $departures): int
    {
        $this->line(json_encode($departures->applyDue($this->option('company') ? (int) $this->option('company') : null)));

        return self::SUCCESS;
    }
}
