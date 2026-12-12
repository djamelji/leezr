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
 *  - HR previews a month (the SAME computation as the monthly accrual, on the people under contract during that month,
 *    run in a rolled-back transaction : nothing is written) ;
 *  - then decides it, with a mandatory reason : « credit » (into the ledger, idempotent keys) or « acknowledge » (already
 *    handled outside Leezr, no credit). A month of a leave period already CLOSED can only be acknowledged.
 */
final class LeaveAccrualRegularisationService
{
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
            ->get(['period_key', 'status', 'reason', 'employees_credited', 'decided_at'])
            ->map(fn ($r) => (array) $r + ['period_closed' => self::periodClosed($companyId, $r->period_key)])->all();
    }

    /** What « credit » WOULD write — the real computation in a transaction that is always rolled back. */
    public function preview(int $companyId, string $periodKey): array
    {
        $row = $this->row($companyId, $periodKey);
        $closed = self::periodClosed($companyId, $periodKey);
        $lines = [];
        DB::beginTransaction();
        try {
            $before = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->max('id') ?? 0;
            if (! $closed) {
                $this->accrual->execute($companyId, $periodKey, contractsOfThePeriod: true);
            }
            $lines = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('id', '>', $before)
                ->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)->get(['employee_id', 'leave_type_id', 'credit'])->all();
        } finally {
            DB::rollBack();
        }
        $names = Employee::withoutCompanyScope()->where('company_id', $companyId)->whereIn('id', array_column($lines, 'employee_id'))->get()
            ->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)]);
        $types = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->pluck('name', 'id');

        return ['period_key' => $periodKey, 'status' => $row->status, 'period_closed' => $closed,
            'lines' => array_map(fn ($l) => ['employee_id' => $l->employee_id, 'name' => $names[$l->employee_id] ?? '', 'type' => $types[$l->leave_type_id] ?? '',
                'credit' => (int) $l->credit], $lines)];
    }

    /**
     * @param  'credit'|'acknowledge'  $decision
     */
    public function decide(int $companyId, string $periodKey, string $decision, string $reason, int $actorId): array
    {
        return DB::transaction(function () use ($companyId, $periodKey, $decision, $reason, $actorId) {
            $row = DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->where('period_key', $periodKey)->lockForUpdate()->first();
            if (! $row) {
                throw new \DomainException(__('leave.regularisation.unknown'));
            }
            if ($row->status !== 'pending') { // a double submission : the first decision stands, nothing written twice
                return ['period_key' => $periodKey, 'status' => $row->status, 'employees_credited' => (int) $row->employees_credited, 'already_decided' => true];
            }
            if ($decision === 'credit' && self::periodClosed($companyId, $periodKey)) {
                throw new \DomainException(__('leave.regularisation.period_closed'));
            }
            $n = $decision === 'credit' ? $this->accrual->execute($companyId, $periodKey, contractsOfThePeriod: true) : 0;
            $status = $decision === 'credit' ? 'credited' : 'acknowledged';
            DB::table('leave_accrual_regularisations')->where('id', $row->id)->update(['status' => $status, 'reason' => $reason,
                'employees_credited' => $n, 'decided_by' => $actorId, 'decided_at' => now(), 'updated_at' => now()]);
            app(AuditLogger::class)->logCompany(companyId: $companyId, action: 'leave_accrual.regularised', targetType: 'company', targetId: (string) $companyId,
                options: ['metadata' => ['category' => 'workforce.leave.accrual', 'period_key' => $periodKey, 'decision' => $status, 'reason' => $reason, 'employees_credited' => $n]]);

            return ['period_key' => $periodKey, 'status' => $status, 'employees_credited' => $n, 'already_decided' => false];
        });
    }

    /** A leave period already closed (C5 : carry-over / expiry posted for that year) can no longer receive a credit. */
    public static function periodClosed(int $companyId, string $periodKey): bool
    {
        return LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)
            ->where('idempotency_key', 'like', 'close:%:'.substr($periodKey, 0, 4))->exists();
    }

    private function row(int $companyId, string $periodKey): object
    {
        return DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->where('period_key', $periodKey)->first()
            ?? throw new \DomainException(__('leave.regularisation.unknown'));
    }
}
