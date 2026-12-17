<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Audit\AuditLogger;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * MF-2 (M-E J-03) — taking over the leave rights of a BACKDATED contract.
 *
 * A contract recorded after its start date missed the monthly accrual runs of its first months (each run credits the
 * month just over, for the contracts active at that moment). Those months are NEVER credited automatically nor
 * recomputed behind HR's back : they are shown « to take over », and HR decides explicitly — enter the days taken
 * over per leave type (e.g. from the previous employer's statement or the payslips), or record that there is nothing
 * to take over. The decision is written once (ledger adjustments + the contract's metadata) and audited.
 *
 * Months whose run had not yet happened when the contract was recorded are the normal run's business ; months the
 * company noted « to regularise » (module off, ADR-965.1) have their own HR flow and are left out here.
 */
class LeaveRightsTakeOver
{
    /** how far back a contract start is examined (months) */
    public const MAX_MONTHS = 36;

    private const META_KEY = 'leave_rights_takeover';

    /**
     * @return array{contract_id:int, start_date:string, from:string, to:string, months:list<string>, types:list<array{id:int, name:string}>}|null
     */
    public static function pending(Employee $employee): ?array
    {
        $company = \App\Core\Models\Company::query()->find($employee->company_id);
        if (! $company || ! ModuleGate::isActive($company, 'workforce_leave') || ! $employee->isSalaried()) {
            return null;
        }
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('is_current', true)->where('status', EmploymentContract::STATUS_ACTIVE)->first();
        if (! $contract || ! $contract->start_date || ! empty(($contract->metadata ?? [])[self::META_KEY])) {
            return null;
        }
        $types = LeaveType::withoutCompanyScope()->where('company_id', $employee->company_id)->enabled()
            ->where('accrual_mode', LeaveType::ACCRUAL_MONTHLY)->orderBy('id')->get(['id', 'name']);
        if ($types->isEmpty()) {
            return null;
        }

        $recorded = CarbonImmutable::parse($contract->created_at);
        $lastOver = CarbonImmutable::now()->startOfMonth()->subMonthNoOverflow();
        $month = CarbonImmutable::parse($contract->start_date)->startOfMonth();
        $floor = $lastOver->subMonthsNoOverflow(self::MAX_MONTHS - 1);
        $month = $month->lt($floor) ? $floor : $month;

        $credited = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)->whereIn('leave_type_id', $types->pluck('id'))->distinct()->pluck('period_key')->all();
        $companyGaps = \Illuminate\Support\Facades\DB::table('leave_accrual_regularisations')->where('company_id', $employee->company_id)->pluck('period_key')->all();

        $months = [];
        for (; $month->lte($lastOver); $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            // the month's run (the 1st of the next month) took place BEFORE the contract was recorded : it could not see it
            $ranBeforeRecorded = $month->addMonthNoOverflow()->startOfDay()->lt($recorded->startOfDay());
            if (! $ranBeforeRecorded || in_array($key, $credited, true) || in_array($key, $companyGaps, true)) {
                continue;
            }
            if ((LeaveAcquisitionFactor::forMonth($employee, $key)['factor'] ?? 0) <= 0) {
                continue; // nothing was to be acquired that month (suspension, not yet hired…)
            }
            $months[] = $key;
        }
        if ($months === []) {
            return null;
        }

        return [
            'contract_id' => (int) $contract->id,
            'start_date' => CarbonImmutable::parse($contract->start_date)->toDateString(),
            'from' => $months[0],
            'to' => end($months),
            'months' => $months,
            'types' => $types->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->name])->values()->all(),
        ];
    }

    /**
     * HR's explicit decision. $lines : leave_type_id => days taken over, in hundredths (0 or absent = nothing for that type).
     *
     * @param  array<int, int>  $lines
     * @return array{decision:string, credited:array<int,int>}
     */
    public static function decide(Employee $employee, array $lines, string $reason, int $actorId): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($employee, $lines, $reason, $actorId) {
            // LEAVE-LOCK-ORDER-01 — WorkforceLockOrder : employee → … → contract. The ledger insert below takes a shared
            // foreign-key lock on the employee row : locking the contract first deadlocked with a concurrent exit
            // (employee, then its contracts) — MySQL 1213 reproduced. The employee row is locked first.
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $employee->company_id, (int) $employee->id);
            $pending = self::pending($employee);
            if (! $pending) {
                throw new \DomainException(__('leave.takeover.nothing_pending'));
            }
            $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('id', $pending['contract_id'])->lockForUpdate()->firstOrFail();
            if (! empty(($contract->metadata ?? [])[self::META_KEY])) { // a double submission : the first decision stands
                throw new \DomainException(__('leave.takeover.nothing_pending'));
            }
            $allowed = array_column($pending['types'], 'id');
            $credited = [];
            foreach ($lines as $typeId => $amount) {
                $amount = (int) $amount;
                if ($amount <= 0) {
                    continue;
                }
                if (! in_array((int) $typeId, $allowed, true)) {
                    throw new \DomainException(__('leave.takeover.unknown_type'));
                }
                LeaveLedger::credit(companyId: (int) $employee->company_id, employeeId: (int) $employee->id, leaveTypeId: (int) $typeId, amount: $amount,
                    entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT, periodKey: now()->format('Y-m'), correlationId: (string) Str::uuid(),
                    description: 'Reprise des droits ('.$pending['from'].' → '.$pending['to'].') : '.$reason, actorType: 'user', actorId: $actorId,
                    metadata: ['source' => 'rights_takeover', 'contract_id' => $pending['contract_id'], 'months' => $pending['months']],
                    auditCategory: 'workforce.leave.adjustment');
                $credited[(int) $typeId] = $amount;
            }
            $decision = $credited === [] ? 'nothing' : 'credited';
            $contract->metadata = array_merge($contract->metadata ?? [], [self::META_KEY => [
                'decision' => $decision, 'credited' => $credited, 'months' => $pending['months'], 'reason' => $reason,
                'by' => $actorId, 'at' => now()->toIso8601String(),
            ]]);
            $contract->save();

            app(AuditLogger::class)->logCompany((int) $employee->company_id, 'workforce.leave.rights_taken_over', 'employee', (string) $employee->id, [
                'metadata' => ['category' => 'workforce.leave', 'contract_id' => $pending['contract_id'], 'months' => $pending['months'],
                    'decision' => $decision, 'credited' => $credited, 'reason' => $reason],
            ]);

            return ['decision' => $decision, 'credited' => $credited];
        });
    }
}
