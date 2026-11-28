<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Conventions\ConventionPropagation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** ADR-921 — apply what reached its effective date (also run by conventions:watch). Idempotent. */
class ConventionsPropagateCommand extends Command
{
    protected $signature = 'conventions:propagate {--date= : effective date to apply up to (default today)} {--company= : one company}';

    protected $description = 'Propagate validated convention changes that reached their effective date (ADR-921)';

    public function handle(ConventionPropagation $propagation): int
    {
        $stats = $propagation->run($this->option('date') ? Carbon::parse((string) $this->option('date')) : null, $this->option('company') ? (int) $this->option('company') : null);
        $this->line(json_encode($stats));

        return self::SUCCESS;
    }
}
