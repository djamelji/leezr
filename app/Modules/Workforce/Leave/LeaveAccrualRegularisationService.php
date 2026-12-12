<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use Illuminate\Support\Facades\DB;

/**
 * ADR-965.3 — HR regularisation of the paid-leave months NOT accrued while the leave module was off. An interruption is
 * never a loss of rights, and nothing is ever credited on a guess :
 *  - the missing months are noted « pending » by the scheduled accrual (current months go on) ;
 *  - HR previews a month : the SAME computation as the monthly accrual (AccrueLeaveUseCase::regularisationPlan), on the
 *    people under contract during that month, computed WITHOUT writing anything (no transaction, no audit, no event) ;
 *  - then decides it, with a mandatory reason : « credit » (into the ledger, idempotent keys ; people already regularised
 *    outside Leezr can be excluded individually ; the plan is recomputed and must equal the previewed one) or
 *    « acknowledge » (already handled outside Leezr, no credit). A month of a CLOSED leave period can only be
 *    acknowledged ; a legally required correction then goes through the existing individual leave adjustment (reason,
 *    audit, ledger), never a silent rewrite of the history.
 */
final class LeaveAccrualRegularisationService
{
    public const PREVIEW_CHANGED = 409;

    public function __construct(private AccrueLeaveUseCase $accrual) {}

    /** Notes the missing months [$from, $before) as pending — once (unique per company and month). */
    public static function notePending(int $companyId, string $from, string $before): array
    {
        $months = [];
        for ($m = \Carbon\Carbon::parse($from.'-01'); $m->format('Y-m') < $before; $m->addMonthNoOverflow()) {
            $months[] = $m->format('Y-m');
        }
        $now = now();
        DB::table('leave_accrual_regularisations')->insertOrIgnore(array_map(fn ($p) => ['company_id' => $companyId, 'period_key' => $p,
            'status' => 'pending', 'created_at' => $now, 'updated_at' => $now], $months));

        return $months;
    }

    public function list(int $companyId): array
    {
        return DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->orderByRaw("status = 'pending' desc")->orderBy('period_key')
            ->get(['period_key', 'status', 'reason', 'employees_credited', 'excluded_employee_ids', 'decided_at'])
            ->map(fn ($r) => ['period_key' => $r->period_key, 'status' => $r->status, 'reason' => $r->reason, 'employees_credited' => (int) $r->employees_credited,
                'excluded' => count(json_decode($r->excluded_employee_ids ?? '[]', true) ?: []), 'decided_at' => $r->decided_at,
                'period_closed' => self::periodClosed($companyId, $r->period_key)])->all();
    }

    /** What « credit » WOULD write — computed, nothing written. */
    public function preview(int $companyId, string $periodKey): array
    {
        $row = $this->row($companyId, $periodKey);
        $closed = self::periodClosed($companyId, $periodKey);
        $lines = $closed ? [] : $this->accrual->regularisationPlan($companyId, $periodKey);
        $names = Employee::withoutCompanyScope()->where('company_id', $companyId)->whereIn('id', array_column($lines, 'employee_id'))->get()
            ->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)]);
        $types = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->pluck('name', 'id');

        return ['period_key' => $periodKey, 'status' => $row->status, 'period_closed' => $closed, 'plan_hash' => self::hash($lines),
            'lines' => array_map(fn ($l) => ['employee_id' => $l['employee_id'], 'name' => $names[$l['employee_id']] ?? '', 'type' => $types[$l['leave_type_id']] ?? '',
                'credit' => $l['amount'], 'already' => $l['already']], $lines)];
    }

    /**
     * @param  'credit'|'acknowledge'  $decision
     * @param  list<int>  $excludedEmployeeIds  people already regularised outside Leezr : not credited, kept with the decision
     */
    public function decide(int $companyId, string $periodKey, string $decision, string $reason, int $actorId, ?string $planHash = null, array $excludedEmployeeIds = []): array
    {
        return DB::transaction(function () use ($companyId, $periodKey, $decision, $reason, $actorId, $planHash, $excludedEmployeeIds) {
            $row = DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->where('period_key', $periodKey)->lockForUpdate()->first();
            if (! $row) {
                throw new \DomainException(__('leave.regularisation.unknown'));
            }
            if ($row->status !== 'pending') { // a double submission : the first decision stands, nothing written twice
                return ['period_key' => $periodKey, 'status' => $row->status, 'employees_credited' => (int) $row->employees_credited, 'already_decided' => true];
            }
            $n = 0;
            $excluded = [];
            if ($decision === 'credit') {
                if (self::periodClosed($companyId, $periodKey)) {
                    throw new \DomainException(__('leave.regularisation.period_closed'));
                }
                // recomputed now, under the lock : it must be exactly what HR previewed (contracts / rules may have moved)
                $lines = $this->accrual->regularisationPlan($companyId, $periodKey);
                if ($planHash === null || ! hash_equals(self::hash($lines), $planHash)) {
                    throw new \DomainException(__('leave.regularisation.preview_changed'), self::PREVIEW_CHANGED);
                }
                $people = array_values(array_unique(array_column($lines, 'employee_id')));
                $excluded = array_values(array_intersect($people, array_map('intval', $excludedEmployeeIds)));
                $n = $this->accrual->creditPlan($companyId, $periodKey,
                    array_values(array_filter($lines, fn ($l) => ! in_array($l['employee_id'], $excluded, true))), $actorId, $reason);
            }
            $status = $decision === 'credit' ? 'credited' : 'acknowledged';
            DB::table('leave_accrual_regularisations')->where('id', $row->id)->update(['status' => $status, 'reason' => $reason,
                'employees_credited' => $n, 'excluded_employee_ids' => $excluded ? json_encode($excluded) : null,
                'decided_by' => $actorId, 'decided_at' => now(), 'updated_at' => now()]);
            app(AuditLogger::class)->logCompany(companyId: $companyId, action: 'leave_accrual.regularised', targetType: 'company', targetId: (string) $companyId,
                options: ['metadata' => ['category' => 'workforce.leave.accrual', 'period_key' => $periodKey, 'decision' => $status, 'reason' => $reason,
                    'employees_credited' => $n, 'excluded_employee_ids' => $excluded]]);

            return ['period_key' => $periodKey, 'status' => $status, 'employees_credited' => $n, 'excluded' => count($excluded), 'already_decided' => false];
        });
    }

    /** A leave period already closed (C5 : carry-over / expiry posted for that year) can no longer receive a credit. */
    public static function periodClosed(int $companyId, string $periodKey): bool
    {
        return LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)
            ->where('idempotency_key', 'like', 'close:%:'.substr($periodKey, 0, 4))->exists();
    }

    /** Fingerprint of a plan : who, which type, how much, already credited or not. */
    private static function hash(array $lines): string
    {
        $k = array_map(fn ($l) => [$l['employee_id'], $l['leave_type_id'], $l['amount'], $l['already']], $lines);
        sort($k);

        return hash('sha256', json_encode($k));
    }

    private function row(int $companyId, string $periodKey): object
    {
        return DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->where('period_key', $periodKey)->first()
            ?? throw new \DomainException(__('leave.regularisation.unknown'));
    }
}
