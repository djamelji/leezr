<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\Payment;
use App\Core\Billing\ReadModels\FinanceReconciliationService;
use App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService as Widgets;
use App\Core\Billing\ReadModels\ReceivablesReadService;
use App\Core\Plans\Plan;
use App\Modules\Dashboard\PeriodParser;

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

        // Cash received per currency from an instant to now : the canonical per-currency series, summed (ADR-968.9)
        $cash = fn ($from) => array_map(fn ($c) => (int) array_sum($c['cashflow_trend']['series'] ?? []),
            Widgets::timeseriesDataset('global', null, \Illuminate\Support\Carbon::instance($from), now())['by_currency'] ?? []);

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

            // Mission 2 — the graph scene : cash received per calendar day (reporting time zone), 30 days, one series per currency
            new CockpitMetric('billing.collected_daily_30d', 'finance', 'series', 'days_30', 'canonical', $perm, 'CockpitSeries::collectedDaily30d (ledger CASH payment_received per local day, TTC — source of billing.collected_30d, ADR-968.9)', 300,
                fn () => CockpitSeries::collectedDaily30d()),

            new CockpitMetric('billing.invoiced_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'FinanceReconciliationService::revenueBreakdown (REVENUE, HT)', 300,
                fn () => ['by_currency' => collect(FinanceReconciliationService::revenueBreakdown(now()->subDays(30), now()))
                    ->mapWithKeys(fn ($r) => [$r['currency'] => (int) $r['revenue_ht_cents']])->all()]),
            new CockpitMetric('billing.refunds_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'PlatformBillingWidgetsReadService::kpisDataset by_currency.refunds (REFUND, ADR-968.4)', 300,
                fn () => ['by_currency' => array_map(fn ($c) => (int) $c['refunds'], Widgets::kpisDataset('global', null, now()->subDays(30), now())['by_currency'])]),
            new CockpitMetric('billing.collected_30d', 'finance', 'money', 'rolling_30d', 'canonical', $perm, 'PlatformBillingWidgetsReadService::timeseriesDataset by_currency.cashflow_trend (CASH payment_received, TTC, ADR-968.9)', 300,
                fn () => ['by_currency' => $cash(now()->subDays(30))]),
            new CockpitMetric('billing.collected_month', 'finance', 'money', 'month_to_date', 'canonical', $perm, 'timeseriesDataset by_currency.cashflow_trend from PeriodParser « mtd » (1st of the month, billing.reporting_timezone, ADR-968.5)', 300,
                fn () => ['by_currency' => $cash(PeriodParser::parse('mtd'))]),
            new CockpitMetric('billing.failed_payments_7d', 'finance', 'count', 'rolling_7d', 'canonical', $perm, 'Payment (status failed, created in the last 7 days — rule of PlatformBillingWidgetsReadService risk)', 60,
                fn () => ['value' => Payment::withoutCompanyScope()->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count()]),
            new CockpitMetric('billing.receivables', 'finance', 'money', 'instant', 'canonical', $perm, 'ReceivablesReadService::snapshot outstanding (invoices still due, TTC, ADR-968.3)', 300,
                fn () => ['by_currency' => array_map(fn ($c) => (int) $c['outstanding_cents'], app(ReceivablesReadService::class)->snapshot()['currencies'])]),
            new CockpitMetric('billing.unpaid', 'finance', 'money', 'instant', 'canonical', $perm, 'ReceivablesReadService::snapshot past_due (due date passed, TTC, ADR-968.3)', 300,
                fn () => ['by_currency' => array_map(fn ($c) => (int) $c['past_due_cents'], app(ReceivablesReadService::class)->snapshot()['currencies'])]),
            CockpitMetric::unavailable('billing.wallet_total', 'finance', 'money', 'instant', $perm, 'billing_no_wallet_aggregate'),
        ];
    }
}
