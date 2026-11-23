<?php

namespace App\Console\Commands;

use App\Core\Tenancy\CompanyContext;
use App\Core\Workforce\EmploymentContractAmendment as Amendment;
use App\Modules\Workforce\Contract\Amendments\AmendmentService;
use Illuminate\Console\Command;

/**
 * ADR-867 — applies signed amendments whose effective date has come (idempotent, one company context at a time).
 */
class WorkforceApplyAmendmentsCommand extends Command
{
    protected $signature = 'workforce:apply-amendments';

    protected $description = 'Apply signed contract amendments whose effective date has come';

    public function handle(AmendmentService $service): int
    {
        $applied = 0;
        Amendment::withoutGlobalScopes()->where('status', Amendment::STATUS_SIGNED)->whereDate('effective_date', '<=', now()->toDateString())
            ->orderBy('effective_date')->orderBy('id')->get()
            ->each(function (Amendment $a) use ($service, &$applied) {
                CompanyContext::runFor($a->company_id, function () use ($a, $service, &$applied) {
                    if ($service->apply($a, null)->status === Amendment::STATUS_EFFECTIVE) {
                        $applied++;
                    }
                });
            });
        $this->info("Applied {$applied} amendment(s).");

        return self::SUCCESS;
    }
}
