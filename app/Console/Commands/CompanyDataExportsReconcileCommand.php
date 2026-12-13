<?php

namespace App\Console\Commands;

use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-974.5 / 974.6 — every 5 minutes, ONE command : interrupted builds and lost re-attempts are settled (a new attempt
 * within the budget, else FAILED), then the secure cleanup runs (S1 interrupted attempts, S2 closed extractions' files,
 * S3 bounded sweep of the attempt directories, S4 the engine's temporary root ; the physical sweeps only under the machine
 * lock). Prints one JSON summary (counters per source, no path, no personal data). Fails — the automations health then
 * shows it, with one alert when it starts — while a cleanup issue needs a human : an unsafe finding (kept), or a failure
 * repeated report_after_failures times. --dry-run : the same decisions, nothing changed. --acknowledge=ID : an operator
 * acknowledges a reported finding — it stops failing the task, nothing else : the artefact stays kept and re-inspected
 * at every pass (never made deletable, no check bypassed) ; a different finding on that subject is reported again.
 */
class CompanyDataExportsReconcileCommand extends Command
{
    protected $signature = 'company-exports:reconcile {--limit=200} {--dry-run : report the candidates, change nothing} {--acknowledge= : acknowledge a reported cleanup finding (never a permission to delete)}';

    protected $description = 'Recover interrupted company data extractions and clean their files safely (S1-S4)';

    public function handle(CompanyDataExportService $service): int
    {
        if ($id = $this->option('acknowledge')) {
            $n = DB::table('data_extract_cleanup_issues')->where('id', (int) $id)->whereNull('resolved_at')->whereNotNull('reported_at')
                ->whereNull('acknowledged_at')->update(['acknowledged_at' => now()]);
            $this->line(json_encode(['acknowledged' => $n]));

            return $n === 1 ? self::SUCCESS : self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $r = $service->reconcile(max(1, (int) $this->option('limit')), $dry);
        $this->line(json_encode(['settled' => $r['settled'], 'cleanup_deferred' => $r['cleanup_deferred']] + $r['cleanup'], JSON_UNESCAPED_SLASHES));

        return ! $dry && $r['cleanup']['attention'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
