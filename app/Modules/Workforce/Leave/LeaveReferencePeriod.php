<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Counting\CountingRules;

/** ADR-926 — the start of the paid-leave reference period containing a date : the validated rule (convention, Market), else 1 June. */
final class LeaveReferencePeriod
{
    public static function startFor(Company $company, ?EmploymentContract $contract, string $date): string
    {
        $r = CountingRules::read($company, $contract, $date, 'leave_reference_period');
        $md = $r['usable'] && preg_match('/^\d\d-\d\d$/', (string) ($r['value']['start'] ?? '')) ? $r['value']['start'] : '06-01';
        $year = (int) substr($date, 0, 4);
        $start = sprintf('%04d-%s', $year, $md);

        return $start > $date ? sprintf('%04d-%s', $year - 1, $md) : $start;
    }
}
