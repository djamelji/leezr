<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Leave\PaidLeaveAcquisitionClosing;
use Illuminate\Console\Command;

/** ADR-926.1 — legal rounding of a closed paid-leave acquisition period (preview unless --apply ; validated rules required). */
class LeaveRoundAcquisitionCommand extends Command
{
    protected $signature = 'leave:round-acquisition {company} {period_start : YYYY-MM-DD, start of the reference period} {--apply}';

    protected $description = 'Round up to whole days the paid leave acquired in a closed reference period (L3141-7)';

    public function handle(PaidLeaveAcquisitionClosing $closing): int
    {
        $r = $closing->close(Company::findOrFail((int) $this->argument('company')), (string) $this->argument('period_start'), (bool) $this->option('apply'));
        $this->line(json_encode(['status' => $r['status'], 'reasons' => $r['reasons'], 'period' => $r['period'], 'people' => count($r['rows']), 'rounded_up' => collect($r['rows'])->where('added', '>', 0)->count()]));

        return self::SUCCESS;
    }
}
