<?php

namespace App\Console\Commands;

use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Console\Command;

/**
 * ADR-974.5 (P1c-5.6) — every 5 minutes : builds whose lease expired (process killed, machine restarted…) and scheduled
 * re-attempts whose delivery was lost are settled (a new attempt within the budget, else FAILED) ; the directories of
 * interrupted attempts are deleted only under the machine lock (proof that no generation can still use them), otherwise
 * kept for a later pass. Bounded batches ; reads only its candidates.
 */
class CompanyDataExportsReconcileCommand extends Command
{
    protected $signature = 'company-exports:reconcile {--limit=200}';

    protected $description = 'Recover interrupted company data extractions (new attempt or failure) and clean their files safely';

    public function handle(CompanyDataExportService $service): int
    {
        $r = $service->reconcile(max(1, (int) $this->option('limit')));
        $this->info("Interrupted builds settled: {$r['settled']}");
        $this->info("Abandoned attempt directories cleaned: {$r['cleaned']}".($r['cleanup_deferred'] ? ' (cleanup deferred : a generation holds the machine lock)' : ''));

        return self::SUCCESS;
    }
}
