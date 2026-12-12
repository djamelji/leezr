<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\Payment;
use App\Core\Plans\Plan;
use App\Core\Billing\ReadModels\FinanceReconciliationService;
use App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService as Widgets;

/**
 * ADR-967.6 (LC-1) — financial family. Four notions, NEVER added together : recurring (MRR / ARR), invoiced (HT),
 * collected (TTC), wallet. Amounts are integer cents PER CURRENCY ; no sum across currencies without a validated
 * conversion policy. Every value comes from a canonical Billing read model ; a Billing defect makes the metric
 * unavailable until Claude Code 1 fixes it (owner's decision, DM-0 §11), never an « estimate ».
 */
final class FinanceMetrics
{
    /** @return CockpitMetric[] */
    public static function all(): array
    {
        $portfolio = 'BillingMetricsCalculationService::recurringPortfolio (ADR-841)';
        $perm = 'view_billing';

        // A Billing read model that returns ONE amount for the whole ledger is usable only when the ledger holds one currency
        $single = function (callable $amount): array {
            $currency = Widgets::currencyGlobal();
            if ($currency === 'MULTI') {
                return ['quality' => 'unavailable', 'reason' => 'multi_currency_not_split'];
            }

            return ['by_currency' => $currency === null ? [] : [$currency => (int) round((float) $amount())]];
        };

        return [
            new CockpitMetric('billing.mrr', 'finance', 'money', 'instant', 'canonical', $perm, $portfolio, 60,
                fn () => ['by_currency' => app(BillingMetricsCalculationService::class)->recurringPortfolio()['by_currency']]),
            new CockpitMetric('billing.arr', 'finance', 'money', 'instant', 'canonical', $perm, $portfolio.' × 12', 60,
                fn () => ['by_currency' => array_map(fn ($c) => $c * 12, app(BillingMetricsCalculationService::class)->recurringPortfolio()['by_currency'])]),
            // Reconstructed from today's subscriptions (no snapshot, ADR-747 bias) : legitimate only in one currency
            new CockpitMetric('billing.mrr_history', 'finance', 'series', 'months_12', 'estimated', $perm, 'BillingMetricsCalculationService::mrrHistory', 3600,
                function () {
                    $svc = app(BillingMetricsCalculationService::class);
                    $currencies = array_keys($svc->recurringPortfolio()['by_currency']);
                    if (count($currencies) > 1) {
                        return ['quality' => 'unavailable', 'reason' => 'multi_currency_not_split'];
                    }

                    return ['value' => $svc->mrrHistory(Plan::all()->keyBy('key')) + ['currency' => $currencies[0] ?? null]];
                }, 'mrr_history_reconstructed'),

            new CockpitMetric('billing.invoiced_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'FinanceReconciliationService::revenueBreakdown (REVENUE, HT)', 300,
                fn () => ['by_currency' => collect(FinanceReconciliationService::revenueBreakdown(now()->subDays(30), now()))
                    ->mapWithKeys(fn ($r) => [$r['currency'] => (int) $r['revenue_ht_cents']])->all()]),
            new CockpitMetric('billing.refunds_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'PlatformBillingWidgetsReadService::refundTotalsGlobal (REFUND)', 300,
                fn () => $single(fn () => Widgets::refundTotalsGlobal(now()->subDays(30), now())['refunds'])),
            new CockpitMetric('billing.collected_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'PlatformBillingWidgetsReadService::timeseriesDataset (CASH payment_received, TTC)', 300,
                fn () => $single(fn () => array_sum(Widgets::timeseriesDataset('global', null, now()->subDays(30), now())['cashflow_trend']['series'] ?? []))),
            CockpitMetric::unavailable('billing.collected_month', 'finance', 'money', 'month_to_date', $perm, 'billing_no_calendar_period'),
            new CockpitMetric('billing.failed_payments_7d', 'finance', 'count', 'rolling_7d', 'canonical', $perm, 'Payment (status failed, created in the last 7 days — rule of PlatformBillingWidgetsReadService risk)', 60,
                fn () => ['value' => Payment::withoutCompanyScope()->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count()]),
            new CockpitMetric('billing.receivables', 'finance', 'money', 'instant', 'canonical', $perm, 'FinanceReconciliationService::receivablesBreakdown (ledger AR, TTC)', 300,
                fn () => ['by_currency' => collect(FinanceReconciliationService::receivablesBreakdown())
                    ->mapWithKeys(fn ($r) => [$r['currency'] => (int) $r['ledger_ar_cents']])->all()]),
            CockpitMetric::unavailable('billing.unpaid', 'finance', 'count', 'instant', $perm, 'billing_unpaid_definitions'),
            CockpitMetric::unavailable('billing.wallet_total', 'finance', 'money', 'instant', $perm, 'billing_no_wallet_aggregate'),
        ];
    }
}
