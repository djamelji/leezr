<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Requests\RequestEscalationService;
use Illuminate\Console\Command;

/** ADR-873 — reminders (48 h) and escalations (96 h) of requests left without answer; each stage once per request. */
class WorkforceEscalateRequestsCommand extends Command
{
    protected $signature = 'workforce:escalate-requests';

    protected $description = 'Remind / escalate requests left without answer';

    public function handle(RequestEscalationService $service): int
    {
        $this->info(json_encode($service->run()));

        return self::SUCCESS;
    }
}
