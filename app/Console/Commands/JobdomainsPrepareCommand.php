<?php

namespace App\Console\Commands;

use App\Core\Jobdomains\Jobdomain;
use App\Modules\Workforce\Conventions\JobdomainAutoPreparation;
use Illuminate\Console\Command;

/** ADR-921 — prepare (again) a trade from official sources ; same service as on creation and the Platform button. */
class JobdomainsPrepareCommand extends Command
{
    protected $signature = 'jobdomains:prepare {key} {--market=FR}';

    protected $description = 'Prepare a trade automatically from official sources (ADR-921)';

    public function handle(JobdomainAutoPreparation $preparation): int
    {
        $run = $preparation->run(Jobdomain::where('key', $this->argument('key'))->firstOrFail(), (string) $this->option('market'));
        $this->line(json_encode(['run' => $run->id, 'status' => $run->status, 'steps' => $run->stats]));

        return $run->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }
}
