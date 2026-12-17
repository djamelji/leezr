<?php

namespace App\Console\Commands;

use App\Core\Billing\SeatBilling;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Console\Command;

/**
 * BILL-SEAT-01 (Q7) — daily recount of the per-seat add-ons : the seats added above the quantity already billed for the
 * current period are invoiced at the prorated unit price (SeatBilling::recount). Idempotent, never retroactive, never a
 * credit ; historical add-on rows (no contract snapshot) are not read. Runs without any tenant context : every query
 * names its company explicitly.
 */
class BillingSeatRecountCommand extends Command
{
    protected $signature = 'billing:seat-recount {--company= : Only this company id}';

    protected $description = 'Bill the seats added above the quantity already billed for the period (per-seat add-ons)';

    public function handle(): int
    {
        $company = $this->option('company') !== null ? (int) $this->option('company') : null;
        $out = CompanyContext::runGlobal(fn () => SeatBilling::recountAll($company));
        $this->line("Per-seat recount : {$out['checked']} checked, {$out['billed']} billed, {$out['skipped']} unchanged.");

        return self::SUCCESS;
    }
}
