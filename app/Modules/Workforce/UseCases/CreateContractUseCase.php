<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Support\Facades\DB;

class CreateContractUseCase
{
    public function execute(
        Employee $employee,
        string $contractType,
        string $workModelKey,
        string $startDate,
        ?float $weeklyHours = 35.00, // C2.1 : null for a days package
        ?string $endDate = null,
        ?string $probationEndDate = null,
        ?int $baseSalaryCents = null,
        ?string $currency = null, // CU (ADR-907) — null = the company's Market currency (was : 'EUR' for every Market)
        string $payFrequency = 'monthly',
        ?int $overtimeRateBps = null, // ADR-924 : no assumed rate — null = not established (an explicit value only)
        ?array $customComplianceRules = null,
        ?int $conventionCollectiveId = null,
        string $compensationType = 'monthly',
        ?int $hourlyRateCents = null,
        ?int $dailyRateCents = null,
        array $terms = [], // C2 (ADR-907) : time_basis, forfait_*, professional_category, classification_coefficient, classification, establishment_id
    ): EmploymentContract {
        $terms = self::normalizeTerms($workModelKey, $terms, (int) $employee->company_id);
        $currency ??= \App\Core\Markets\MarketCurrency::ofCompany((int) $employee->company_id);
        // ADR-826 : the work model is the source of truth ; an unknown model or a days-based package paid by the
        // hour is refused here (readable 422 via the controller), never converted silently.
        if (! in_array($workModelKey, EmploymentContract::WORK_MODELS, true)) {
            throw new \DomainException(__('contracts.unknown_work_model', ['key' => $workModelKey]));
        }
        if ($workModelKey === 'forfait_jours' && $compensationType === 'hourly') {
            throw new \DomainException(__('contracts.days_package_hourly'));
        }

        return DB::transaction(function () use (
            $employee, $contractType, $workModelKey, $startDate,
            $weeklyHours, $endDate, $probationEndDate,
            $baseSalaryCents, $currency, $payFrequency,
            $overtimeRateBps, $customComplianceRules, $conventionCollectiveId,
            $compensationType, $hourlyRateCents, $dailyRateCents, $terms,
        ) {
            // LOT G (ANO-016): forbid genuine period overlap with a non-terminated contract of the
            // same employee. Contiguous succession (e.g. CDD then CDI on non-overlapping dates) stays
            // allowed; two concurrent contracts covering the same date do not. Amendment (avenant)
            // versioning remains a deferred product arbitration (ADR-574) — overlapping on purpose is
            // intentionally refused here until that flow exists.
            $overlap = EmploymentContract::where('employee_id', $employee->id)
                ->whereNotIn('status', [EmploymentContract::STATUS_TERMINATED, EmploymentContract::STATUS_CANCELLED]) // ADR-773 : un brouillon abandonné ne bloque rien
                ->where(function ($q) use ($startDate, $endDate) {
                    // existing.start_date <= newEnd  (newEnd null = open-ended → no upper bound)
                    if ($endDate !== null) {
                        $q->whereDate('start_date', '<=', $endDate);
                    }
                    // AND (existing.end_date is null OR existing.end_date >= newStart)
                    $q->where(function ($q2) use ($startDate) {
                        $q2->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate);
                    });
                })
                ->exists();

            if ($overlap) {
                throw new \DomainException(__('contracts.overlap'));
            }

            // Deactivate previous current contract
            EmploymentContract::where('employee_id', $employee->id)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            $contract = EmploymentContract::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'contract_type' => $contractType,
                'work_model_key' => $workModelKey,
                'weekly_hours' => $workModelKey === 'forfait_jours' ? null : $weeklyHours,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'probation_end_date' => $probationEndDate,
                'status' => EmploymentContract::STATUS_DRAFT,
                'is_current' => true,
                'custom_compliance_rules' => $customComplianceRules,
                'convention_collective_id' => $conventionCollectiveId,
                'time_basis' => $terms['time_basis'], 'forfait_days' => $terms['forfait_days'], 'professional_category' => $terms['professional_category'],
                'classification_coefficient' => $terms['classification_coefficient'], 'establishment_id' => $terms['establishment_id'],
                'category_ref_id' => $terms['category_ref_id'], 'convention_exception_reason' => $conventionCollectiveId ? $terms['convention_exception_reason'] : null,
            ] + (\App\Core\System\SchemaGate::ready('forfaits') ? array_intersect_key($terms, array_flip(['forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period'])) : []) + [
                'metadata' => $terms['classification'] !== null ? ['classification' => $terms['classification']] : null,
            ]);

            // ADR-922 — the company's VALIDATED convention, translated into the contract : the trial period is prepared when the
            // text gives one duration, refused beyond its maximum ; the pay is refused below the minimum of the coefficient.
            // Unvalidated / other sub-sector / unknown population : no control applied and none claimed.
            $probationEndDate = self::conventionalControls($employee, $contract, $startDate, $probationEndDate, $compensationType, $baseSalaryCents, $hourlyRateCents, $weeklyHours);

            // Create initial compensation plan if any salary info provided
            $hasSalaryInfo = $baseSalaryCents !== null || $hourlyRateCents !== null || $dailyRateCents !== null || $compensationType === 'piece'; // Lot 1 : paid per act, no amount on the plan
            if ($hasSalaryInfo) {
                CompensationPlan::create([
                    'company_id' => $employee->company_id,
                    'contract_id' => $contract->id,
                    'compensation_type' => $compensationType,
                    'base_salary_cents' => $baseSalaryCents ?? 0,
                    'hourly_rate_cents' => $hourlyRateCents,
                    'daily_rate_cents' => $dailyRateCents,
                    'currency' => $currency,
                    'pay_frequency' => $payFrequency,
                    'overtime_rate_bps' => $overtimeRateBps ?? 0, // ADR-924 : 0 + « not established », never 25 % by default
                    'metadata' => CompensationPlan::overtimeRateMetadata($overtimeRateBps),
                    'effective_from' => $startDate,
                ]);
            }

            app(AuditLogger::class)->logCompany(
                companyId: $employee->company_id,
                action: 'contract.created',
                targetType: 'employment_contract',
                targetId: (string) $contract->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.contract',
                        'description' => "Contract {$contractType} created for {$employee->full_name}",
                    ],
                ],
            );

            return $contract;
        });
    }

    /**
     * C2 — one canonical value per term, consistent with the work model : a base (full / part time) only for an hourly
     * contract, a days cap only for a days package; an hours package keeps its volume in weekly_hours ; the establishment must
     * be one of the company's active establishments. No legal bound is checked here (no validated rule : C4).
     *
     * @return array{time_basis: ?string, forfait_days: ?int, professional_category: ?string, classification_coefficient: ?string, classification: ?string, establishment_id: ?int}
     */
    public static function normalizeTerms(string $workModelKey, array $terms, int $companyId): array
    {
        $str = fn ($k, $max) => isset($terms[$k]) && trim((string) $terms[$k]) !== '' ? mb_substr(trim((string) $terms[$k]), 0, $max) : null;
        $basis = $terms['time_basis'] ?? null;
        if ($basis !== null && ! in_array($basis, EmploymentContract::TIME_BASES, true)) {
            throw new \DomainException(__('contracts.unknown_time_basis'));
        }
        $est = isset($terms['establishment_id']) && $terms['establishment_id'] !== null ? (int) $terms['establishment_id'] : null;
        if ($est !== null && ! \App\Core\Workforce\Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('archived_at')->whereKey($est)->exists()) {
            throw new \DomainException(__('contracts.unknown_establishment'));
        }

        return [
            'time_basis' => $workModelKey === 'horaire' ? $basis : null,
            // Lot 4 — the contractual reference period / volume of a package (entered from the agreement, never a legal value)
            'forfait_reference_start' => $workModelKey === 'forfait_jours' && isset($terms['forfait_reference_start']) && preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', (string) $terms['forfait_reference_start']) ? $terms['forfait_reference_start'] : null,
            'forfait_hours_volume' => $workModelKey === 'forfait_heures' && isset($terms['forfait_hours_volume']) && is_numeric($terms['forfait_hours_volume']) ? (float) $terms['forfait_hours_volume'] : null,
            'forfait_hours_period' => $workModelKey === 'forfait_heures' && in_array($terms['forfait_hours_period'] ?? null, ['week', 'month', 'year'], true) ? $terms['forfait_hours_period'] : null,
            'forfait_days' => $workModelKey === 'forfait_jours' && isset($terms['forfait_days']) && $terms['forfait_days'] !== null ? (int) $terms['forfait_days'] : null,
            'professional_category' => $str('professional_category', 64),
            'classification_coefficient' => $str('classification_coefficient', 32),
            'classification' => $str('classification', 120),
            'establishment_id' => $est,
            'category_ref_id' => isset($terms['category_ref_id']) && $terms['category_ref_id'] !== null ? self::checkCategory((int) $terms['category_ref_id'], $companyId) : null,
            'convention_exception_reason' => $str('convention_exception_reason', 500),
        ];
    }

    /** C2.1 — a normalized category must be published (not archived) for the company's Market. */
    public static function checkCategory(int $id, int $companyId): int
    {
        $market = \App\Core\Models\Company::query()->whereKey($companyId)->value('market_key');
        if (! \App\Core\Workforce\ConventionCategory::query()->whereKey($id)->where('market_key', $market)->whereNull('archived_at')->exists()) {
            throw new \DomainException(__('contracts.unknown_category'));
        }

        return $id;
    }

    /** ADR-922 — trial period and minimum wage of the validated convention (single referential, at the start date) */
    private static function conventionalControls($employee, EmploymentContract $contract, string $startDate, ?string $probationEndDate, string $compensationType,
        ?int $baseSalaryCents, ?int $hourlyRateCents, ?float $weeklyHours): ?string
    {
        $company = \App\Core\Models\Company::find($employee->company_id);
        $params = app(\App\Modules\Workforce\Conventions\ConventionalParameters::class);
        $trial = $params->trialPeriod($company, $contract, $startDate);
        if ($trial['status'] === 'applicable' && $trial['max_end']) {
            if ($probationEndDate === null && $trial['default']) {
                $probationEndDate = $trial['max_end'];
                $contract->forceFill(['probation_end_date' => $probationEndDate, 'metadata' => array_merge((array) $contract->metadata, ['probation_from' => 'convention', 'probation_reference' => $trial['reference']])])->save();
            } elseif ($probationEndDate !== null && $probationEndDate > $trial['max_end']) {
                throw new \DomainException(__('contracts.trial_above_convention', ['date' => $trial['max_end'], 'reference' => $trial['reference']]));
            }
        }
        $min = $params->minimumWage($company, $contract, $contract->classification_coefficient, $startDate);
        if (($min['status'] ?? null) === 'applicable' && $min['cents']) {
            // compared per hour : the table's unit and the contract's hours, with the Market's legal week (data, never coded)
            $legal = \App\Modules\Workforce\Counting\CountingRules::hours(\App\Modules\Workforce\Counting\CountingRules::read($company, $contract, $startDate, 'weekly_hours_legal'));
            $hoursYear = fn (?float $weekly) => $weekly ? $weekly * 52 : null;
            $minHourly = match ($min['kind']) { 'hourly' => $min['cents'], 'monthly' => $legal ? $min['cents'] * 12 / $hoursYear($legal) : null, 'annual' => $legal ? $min['cents'] / $hoursYear($legal) : null, default => null };
            $paidHourly = $compensationType === 'hourly' ? $hourlyRateCents : ($compensationType === 'monthly' && $baseSalaryCents && $weeklyHours ? $baseSalaryCents * 12 / $hoursYear($weeklyHours) : null);
            if ($minHourly !== null && $paidHourly !== null && $paidHourly + 0.5 < $minHourly) {
                throw new \DomainException(__('contracts.below_conventional_minimum', ['coefficient' => $contract->classification_coefficient,
                    'minimum' => number_format($minHourly / 100, 2, ',', ' '), 'reference' => $min['reference']]));
            }
        }

        return $probationEndDate;
    }
}
