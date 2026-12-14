<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\LeaveBalanceCache;
use App\Core\Workforce\Services\LeaveLedger;

class LeaveBalanceReadModel
{
    /**
     * Get balance breakdown for a single employee, all leave types.
     * Uses cache with self-healing from ledger.
     */
    public static function forEmployee(int $companyId, int $employeeId, ?int $year = null): array
    {
        $year ??= (int) now()->format('Y');

        $caches = LeaveBalanceCache::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('period_year', $year)
            // ADR-910 R3 (GA-16) — an absence type WITHOUT balance (sickness, accident, authorized…) is never a counter :
            // its taken days are not a « balance » (they read −2, −3 « available »)
            ->whereHas('leaveType', fn ($q) => $q->where('accrual_mode', '!=', \App\Core\Workforce\LeaveType::ACCRUAL_NONE))
            ->with('leaveType:id,code,name')
            ->get();

        // ADR-897 (Lot 6) — beside the YEARLY view (unchanged), what a request really checks : the CUMULATIVE balance
        // (`usable`), and what comes from previous years (`carried_over` = usable − this year's net). Read from the same
        // ledger, no second accounting ; no expiry is computed (carry-over settings are not applied, lot 5.1 §3).
        $cumulative = fn (int $typeId) => LeaveLedger::computeBalance($companyId, $employeeId, $typeId);
        $rows = $caches->map(function (LeaveBalanceCache $cache) use ($cumulative) {
            $usable = (int) ($cumulative($cache->leave_type_id)['available'] ?? 0);

            return [
                'leave_type_id' => $cache->leave_type_id,
                'leave_type_code' => $cache->leaveType?->code,
                'leave_type_name' => $cache->leaveType?->name,
                'period_year' => $cache->period_year,
                'accrued' => $cache->cached_accrued,
                'reserved' => $cache->cached_reserved,
                'consumed' => $cache->cached_consumed,
                'adjusted' => $cache->cached_adjusted,
                'available' => $cache->cached_available,
                'usable' => $usable,
                'carried_over' => $usable - (int) $cache->cached_available,
                'last_computed_at' => $cache->last_computed_at?->toIso8601String(),
            ];
        });
        // a type with a balance left from a previous year but no movement this year is still shown (usable)
        $known = $caches->pluck('leave_type_id')->all();
        $others = \App\Core\Workforce\LeaveLedgerEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereNotIn('leave_type_id', $known ?: [0])
            // ADR-946 — the same rule as above : a type WITHOUT balance (unpaid, sickness…) is never a carried-over counter ;
            // its taken days are ledger movements, not a negative « available » (it read « −1 j disponibles »)
            ->whereHas('leaveType', fn ($q) => $q->withoutGlobalScopes()->where('accrual_mode', '!=', \App\Core\Workforce\LeaveType::ACCRUAL_NONE))
            ->distinct()->pluck('leave_type_id');
        foreach ($others as $typeId) {
            $usable = (int) ($cumulative((int) $typeId)['available'] ?? 0);
            if ($usable === 0) {
                continue;
            }
            $type = \App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', $companyId)->find($typeId, ['id', 'code', 'name']);
            $rows->push(['leave_type_id' => (int) $typeId, 'leave_type_code' => $type?->code, 'leave_type_name' => $type?->name, 'period_year' => $year,
                'accrued' => 0, 'reserved' => 0, 'consumed' => 0, 'adjusted' => 0, 'available' => 0, 'usable' => $usable, 'carried_over' => $usable, 'last_computed_at' => null]);
        }

        // ADR-910 R5 (GA-18) — the RUNNING month is being acquired : a PROJECTION (monthly share × the month's coverage of
        // the contract, entry / exit / validated suspensions), shown apart, never added to the acquired nor the usable
        if ($year === (int) now()->format('Y')) {
            $employee = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $companyId)->find($employeeId);
            $types = \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $companyId)->enabled()->where('accrual_mode', \App\Core\Workforce\LeaveType::ACCRUAL_MONTHLY)->get();
            $month = now()->format('Y-m');
            // MF-2 (J-03) — no contract of employment covering the month : nothing is shown « being acquired » (a projection
            // is never a right the person does not have) ; the accrual engine itself is unchanged
            $contracted = $employee && \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
                ->whereIn('status', [\App\Core\Workforce\EmploymentContract::STATUS_ACTIVE, \App\Core\Workforce\EmploymentContract::STATUS_SUSPENDED])
                ->whereDate('start_date', '<=', now()->endOfMonth()->toDateString())->exists();
            $f = $contracted && $employee->isSalaried() && $types->isNotEmpty() ? \App\Modules\Workforce\Leave\LeaveAcquisitionFactor::forMonth($employee, $month)['factor'] : 0; // R6 : salaried only
            foreach ($types as $t) {
                $base = (int) floor($t->annual_entitlement_hundredths / 12);
                $base = (int) now()->format('n') === 12 ? $t->annual_entitlement_hundredths - 11 * $base : $base;
                $projection = (int) round($base * $f);
                if ($projection <= 0) {
                    continue;
                }
                $i = $rows->search(fn ($r) => (int) $r['leave_type_id'] === (int) $t->id);
                if ($i === false) {
                    $rows->push(['leave_type_id' => (int) $t->id, 'leave_type_code' => $t->code, 'leave_type_name' => $t->name, 'period_year' => $year,
                        'accrued' => 0, 'reserved' => 0, 'consumed' => 0, 'adjusted' => 0, 'available' => 0, 'usable' => 0, 'carried_over' => 0, 'last_computed_at' => null,
                        'being_acquired' => $projection, 'being_acquired_month' => $month]);
                } else {
                    $rows->put($i, $rows->get($i) + ['being_acquired' => $projection, 'being_acquired_month' => $month]);
                }
            }
        }

        return $rows->values()->toArray();
    }

    /**
     * Compute exact balance from ledger (source of truth) for one leave type.
     * Pure read-only — cache healing is delegated to LeaveBalanceCacheHealer.
     */
    public static function computeBalance(int $companyId, int $employeeId, int $leaveTypeId, ?int $year = null): array
    {
        $year ??= (int) now()->format('Y');

        return LeaveLedger::computeBalance($companyId, $employeeId, $leaveTypeId, $year);
    }

    /**
     * Get all employee balances for a company (dashboard view).
     */
    public static function forCompany(int $companyId, ?int $year = null, ?int $leaveTypeId = null): array
    {
        $year ??= (int) now()->format('Y');

        $query = LeaveBalanceCache::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->where('period_year', $year)
            ->whereHas('leaveType', fn ($q) => $q->where('accrual_mode', '!=', \App\Core\Workforce\LeaveType::ACCRUAL_NONE)) // ADR-910 R3 (GA-16)
            ->with(['employee:id,first_name,last_name,employee_number', 'leaveType:id,code,name']);

        if ($leaveTypeId) {
            $query->where('leave_type_id', $leaveTypeId);
        }

        return $query->get()->map(fn (LeaveBalanceCache $cache) => [
            'employee_id' => $cache->employee_id,
            'employee_name' => $cache->employee ? "{$cache->employee->first_name} {$cache->employee->last_name}" : null,
            'employee_number' => $cache->employee?->employee_number,
            'leave_type_id' => $cache->leave_type_id,
            'leave_type_code' => $cache->leaveType?->code,
            'leave_type_name' => $cache->leaveType?->name,
            'accrued' => $cache->cached_accrued,
            'reserved' => $cache->cached_reserved,
            'consumed' => $cache->cached_consumed,
            'adjusted' => $cache->cached_adjusted,
            'available' => $cache->cached_available,
        ])->toArray();
    }
}
