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
            ->whereNotIn('leave_type_id', $known ?: [0])->distinct()->pluck('leave_type_id');
        foreach ($others as $typeId) {
            $usable = (int) ($cumulative((int) $typeId)['available'] ?? 0);
            if ($usable === 0) {
                continue;
            }
            $type = \App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', $companyId)->find($typeId, ['id', 'code', 'name']);
            $rows->push(['leave_type_id' => (int) $typeId, 'leave_type_code' => $type?->code, 'leave_type_name' => $type?->name, 'period_year' => $year,
                'accrued' => 0, 'reserved' => 0, 'consumed' => 0, 'adjusted' => 0, 'available' => 0, 'usable' => $usable, 'carried_over' => $usable, 'last_computed_at' => null]);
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
