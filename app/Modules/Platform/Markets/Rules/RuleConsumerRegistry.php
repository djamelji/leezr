<?php

namespace App\Modules\Platform\Markets\Rules;

/**
 * ADR-958.1 — DECLARED map « rule → engine that reads it → product function → effect ».
 * Used only to order and explain the legal review (what a validation unlocks) ; it is never a second rule engine and never
 * grants anything. A rule absent from this map has an UNKNOWN coverage (shown as such, never treated as harmless).
 * Kept honest by `Adr958RuleConsumerRegistryTest` : every key declared for a consumer is read in that consumer's source, and
 * every defined rule key (RuleDefinitionRegistry) present in a covered consumer's source is declared for it.
 *
 * Keys : « domain.rule_key » ; a trailing « * » is a prefix ; « @feature » overrides the consumer's function for that key ;
 * the domain « convention » declares a key only conventions use. A convention provision matches on its rule key (conventions
 * restate the same keys) — domain ignored.
 */
final class RuleConsumerRegistry
{
    /** Review priority of a function : 1 = reliable calculations (leave, minimum wage, official payroll), 2 = operational controls, 3 = other needed, 4 = documentary. */
    public const FEATURE_TIER = [
        'leave' => 1, 'minimum_wage' => 1, 'payroll_official' => 1,
        'planning' => 2, 'time_tracking' => 2,
        'overtime' => 3, 'contract' => 3, 'exit' => 3, 'absences' => 3,
        'configuration' => 4,
    ];

    public const EFFECTS = ['control', 'calculation', 'blocking', 'information'];

    /** consumer class => [feature, effect, required, keys] */
    public const CONSUMERS = [
        \App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine::class => ['feature' => 'planning', 'effect' => 'control', 'required' => true, 'keys' => [
            'workforce.daily_hours_max', 'workforce.weekly_hours_max', 'workforce.weekly_hours_avg_max', 'workforce.work_days_week_max', 'workforce.consecutive_work_days_max',
            'workforce.night_daily_hours_max', 'workforce.sunday_rest', 'workforce.holiday_may_first_off', 'workforce.weekly_reference_period',
            'convention.daily_rest_min_hours', 'convention.weekly_rest_min_hours']],
        \App\Core\Workforce\Services\WorkforceRuleResolver::class => ['feature' => 'planning', 'effect' => 'control', 'required' => true, 'keys' => [
            'workforce.daily_hours_max', 'workforce.weekly_hours_max', 'workforce.weekly_hours_avg_max', 'workforce.work_days_week_max', 'workforce.consecutive_work_days_max',
            'workforce.rest_daily_min', 'workforce.rest_weekly_min', 'workforce.break_after_hours', 'workforce.night_work_window', 'workforce.weekly_hours_legal',
            'convention.daily_rest_min_hours', 'convention.weekly_rest_min_hours']],
        \App\Modules\Workforce\Services\WorkTimeComplianceChecker::class => ['feature' => 'time_tracking', 'effect' => 'control', 'required' => true, 'keys' => [
            'workforce.daily_hours_max', 'workforce.weekly_hours_max', 'workforce.weekly_reference_period']],
        \App\Modules\Workforce\Time\Policies\TimePolicyResolver::class => ['feature' => 'time_tracking', 'effect' => 'control', 'required' => false, 'keys' => [
            'workforce_time.time.geo_retention', 'workforce_time.time.days_counting', 'workforce_time.time.mode_c_substitutes']],
        \App\Modules\Workforce\Time\Tracking\ForfaitDaysCounter::class => ['feature' => 'time_tracking', 'effect' => 'information', 'required' => false, 'keys' => [
            'workforce_time.time.forfait_review_frequency']],
        \App\Modules\Workforce\Counting\TimeCountingEngine::class => ['feature' => 'overtime', 'effect' => 'calculation', 'required' => true, 'keys' => [
            'workforce.weekly_hours_legal', 'workforce.weekly_reference_period', 'workforce.overtime_scale', 'workforce.complementary_hours_scale',
            'workforce.night_work_premium', 'workforce.sunday_work_premium', 'workforce.holiday_work_premium']],
        \App\Modules\Workforce\Counting\CountingRules::class => ['feature' => 'overtime', 'effect' => 'calculation', 'required' => true, 'keys' => ['convention.overtime_premium', 'workforce.weekly_hours_legal', 'workforce.overtime_scale']],
        \App\Modules\Workforce\Payroll\OvertimeQuota::class => ['feature' => 'overtime', 'effect' => 'calculation', 'required' => true, 'keys' => [
            'workforce.overtime_annual_quota', 'workforce.overtime_compensatory_rest']],
        \App\Modules\Workforce\Leave\PaidLeaveRules::class => ['feature' => 'leave', 'effect' => 'calculation', 'required' => true, 'keys' => ['workforce.annual_leave_days', 'convention.annual_leave']],
        \App\Modules\Workforce\Leave\PaidLeaveAcquisitionClosing::class => ['feature' => 'leave', 'effect' => 'calculation', 'required' => true, 'keys' => [
            'workforce.leave_reference_period', 'workforce.leave_rounding']],
        \App\Modules\Workforce\Leave\LeaveAcquisitionFactor::class => ['feature' => 'leave', 'effect' => 'calculation', 'required' => true, 'keys' => ['workforce.leave_accrual_suspension']],
        \App\Modules\Workforce\Leave\LeavePeriodClosingService::class => ['feature' => 'leave', 'effect' => 'calculation', 'required' => true, 'keys' => [
            'workforce.leave_reference_period', 'workforce.leave_carry_over']],
        \App\Modules\Workforce\Compliance\ContractCompliance::class => ['feature' => 'minimum_wage', 'effect' => 'control', 'required' => true, 'keys' => [
            'workforce.min_wage_hourly_cents', 'workforce.weekly_hours_legal', 'workforce.part_time_min_weekly_hours@contract', 'workforce.forfait_days_max@contract']],
        \App\Modules\Workforce\Conventions\ConventionalParameters::class => ['feature' => 'minimum_wage', 'effect' => 'control', 'required' => true, 'keys' => [
            'workforce_payroll.salary_minimum*', 'convention.trial_period@contract', 'convention.notice_period@exit', 'convention.exceptional_leave@absences']],
        \App\Modules\Workforce\Compliance\NoticeControl::class => ['feature' => 'exit', 'effect' => 'control', 'required' => true, 'keys' => ['workforce.dismissal_notice_min']],
        \App\Modules\Workforce\Departures\Settlement\ExitSettlementEngine::class => ['feature' => 'exit', 'effect' => 'calculation', 'required' => true, 'keys' => [
            'workforce.leave_reference_period', 'workforce.overtime_annual_quota']],
        \App\Modules\Workforce\Absences\AbsenceFileService::class => ['feature' => 'absences', 'effect' => 'control', 'required' => false, 'keys' => [
            'workforce.absence_category_floor', 'workforce.stoppage_formality_delays']],
        \App\Core\Workforce\Services\PayrollRuleResolver::class => ['feature' => 'payroll_official', 'effect' => 'blocking', 'required' => true, 'keys' => [
            'workforce_payroll.contribution_*', 'workforce_payroll.plafond_ss_monthly_cents', 'workforce_payroll.csg_base_multiplier',
            'workforce_payroll.smic_horaire_cents', 'workforce_payroll.rgdu_coefficient_t', 'workforce_payroll.rgdu_eligible_codes']],
        \App\Modules\Workforce\Conventions\ReferenceConfiguration::class => ['feature' => 'configuration', 'effect' => 'information', 'required' => false, 'keys' => [
            'workforce.night_worker_threshold', 'workforce.night_weekly_hours_avg_max', 'workforce.complementary_hours_max_percent', 'workforce.weekly_hours_legal',
            'workforce.overtime_scale', 'workforce.complementary_hours_scale', 'workforce.night_work_premium', 'workforce.sunday_work_premium', 'workforce.holiday_work_premium',
            'workforce.leave_accrual_suspension', 'workforce.leave_reference_period', 'convention.classification*']],
    ];

    /**
     * What a rule unlocks, by function.
     *
     * @return list<array{feature: string, effect: string, required: bool, consumer: string}>
     */
    public static function consumersOf(string $domain, string $ruleKey, bool $convention = false): array
    {
        $out = [];
        foreach (self::CONSUMERS as $class => $c) {
            foreach ($c['keys'] as $declared) {
                [$key, $feature] = array_pad(explode('@', $declared, 2), 2, $c['feature']);
                if (self::matches($key, $domain, $ruleKey, $convention)) {
                    $out[] = ['feature' => $feature, 'effect' => $c['effect'], 'required' => $c['required'], 'consumer' => class_basename($class)];
                    break;
                }
            }
        }

        return $out;
    }

    /** 1..4, or null = coverage unknown (never treated as harmless). Information-only consumers count as documentary. */
    public static function tier(array $consumers): ?int
    {
        if ($consumers === []) {
            return null;
        }

        return min(array_map(fn ($c) => $c['effect'] === 'information' || ! $c['required'] ? 4 : self::FEATURE_TIER[$c['feature']], $consumers));
    }

    private static function matches(string $declared, string $domain, string $ruleKey, bool $convention): bool
    {
        [$d, $k] = explode('.', $declared, 2);
        if (! $convention && $d !== $domain || ($d === 'convention' && ! $convention)) {
            return false;
        }

        return str_ends_with($k, '*') ? str_starts_with($ruleKey, substr($k, 0, -1)) : $k === $ruleKey;
    }
}
