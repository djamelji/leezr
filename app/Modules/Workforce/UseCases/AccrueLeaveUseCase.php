<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Str;

class AccrueLeaveUseCase
{
    /**
     * Batch accrual operation for a company.
     *
     * For each active employee with an active contract:
     *   For each enabled leave type with accrual_mode=monthly:
     *     - Compute monthly accrual = floor(annual_entitlement_hundredths / 12)
     *     - Month 12 adjusts remainder = annual - (11 * monthly)
     *     - Idempotency_key: accrual:{employee_id}:{leave_type_id}:{period_key}
     *
     * @return int Number of employees processed
     */
    public function execute(int $companyId, string $periodKey, ?int $onlyTypeId = null): int
    {
        // Parse period_key to determine month number
        $parts = explode('-', $periodKey);

        if (count($parts) !== 2) {
            throw new \DomainException(__('workforce_errors.invalid_period_key_format_expected_yyyy_mm', ['p1' => $periodKey]));
        }

        $month = (int) $parts[1];

        if ($month < 1 || $month > 12) {
            throw new \DomainException(__('workforce_errors.invalid_month_in_period_key', ['p1' => $month]));
        }
        self::assertAccruable($companyId, $periodKey);
        // ADR-965.3 — a month missed while the module was off belongs to the HR regularisation (credit or acknowledge) :
        // the monthly accrual never credits it behind HR's back (e.g. a manual « leave:accrue --period »)
        if (self::handedToHr($companyId, $periodKey)) {
            throw new \DomainException(__('leave.regularisation.handed_to_hr', ['period' => $periodKey]));
        }

        // Get all enabled leave types with monthly accrual for this company
        $leaveTypes = LeaveType::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->enabled()
            ->where('accrual_mode', LeaveType::ACCRUAL_MONTHLY)
            ->when($onlyTypeId, fn ($q) => $q->whereKey($onlyTypeId))
            ->get();

        if ($leaveTypes->isEmpty()) {
            return 0;
        }

        // Get all active employees with active current contracts
        $employees = Employee::withoutCompanyScope()
            ->where('company_id', $companyId)
            // ADR-959.5 — acquisition follows the ACTIVE contract, not the administrative file : a hire whose file is not
            // finalised (« inactive ») and a person on leave acquire their days ; the month factor (entry date) applies
            ->whereIn('status', [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_INACTIVE])
            ->whereHas('currentContract', function ($q) {
                $q->where('status', EmploymentContract::STATUS_ACTIVE);
            })
            ->get();
        // C5 — an exit INSIDE the month still acquires its covered days (the contract ended this month)
        $monthStart = $periodKey.'-01';
        $monthEnd = \Carbon\Carbon::parse($monthStart)->endOfMonth()->toDateString();
        $leavers = Employee::withoutCompanyScope()->where('company_id', $companyId)->whereNotIn('id', $employees->pluck('id'))
            ->whereIn('id', EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('status', EmploymentContract::STATUS_TERMINATED)
                ->whereBetween('end_date', [$monthStart, $monthEnd])->select('employee_id'))->get();
        // ADR-910 R6 (GA-19) — paid leave is acquired by SALARIED people only (never an independent, never a status to confirm)
        $employees = $employees->concat($leavers)->filter(fn (Employee $e) => $e->isSalaried())->values();

        return $this->accrueAll($companyId, $employees, $leaveTypes, $periodKey, $month);
    }

    /** ADR-965.3 — the month is noted for HR regularisation (pending, credited or acknowledged). */
    public static function handedToHr(int $companyId, string $periodKey): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('leave_accrual_regularisations')
            && \Illuminate\Support\Facades\DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->where('period_key', $periodKey)->exists();
    }

    /**
     * ADR-965.3 — what the monthly accrual WOULD credit for a past month, for the people under contract DURING that month
     * (active, suspended or since terminated), by the same rules (month factor, paid-leave rule, legacy figure). Pure
     * computation : nothing is written, no event, no audit. A line whose idempotent key is already in the ledger is
     * marked « already » (credited by another path) and is never credited again.
     *
     * @return list<array{employee_id:int, leave_type_id:int, amount:int, key:string, description:string, metadata:?array, already:bool}>
     */
    public function regularisationPlan(int $companyId, string $periodKey): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodKey)) {
            throw new \DomainException(__('workforce_errors.invalid_period_key_format_expected_yyyy_mm', ['p1' => $periodKey]));
        }
        self::assertAccruable($companyId, $periodKey, checkOrder: false);
        $month = (int) substr($periodKey, 5, 2);
        $leaveTypes = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->enabled()
            ->where('accrual_mode', LeaveType::ACCRUAL_MONTHLY)->orderBy('id')->get();
        $from = $periodKey.'-01';
        $to = \Carbon\Carbon::parse($from)->endOfMonth()->toDateString();
        $employees = Employee::withoutCompanyScope()->where('company_id', $companyId)
            ->whereIn('id', EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)
                ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED, EmploymentContract::STATUS_TERMINATED])
                ->whereDate('start_date', '<=', $to)->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from))->select('employee_id'))
            ->orderBy('id')->get()->filter(fn (Employee $e) => $e->isSalaried())->values();
        $lines = [];
        foreach ($employees as $employee) {
            $f = \App\Modules\Workforce\Leave\LeaveAcquisitionFactor::forMonth($employee, $periodKey);
            foreach ($this->planEmployee($companyId, $employee->id, $leaveTypes, $periodKey, $month, $f['factor'], $f) as $l) {
                $lines[] = $l + ['already' => LeaveLedgerEntry::withoutCompanyScope()->where('idempotency_key', $l['key'])->exists()];
            }
        }

        return $lines;
    }

    /** ADR-965.3 — writes the given plan lines into the ledger (same keys as the monthly accrual), by an HR actor. */
    public function creditPlan(int $companyId, string $periodKey, array $lines, int $actorId, string $reason): int
    {
        $people = [];
        foreach ($lines as $l) {
            if ($l['already']) {
                continue;
            }
            LeaveLedger::credit(companyId: $companyId, employeeId: $l['employee_id'], leaveTypeId: $l['leave_type_id'], amount: $l['amount'],
                entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: $periodKey, correlationId: (string) Str::uuid(), idempotencyKey: $l['key'],
                description: $l['description'].' — HR regularisation: '.$reason, actorType: 'user', actorId: $actorId, metadata: $l['metadata'],
                auditCategory: 'workforce.leave.accrual');
            $people[$l['employee_id']] = true;
        }

        return count($people);
    }

    private function accrueAll(int $companyId, $employees, $leaveTypes, string $periodKey, int $month): int
    {
        $processedCount = 0;

        foreach ($employees as $employee) {
            // C5 : entry / exit inside the month and validated suspensions (never a full month by default)
            $f = \App\Modules\Workforce\Leave\LeaveAcquisitionFactor::forMonth($employee, $periodKey);
            if ($this->accrueEmployee($companyId, $employee->id, $leaveTypes, $periodKey, $month, $f['factor'], $f)) {
                $processedCount++;
            }
        }

        app(AuditLogger::class)->logCompany(
            companyId: $companyId,
            action: 'leave_accrual.batch_completed',
            targetType: 'company',
            targetId: (string) $companyId,
            options: [
                'metadata' => [
                    'category' => 'workforce.leave.accrual',
                    'period_key' => $periodKey,
                    'employees_processed' => $processedCount,
                    'leave_types_count' => $leaveTypes->count(),
                ],
            ],
        );

        return $processedCount;
    }

    /**
     * ADR-959.7 — a type just configured with a start month in the past : its OWN over months are credited, month by month,
     * with the same idempotent keys (no double, no other type touched) ; the running month stays a projection.
     */
    public function catchUpType(LeaveType $type): int
    {
        $from = $type->metadata['acquisition']['from'] ?? null;
        if (($type->metadata['acquisition']['status'] ?? null) !== 'configured' || ! $from) {
            return 0;
        }
        $n = 0;
        for ($m = \Carbon\Carbon::parse($from.'-01'); $m->format('Y-m') < now()->format('Y-m'); $m->addMonthNoOverflow()) {
            $n += $this->execute((int) $type->company_id, $m->format('Y-m'), (int) $type->id);
        }

        return $n;
    }

    /**
     * W-HR-UX-5 (P3) — accrual pour UN salarié (déclenché à l'embauche = activation du 1er contrat),
     * afin qu'il dispose immédiatement de la part du mois courant sans attendre le batch mensuel.
     *
     * Réutilise EXACTEMENT la même idempotency_key que le batch (`accrual:{emp}:{type}:{period}`) :
     * quand le batch mensuel passera, il ne re-créditera pas ce salarié pour ce mois → aucun double.
     * Ne crédite QUE les types avec une règle d'accrual configurée (accrual_mode=monthly, entitlement>0).
     *
     * @return bool true si au moins un crédit a été posé
     */
    public function executeForEmployee(int $companyId, int $employeeId, string $periodKey): bool
    {
        $parts = explode('-', $periodKey);
        if (count($parts) !== 2) {
            throw new \DomainException(__('workforce_errors.invalid_period_key_format_expected_yyyy_mm', ['p1' => $periodKey]));
        }
        $month = (int) $parts[1];
        if ($month < 1 || $month > 12) {
            throw new \DomainException(__('workforce_errors.invalid_month_in_period_key', ['p1' => $month]));
        }
        self::assertAccruable($companyId, $periodKey, checkOrder: false);

        $leaveTypes = LeaveType::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->enabled()
            ->where('accrual_mode', LeaveType::ACCRUAL_MONTHLY)
            ->get();

        if ($leaveTypes->isEmpty()) {
            return false;
        }

        // Prorata temporis du mois (entrée, sortie, suspensions validées) — C5 : même calcul que le batch.
        $employee = Employee::withoutCompanyScope()->find($employeeId);
        if ($employee && ! $employee->isSalaried()) { // ADR-910 R6
            return false;
        }
        $f = $employee ? \App\Modules\Workforce\Leave\LeaveAcquisitionFactor::forMonth($employee, $periodKey) : ['factor' => 1.0];
        $factor = $f['factor'];

        return $this->accrueEmployee($companyId, $employeeId, $leaveTypes, $periodKey, $month, $factor, $f);
    }

    /**
     * ADR-926 — one month of a paid-leave type with a setup : (covered − suspended − reduced days) / days of the month of
     * the monthly right, + the reduced days at their reduced rate, capped over the legal reference period (from its
     * validated start, else 1 June). Rounded per month to the hundredth ; the basis of the computation is kept on the entry.
     *
     * @return array{0: int, 1: array}
     */
    private function paidLeaveAmount(LeaveType $type, array $setup, int $companyId, int $employeeId, string $periodKey, array $basis): array
    {
        $company = \App\Core\Models\Company::find($companyId);
        $end = \Carbon\Carbon::parse($periodKey.'-01')->endOfMonth()->toDateString();
        $contract = isset($basis['contract_id']) ? EmploymentContract::withoutGlobalScopes()->find($basis['contract_id']) : null;
        $ent = \App\Modules\Workforce\Leave\PaidLeaveRules::annualHundredths($type, $company, $contract, $end);
        $monthly = $ent['hundredths'] / 12;
        $dim = max(1, (int) ($basis['days_in_month'] ?? 30));
        $reducedDays = (int) collect($basis['reduced'] ?? [])->sum('days');
        $normalDays = max(0, (int) ($basis['covered_days'] ?? $dim) - (int) ($basis['suspended_days'] ?? 0) - $reducedDays);
        $exact = $monthly * $normalDays / $dim; // hundredths, NOT rounded
        $reducedExact = 0.0;
        $workDays = \App\Modules\Workforce\Leave\PaidLeaveRules::workDays($company, $contract);
        $start = \App\Modules\Workforce\Leave\LeaveReferencePeriod::startFor($company, $contract, $end);
        // ADR-926.1 — the period's previous accruals of this type : their EXACT amounts and what was credited
        $prior = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('employee_id', $employeeId)->where('leave_type_id', $type->id)
            ->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)->where('period_key', '>=', substr($start, 0, 7))->where('period_key', '<', $periodKey)->get();
        $prior = $prior->filter(fn ($e) => isset(($e->metadata ?? [])['paid_leave']));
        foreach ((array) ($basis['reduced'] ?? []) as $r) {
            $part = \App\Modules\Workforce\Leave\PaidLeaveRules::reducedMonthlyHundredths($r['spec'], $setup['basis'], $workDays) * $r['days'] / $dim;
            if (isset($r['spec']['reference_period_cap'])) {
                $cap = \App\Modules\Workforce\Leave\PaidLeaveRules::toBasis((float) $r['spec']['reference_period_cap'], (string) ($r['spec']['basis'] ?? 'ouvrables'), $setup['basis'], $workDays) * 100;
                $already = (float) $prior->sum(fn ($e) => (float) ($e->metadata['paid_leave']['reduced_exact'] ?? $e->metadata['paid_leave']['reduced_hundredths'] ?? 0));
                $part = max(0.0, min($part, $cap - $already));
            }
            $reducedExact += $part;
        }
        // credited = the rounded CUMULATIVE exact acquisition minus what was already credited : no drift (25 ouvrés over 12
        // months = 25.00, never 25.08) ; the legal rounding up to a whole day happens ONCE, at the period's closing (L3141-7)
        $priorExact = (float) $prior->sum(fn ($e) => (float) ($e->metadata['paid_leave']['exact'] ?? $e->credit));
        $priorCredited = (int) $prior->sum('credit');
        $credit = (int) round($priorExact + $exact + $reducedExact) - $priorCredited;

        return [max(0, $credit), ['paid_leave' => ['basis' => $setup['basis'], 'origin' => $ent['origin'], 'annual_hundredths' => $ent['hundredths'],
            'below_rule' => $ent['below_rule'] ?? false, 'rule' => isset($ent['rule']) ? array_intersect_key($ent['rule'], array_flip(['layer', 'basis', 'annual_days', 'reference', 'effective_from'])) : null,
            'normal_days' => $normalDays, 'reduced_days' => $reducedDays, 'reduced_hundredths' => (int) round($reducedExact), 'reduced_exact' => round($reducedExact, 6),
            'exact' => round($exact + $reducedExact, 6), 'period_start' => $start, 'days_in_month' => $dim]]];
    }

    /**
     * ADR-910 R5 (GA-18) — a month is ACQUIRED once it is over : a current or future month is a projection, never a credit
     * (the screens show it apart as « being acquired ») ; months are credited in order — the next month after the last
     * one credited for the company, or any earlier month (idempotent re-run, a gap filled) — never with a gap.
     */
    /**
     * ADR-965.3 — the last month RECORDED for the company : accrued in the ledger, or noted for regularisation (pending,
     * credited or acknowledged by HR). A month noted pending keeps the chronology without inventing a credit.
     */
    public static function lastRecordedPeriod(int $companyId): ?string
    {
        $accrued = LeaveLedgerEntry::withoutCompanyScope()->where('company_id', $companyId)->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)->max('period_key');
        $noted = \Illuminate\Support\Facades\Schema::hasTable('leave_accrual_regularisations')
            ? \Illuminate\Support\Facades\DB::table('leave_accrual_regularisations')->where('company_id', $companyId)->max('period_key') : null;

        return max((string) $accrued, (string) $noted) ?: null;
    }

    /** ADR-965.1 — the first month NOT recorded before $periodKey (a gap), or null when $periodKey follows in order. */
    public static function gapBefore(int $companyId, string $periodKey): ?string
    {
        $last = self::lastRecordedPeriod($companyId);
        $next = $last ? \Carbon\Carbon::parse($last.'-01')->addMonthNoOverflow()->format('Y-m') : null;

        return $next !== null && $periodKey > $next ? $next : null;
    }

    public static function assertAccruable(int $companyId, string $periodKey, bool $checkOrder = true): void
    {
        $current = now()->format('Y-m');
        if ($periodKey >= $current) {
            throw new \DomainException(__('leave.accrual_not_over', ['period' => $periodKey, 'last' => now()->subMonthNoOverflow()->format('Y-m')]));
        }
        if (! $checkOrder) {
            return;
        }
        $last = self::lastRecordedPeriod($companyId);
        $next = $last ? \Carbon\Carbon::parse($last.'-01')->addMonthNoOverflow()->format('Y-m') : null;
        if ($next !== null && $periodKey > $next) {
            throw new \DomainException(__('leave.accrual_gap', ['period' => $periodKey, 'next' => $next]));
        }
    }

    /**
     * Crédite la part mensuelle de chaque type d'accrual mensuel pour un salarié donné. Idempotent.
     *
     * @param  \Illuminate\Support\Collection<int,LeaveType>  $leaveTypes
     * @param  float  $prorationFactor  1.0 = mois complet (batch) ; < 1.0 = prorata du mois d'embauche.
     */
    private function accrueEmployee(int $companyId, int $employeeId, $leaveTypes, string $periodKey, int $month, float $prorationFactor = 1.0, array $basis = []): bool
    {
        $accrued = false;
        foreach ($this->planEmployee($companyId, $employeeId, $leaveTypes, $periodKey, $month, $prorationFactor, $basis) as $l) {
            LeaveLedger::credit(
                companyId: $companyId,
                employeeId: $employeeId,
                leaveTypeId: $l['leave_type_id'],
                amount: $l['amount'],
                entryType: LeaveLedgerEntry::TYPE_ACCRUAL,
                periodKey: $periodKey,
                correlationId: (string) Str::uuid(),
                idempotencyKey: $l['key'],
                description: $l['description'],
                actorType: 'system',
                metadata: $l['metadata'],
                auditCategory: 'workforce.leave.accrual',
            );
            $accrued = true;
        }

        return $accrued;
    }

    /**
     * The monthly share of each monthly-accrual type for one employee — computed, never written (ADR-965.3 : the HR
     * preview and the credit use this same computation).
     *
     * @return list<array{employee_id:int, leave_type_id:int, amount:int, key:string, description:string, metadata:?array}>
     */
    private function planEmployee(int $companyId, int $employeeId, $leaveTypes, string $periodKey, int $month, float $prorationFactor = 1.0, array $basis = []): array
    {
        $lines = [];

        foreach ($leaveTypes as $leaveType) {
            // ADR-959.6 — a non-statutory type acquires only once the Company configured it, from that month
            $acq = (array) (($leaveType->metadata ?? [])['acquisition'] ?? []);
            if (($acq['status'] ?? null) === 'to_configure' || (($acq['from'] ?? null) && $periodKey < $acq['from'])) {
                continue;
            }

            // ADR-926 — a paid-leave type with a setup acquires by the RULE at the month's end (inherited : a newly validated
            // rule applies by itself from its date ; own : never below it), in its basis ; reduced-rate days (sickness) acquire
            // their reduced share within the reference-period cap. A legacy type keeps its own figure, unchanged.
            $setup = \App\Modules\Workforce\Leave\PaidLeaveRules::setup($leaveType);
            $meta = null;
            if ($setup) {
                [$amount, $meta] = $this->paidLeaveAmount($leaveType, $setup, $companyId, $employeeId, $periodKey, $basis);
            } else {
                $annual = $leaveType->annual_entitlement_hundredths;
                $monthly = (int) floor($annual / 12);
                $base = $month === 12 ? $annual - (11 * $monthly) : $monthly;
                $amount = (int) round($base * $prorationFactor);
            }

            if ($amount <= 0) {
                continue;
            }

            $prorated = $prorationFactor < 1.0;
            $lines[] = [
                'employee_id' => $employeeId,
                'leave_type_id' => $leaveType->id,
                'amount' => (int) $amount,
                'key' => "accrual:{$employeeId}:{$leaveType->id}:{$periodKey}",
                'description' => ($prorated ? 'Pro-rata accrual' : 'Monthly accrual')." for {$leaveType->code} — period {$periodKey}"
                    .($basis ? " — {$basis['covered_days']}/{$basis['days_in_month']} days covered, {$basis['suspended_days']} suspended (suspension rule: {$basis['suspension']})" : ''),
                'metadata' => $meta,
            ];
        }

        return $lines;
    }
}
