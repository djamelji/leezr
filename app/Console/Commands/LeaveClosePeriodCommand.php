<?php

namespace App\Console\Commands;

use App\Modules\Workforce\Leave\LeavePeriodClosingService;
use Illuminate\Console\Command;

/** C5 (ADR-909) — close a leave period : carry-over up to the Company's cap, expiry, debts. Simulation unless --apply. */
class LeaveClosePeriodCommand extends Command
{
    protected $signature = 'leave:close-period {year} {--company=} {--apply} {--confirm-database=}';

    protected $description = 'Close a leave period (carry-over / expiry by the configured caps) — simulation by default';

    public function handle(LeavePeriodClosingService $svc): int
    {
        if ($this->option('apply')) {
            $verdict = app(\App\Console\Recipe\RecipeDatabaseGuard::class)->authorizeMaintenance($this->getName(), $this->option('confirm-database'));
            if (! $verdict['allowed']) {
                $this->error('Refused : '.implode(' ; ', $verdict['reasons']));

                return self::FAILURE;
            }
        }
        $ids = $this->option('company') ? [(int) $this->option('company')] : \App\Core\Modules\CompanyModule::where('module_key', 'workforce_leave')->where('is_enabled_for_company', true)->pluck('company_id')->unique()->all();
        foreach ($ids as $cid) {
            try {
                $r = $svc->close((int) $cid, (int) $this->argument('year'), (bool) $this->option('apply'));
            } catch (\DomainException $e) {
                $this->error("company {$cid}: REFUSED — ".$e->getMessage());

                return self::FAILURE;
            }
            $this->line("company {$cid}: rules ".$r['gate']['status'].($r['gate']['reasons'] ? ' ('.implode(', ', $r['gate']['reasons']).') — HYPOTHETICAL PREVIEW (company cap on calendar-year keys, no validated legal rule) : no balance is changed, nothing can be applied' : ''));
            $this->line("company {$cid}: ".count($r['rows']).' balances, '.count($r['blocked']).' blocked (pending requests), types without cap (not closed): '.(implode(', ', $r['skipped_types']) ?: '—'));
            foreach ($r['rows'] as $row) {
                $this->line(sprintf('  emp %d %s available %s → would carry %s, would expire %s', $row['employee_id'], $row['type'], $row['available'] / 100, $row['carried'] / 100, $row['expired'] / 100));
            }
        }
        $this->info($this->option('apply') ? 'Applied.' : 'Simulation only (add --apply).');

        return self::SUCCESS;
    }
}
