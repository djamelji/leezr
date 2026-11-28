<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Models\Company;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Workforce\Counting\CountingRules;
use Illuminate\Support\Str;

/**
 * ADR-926.1 — the legal rounding of an acquisition period (L3141-7) : once the reference period is over, the right it
 * acquired (accruals of the period, exact internal precision kept on the entries) is rounded UP to the next whole day by ONE
 * explicit adjustment per person and type — never a balance rewritten, never a day removed. Applied only when the rounding
 * rule and the reference period are VALIDATED ; otherwise a preview. Only paid-leave types with a setup ; idempotent.
 */
final class PaidLeaveAcquisitionClosing
{
    /** @return array{status: string, reasons: list<string>, period: array{from: string, to: string}, rows: list<array>} */
    public function close(Company $company, string $periodStart, bool $apply): array
    {
        $to = \Carbon\Carbon::parse($periodStart)->addYear()->subDay()->toDateString();
        $reasons = [];
        $rounding = CountingRules::read($company, null, $to, 'leave_rounding');
        if (! $rounding['usable'] || ($rounding['value']['mode'] ?? null) !== 'ceil_whole_day') {
            $reasons[] = 'rounding_rule_unknown';
        }
        if (! CountingRules::read($company, null, $to, 'leave_reference_period')['usable'] || LeaveReferencePeriod::startFor($company, null, $to) !== $periodStart) {
            $reasons[] = 'reference_period_unknown';
        }
        if ($to >= now()->toDateString()) {
            $reasons[] = 'period_not_over';
        }
        if ($apply && $reasons) {
            throw new \DomainException(__('leave.rounding_blocked', ['reasons' => implode(', ', $reasons)]));
        }
        $rows = [];
        $types = LeaveType::withoutCompanyScope()->where('company_id', $company->id)->get()->filter(fn ($t) => PaidLeaveRules::setup($t) !== null);
        foreach ($types as $t) {
            $entries = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $company->id)->where('leave_type_id', $t->id)->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                ->whereBetween('period_key', [substr($periodStart, 0, 7), substr($to, 0, 7)])->get()->groupBy('employee_id');
            foreach ($entries as $eid => $list) {
                $acquired = (int) $list->sum('credit');
                $rounded = (int) (ceil($acquired / 100) * 100);
                $rows[] = ['employee_id' => (int) $eid, 'type' => $t->code, 'acquired' => $acquired, 'rounded' => $rounded, 'added' => $rounded - $acquired, 'basis' => PaidLeaveRules::setup($t)['basis']];
                if ($apply && $rounded > $acquired) {
                    LeaveLedger::credit(companyId: $company->id, employeeId: (int) $eid, leaveTypeId: $t->id, amount: $rounded - $acquired, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                        periodKey: substr($to, 0, 7), correlationId: (string) Str::uuid(), idempotencyKey: "paid_leave_round:{$t->id}:{$eid}:{$periodStart}",
                        description: 'Legal rounding (L3141-7) of the period '.$periodStart.' → '.$to.' : '.($acquired / 100).' → '.($rounded / 100),
                        actorType: 'system', metadata: ['paid_leave_rounding' => ['period_start' => $periodStart, 'acquired' => $acquired, 'rounded' => $rounded]], auditCategory: 'workforce.leave.closing');
                }
            }
        }

        return ['status' => $reasons ? 'preview' : 'applicable', 'reasons' => $reasons, 'period' => ['from' => $periodStart, 'to' => $to], 'rows' => $rows];
    }
}
