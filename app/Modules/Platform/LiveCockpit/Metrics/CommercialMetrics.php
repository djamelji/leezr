<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\ReadModels\LifecycleMetricsReadService;
use App\Core\Models\Company;
use App\Modules\Dashboard\Widgets\PlatformTrialsEndingWidget;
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

        // ADR-968.6 — the trials widget is the single definition of a running trial (an ended trial is never « in progress »)
        $trials = function (): array {
            $r = app(PlatformTrialsEndingWidget::class)->resolve([]);
            if (! empty($r['error'])) {
                throw new \RuntimeException('trials widget failed');
            }

            return $r;
        };
        // ADR-968.7/8 — lifecycle ratios : no population → not measured. A journal that starts inside the window gives an EXACT
        // ratio over what it covers (ChatGPT, LC-1.2 review : coverage is not quality) — the coverage is said, the quality stays canonical
        $lifecycle = function (array $r, string $key): array {
            if ($r[$key] === null) {
                return ['quality' => 'unavailable', 'reason' => 'no_measurable_population'];
            }

            return $r['history_complete'] ? ['value' => $r[$key]] : ['value' => $r[$key], 'reason' => 'lifecycle_history_partial'];
        };

        // owner on DEV : the figure stays the real count, and a line says what happened TODAY (« +1 aujourd'hui »)
        $dayStart = fn () => now(\App\Modules\Platform\LiveCockpit\Profiles\CockpitDisplaySettings::defaultTimezone())->startOfDay()->utc();
        $today = fn (?string $status = null) => Company::query()->where('created_at', '>=', $dayStart())->when($status, fn ($q) => $q->where('status', $status))->count();

        return [
            // Inclusion policy : every row of `companies` (no soft delete, no test flag exists in the model), all statuses.
            new CockpitMetric('companies.total', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->count(), 'today' => $today()]),
            new CockpitMetric('companies.by_status', 'commercial', 'breakdown', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all()]),
            new CockpitMetric('companies.active', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('status', 'active')->count(), 'today' => $today('active')]),
            new CockpitMetric('companies.suspended', 'commercial', 'count', 'instant', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('status', 'suspended')->count()]),
            // One rolling window for both (the dashboard widget mixes calendar days for 7 d and rolling hours for 30 d)
            new CockpitMetric('companies.new_7d', 'commercial', 'count', 'rolling_7d', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('created_at', '>=', now()->subDays(7))->count(), 'today' => $today()]),
            new CockpitMetric('companies.new_30d', 'commercial', 'count', 'rolling_30d', 'canonical', 'view_companies', $companies, 60,
                fn () => ['value' => Company::query()->where('created_at', '>=', now()->subDays(30))->count(), 'today' => $today()]),

            // A company is « paying » when its current recurring subscription carries a monthly amount (ADR-841) :
            // active is not paying (free plan), paying is not « active subscriptions » (past_due counted apart).
            new CockpitMetric('companies.paying', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => collect(app(BillingMetricsCalculationService::class)->recurringPortfolio()['companies'])
                    ->filter(fn ($c) => $c['status'] === 'active' && $c['monthly'] > 0)->count()]),
            new CockpitMetric('subscriptions.active', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => app(BillingMetricsCalculationService::class)->recurringPortfolio()['active_subscriptions']]),
            new CockpitMetric('subscriptions.past_due', 'commercial', 'count', 'instant', 'canonical', 'view_billing', $portfolio, 60,
                fn () => ['value' => app(BillingMetricsCalculationService::class)->recurringPortfolio()['past_due_subscriptions']]),
            new CockpitMetric('trials.ending_7d', 'commercial', 'count', 'rolling_7d', 'canonical', 'view_billing', 'PlatformTrialsEndingWidget ending_7d (trial still running, ends within 7 days, ADR-968.6)', 60,
                fn () => ['value' => $trials()['ending_7d']]),
            new CockpitMetric('trials.in_progress', 'commercial', 'count', 'instant', 'canonical', 'view_billing', 'PlatformTrialsEndingWidget total (trials whose end has not passed, ADR-968.6)', 60,
                fn () => ['value' => $trials()['total']]),
            new CockpitMetric('subscriptions.churn_30d', 'commercial', 'ratio', 'rolling_30d', 'canonical', 'view_billing', 'LifecycleMetricsReadService::churn customer_rate (lifecycle journal, a replacement is not churn, ADR-968.7)', 600,
                fn () => $lifecycle(app(LifecycleMetricsReadService::class)->churn(now()->subDays(30), now()), 'customer_rate')),
            new CockpitMetric('trials.conversion_rate', 'commercial', 'ratio', 'rolling_30d', 'canonical', 'view_billing', 'LifecycleMetricsReadService::trialConversion rate (trials started in the last 30 days, converted / decided, ADR-968.8)', 600,
                fn () => $lifecycle(app(LifecycleMetricsReadService::class)->trialConversion(now()->subDays(30), now()), 'rate')),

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
