<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C5 (ADR-909) — closing a leave period (the ledger's period keys, YYYY-MM, grouped by year) : for each type whose
 * Company CONFIGURED a carry-over cap, the available balance is carried up to that cap into the next period and the rest
 * expires ; a negative balance (advance) is carried as a debt. A type without a configured cap (0 = the default) is NEVER closed (nothing
 * expires by default). Pending requests block the closing of that person / type (decide them first). Carried amounts
 * still unused after the type's deadline month expire. Every movement is a ledger entry with an idempotency key :
 * replaying changes nothing. Simulation by default.
 */
class LeavePeriodClosingService
{
    /** @return array{rows: array<int, array>, blocked: array<int, array>, skipped_types: array<int, string>} */
    /**
     * C5 (ADR-909, B) — the closing is a LEGAL operation (it can remove rights) : it runs only when the applicable rules are
     * VALIDATED (convention, then Market) — the reference period (`leave_reference_period`, and it must match the ledger's
     * calendar-year keys) and the carry-over / expiry rule (`leave_carry_over`). Otherwise the result is a PREVIEW of the
     * consequences, marked « rules unknown », and applying it is refused. Nothing is ever removed on a guess.
     *
     * @return array{status: string, reasons: array<int, string>}
     */
    public function legalGate(int $companyId, int $year): array
    {
        $company = \App\Core\Models\Company::find($companyId);
        $date = "{$year}-12-31";
        $period = $company ? \App\Modules\Workforce\Counting\CountingRules::read($company, null, $date, 'leave_reference_period') : ['usable' => false];
        $carry = $company ? \App\Modules\Workforce\Counting\CountingRules::read($company, null, $date, 'leave_carry_over') : ['usable' => false];
        $reasons = [];
        if (! ($period['usable'] ?? false)) {
            $reasons[] = 'reference_period_unknown';
        } elseif ((int) ($period['value']['start_month'] ?? 0) !== 1 || (int) ($period['value']['start_day'] ?? 1) !== 1) {
            $reasons[] = 'reference_period_not_calendar_year'; // the ledger groups by calendar year : never close a different period with it
        }
        if (! ($carry['usable'] ?? false)) {
            $reasons[] = 'carry_over_rule_unknown';
        } elseif (($carry['value']['expiry_requires_information'] ?? true) !== false) {
            $reasons[] = 'expiry_requires_employer_information'; // the information duty is not tracked in Leezr : no expiry can be proven lawful
        }

        return ['status' => $reasons ? 'blocked' : 'applicable', 'reasons' => $reasons];
    }

    /**
     * M-D.2 — the cap a type is closed with, and on what basis : an agreement type (RTT…) by the Company's STATED end of
     * period (0 included), whatever the Market rules say ; a statutory type by the legal gate and its configured cap.
     * null : not closed (nothing expires) — an agreement type without a stated policy, a statutory type without a cap.
     *
     * @return array{cap: int, basis: string, deadline: ?int}|null
     */
    private function closingPolicy(LeaveType $t): ?array
    {
        $pe = \App\Modules\Workforce\Absences\AbsencePolicyReview::periodEndState($t);
        if ($pe !== null) {
            return $pe['status'] === 'decided' ? ['cap' => $pe['carry_over_hundredths'], 'basis' => 'company_policy', 'deadline' => $pe['deadline_month']] : null;
        }

        return (int) $t->carry_over_hundredths > 0 ? ['cap' => (int) $t->carry_over_hundredths, 'basis' => 'legal', 'deadline' => $t->carry_over_deadline_month] : null;
    }

    public function close(int $companyId, int $year, bool $apply): array
    {
        $gate = $this->legalGate($companyId, $year);
        $types = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->whereIn('accrual_mode', [LeaveType::ACCRUAL_MONTHLY, 'annual', 'custom'])->get();
        // a statutory type is closed only under validated legal rules ; checked BEFORE anything is written (never a partial closing)
        if ($apply && $gate['status'] !== 'applicable' && $types->contains(fn ($t) => ($this->closingPolicy($t)['basis'] ?? null) === 'legal')) {
            throw new \DomainException(__('leave.closing_blocked', ['reasons' => implode(', ', array_map(fn ($r) => __("leave.closing_reason.{$r}"), $gate['reasons']))]));
        }
        $rows = $blocked = $skipped = [];
        foreach ($types as $t) {
            $policy = $this->closingPolicy($t);
            if ($policy === null) { // never configured / not stated : closing it would expire balances on a guess
                $skipped[] = $t->name; // ADR-910 R7 (GA-33) : a label, never the technical code

                continue;
            }
            $employees = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('leave_type_id', $t->id)
                ->where('period_key', 'LIKE', "{$year}%")->distinct()->pluck('employee_id');
            foreach ($employees as $eid) {
                $b = LeaveLedger::computeBalance($companyId, (int) $eid, $t->id, $year);
                if ($b['reserved'] > 0) {
                    $blocked[] = ['employee_id' => (int) $eid, 'type' => $t->code, 'type_name' => $t->name, 'reason' => 'pending_requests', 'reserved' => $b['reserved']];

                    continue;
                }
                $avail = $b['available'];
                $carry = $avail > 0 ? min($avail, $policy['cap']) : $avail; // a debt is carried whole
                $expire = $avail > 0 ? $avail - $carry : 0;
                $rows[] = ['employee_id' => (int) $eid, 'type' => $t->code, 'type_name' => $t->name, 'available' => $avail, 'carried' => $carry, 'expired' => $expire,
                    'basis' => $policy['basis'], 'hypothetical' => $policy['basis'] === 'legal' && $gate['status'] !== 'applicable']; // M-D.2
                if ($apply && ($carry !== 0 || $expire > 0)) {
                    DB::transaction(fn () => $this->post($companyId, (int) $eid, $t, $year, $carry, $expire));
                }
            }
        }

        return ['gate' => $gate, 'rows' => $rows, 'blocked' => $blocked, 'skipped_types' => $skipped, 'expired_carry' => $this->expireCarried($companyId, $year, $apply)];
    }

    private function post(int $companyId, int $eid, LeaveType $t, int $year, int $carry, int $expire): void
    {
        $corr = (string) Str::uuid();
        $key = "{$eid}:{$t->id}:{$year}";
        $common = fn ($desc) => ['companyId' => $companyId, 'employeeId' => $eid, 'leaveTypeId' => $t->id, 'correlationId' => $corr, 'description' => $desc,
            'actorType' => 'system', 'auditCategory' => 'workforce.leave.closing'];
        if ($expire > 0) {
            LeaveLedger::debit(...$common("Period {$year} closed — expired beyond the carry-over cap"), amount: $expire, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                periodKey: "{$year}-12", idempotencyKey: "close:expire:{$key}");
        }
        if ($carry > 0) {
            LeaveLedger::debit(...$common("Period {$year} closed — carried to ".($year + 1)), amount: $carry, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                periodKey: "{$year}-12", idempotencyKey: "close:out:{$key}");
            LeaveLedger::credit(...$common("Carried from {$year}"), amount: $carry, entryType: LeaveLedgerEntry::TYPE_CARRY_OVER,
                periodKey: ($year + 1).'-01', idempotencyKey: "close:in:{$key}");
        } elseif ($carry < 0) { // advance taken : the debt moves to the next period
            LeaveLedger::credit(...$common("Period {$year} closed — advance carried to ".($year + 1)), amount: -$carry, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                periodKey: "{$year}-12", idempotencyKey: "close:out:{$key}");
            LeaveLedger::debit(...$common("Advance carried from {$year}"), amount: -$carry, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                periodKey: ($year + 1).'-01', idempotencyKey: "close:in:{$key}");
        }
    }

    /** Carried amounts received in $year, still unused after the type's deadline month (only once that month is over). */
    public function expireCarried(int $companyId, int $year, bool $apply): array
    {
        $types = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->get()
            // M-D.2 : an agreement type by its stated deadline only ; a statutory type by its column, as before
            ->map(fn ($t) => [$t, \App\Modules\Workforce\Absences\AbsencePolicyReview::periodEndState($t) !== null ? $this->closingPolicy($t)
                : ($t->carry_over_deadline_month !== null ? ['cap' => (int) $t->carry_over_hundredths, 'basis' => 'legal', 'deadline' => $t->carry_over_deadline_month] : null)])
            ->filter(fn ($x) => ($x[1]['deadline'] ?? null) !== null);
        $gate = $this->legalGate($companyId, $year);
        if ($apply && $gate['status'] !== 'applicable' && $types->contains(fn ($x) => $x[1]['basis'] === 'legal')) {
            throw new \DomainException(__('leave.closing_blocked', ['reasons' => implode(', ', $gate['reasons'])]));
        }
        $out = [];
        foreach ($types as [$t, $policy]) {
            $m = (int) $policy['deadline'];
            $deadline = sprintf('%d-%02d', $year, $m);
            if (now()->format('Y-m') <= $deadline) {
                continue; // the deadline month is not over
            }
            $carried = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('leave_type_id', $t->id)
                ->where('entry_type', LeaveLedgerEntry::TYPE_CARRY_OVER)->where('period_key', 'LIKE', "{$year}%")->selectRaw('employee_id, SUM(credit) as c')->groupBy('employee_id')->get();
            foreach ($carried as $row) {
                $used = (int) LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('leave_type_id', $t->id)->where('employee_id', $row->employee_id)
                    ->where('entry_type', LeaveLedgerEntry::TYPE_CONSUMPTION)->where('period_key', '>=', "{$year}-01")->where('period_key', '<=', $deadline)->sum('debit');
                $avail = LeaveLedger::computeBalance($companyId, (int) $row->employee_id, $t->id, $year)['available'];
                $lapse = max(0, min((int) $row->c - $used, $avail)); // used first from the carried amount, never more than available
                $out[] = ['employee_id' => (int) $row->employee_id, 'type' => $t->code, 'type_name' => $t->name, 'carried' => (int) $row->c, 'used' => $used, 'expired' => $lapse];
                if ($apply && $lapse > 0) {
                    LeaveLedger::debit(companyId: $companyId, employeeId: (int) $row->employee_id, leaveTypeId: $t->id, amount: $lapse, entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT,
                        periodKey: $deadline, correlationId: (string) Str::uuid(), idempotencyKey: "close:carry-expire:{$row->employee_id}:{$t->id}:{$year}",
                        description: "Carried amount unused after {$deadline} — expired", actorType: 'system', auditCategory: 'workforce.leave.closing');
                }
            }
        }

        return $out;
    }
}
