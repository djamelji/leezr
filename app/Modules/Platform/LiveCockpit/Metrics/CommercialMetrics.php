<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Modules\Platform\Dashboard\OnboardingFunnelService;

/**
 * ADR-967.6 (LC-1) — commercial family : companies, signups, subscriptions, trials. Sources : companies.status /
 * created_at (the column itself, as the Companies widget and list read it), OnboardingFunnelService, the recurring
 * portfolio of BillingMetricsCalculationService (ADR-841). The cockpit adds no business rule of its own.
 */
final class CommercialMetrics
{
    /** @return CockpitMetric[] */
    public static function all(): array
    {
        $companies = 'Company (companies.status, created_at)';
        $portfolio = 'BillingMetricsCalculationService::recurringPortfolio (ADR-841)';
        $funnel = 'OnboardingFunnelService::analytics(30)';

        return [
            // Inclusion policy : every row of `companies` (no soft delete, no test flag exists in the model), all statuses.
            new CockpitMetric('companies.total', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->count()]),
            new CockpitMetric('companies.by_status', 'commercial', 'breakdown', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all()]),
            new CockpitMetric('companies.active', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('status', 'active')->count()]),
            new CockpitMetric('companies.suspended', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('status', 'suspended')->count()]),
            // One rolling window for both (the dashboard widget mixes calendar days for 7 d and rolling hours for 30 d)
            new CockpitMetric('companies.new_7d', 'commercial', 'count', 'rolling_7d', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('created_at', '>=', now()->subDays(7))->count()]),
            new CockpitMetric('companies.new_30d', 'commercial', 'count', 'rolling_30d', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('created_at', '>=', now()->subDays(30))->count()]),

            // A company is « paying » when its current recurring subscription carries a monthly amount (ADR-841) :
            // active is not paying (free plan), paying is not « active subscriptions » (past_due counted apart).
            new CockpitMetric('companies.paying', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => collect(app(BillingMetricsCalculationService::class)->recurringPortfolio()['companies'])
                    ->filter(fn ($c) => $c['status'] === 'active' && $c['monthly'] > 0)->count()]),
            new CockpitMetric('subscriptions.active', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => app(BillingMetricsCalculationService::class)->recurringPortfolio()['active_subscriptions']]),
            new CockpitMetric('subscriptions.past_due', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => app(BillingMetricsCalculationService::class)->recurringPortfolio()['past_due_subscriptions']]),
            new CockpitMetric('trials.ending_7d', 'commercial', 'count', 'rolling_7d', 'canonical', 'view_billing', 'Subscription (is_current, trialing, trial_ends_at in the next 7 days)', 60,
                fn () => ['value' => Subscription::withoutCompanyScope()->where('is_current', 1)->where('status', 'trialing')
                    ->whereBetween('trial_ends_at', [now(), now()->addDays(7)])->count()]),
            CockpitMetric::unavailable('trials.in_progress', 'commercial', 'count', 'instant', 'view_billing', 'billing_expired_trials_counted', 'Subscription (trialing)'),
            CockpitMetric::unavailable('subscriptions.churn_30d', 'commercial', 'ratio', 'rolling_30d', 'view_billing', 'billing_churn_counts_replacements', 'BillingMetricsCalculationService::calculate'),
            CockpitMetric::unavailable('trials.conversion_rate', 'commercial', 'ratio', 'rolling_30d', 'view_billing', 'billing_conversion_proxy', 'BillingMetricsCalculationService::trialConversionRate'),

            new CockpitMetric('signups.started_30d', 'commercial', 'count', 'rolling_30d', 'canonical', 'view_usage_monitoring', $funnel, 120,
                fn () => ['value' => app(OnboardingFunnelService::class)->analytics(30)['steps']['started'] ?? 0]),
            new CockpitMetric('signups.completed_30d', 'commercial', 'count', 'rolling_30d', 'canonical', 'view_usage_monitoring', $funnel, 120,
                fn () => ['value' => app(OnboardingFunnelService::class)->analytics(30)['completed']]),
            // Legitimate, documented approximation : the subscription state read NOW, no activation timestamp exists
            new CockpitMetric('signups.activated_30d', 'commercial', 'count', 'rolling_30d', 'estimated', 'view_usage_monitoring', $funnel, 120,
                fn () => ['value' => app(OnboardingFunnelService::class)->analytics(30)['activated']], 'signup_activation_snapshot'),
        ];
    }
}
