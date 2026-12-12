<?php

namespace App\Modules\Dashboard\Widgets;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\ReadModels\PlatformCommercialSeriesService;
use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;

/**
 * ADR-746 (P2) — panneau composite « Pilotage commercial » (platform, server-resolved).
 * MRR / ARR + évolution MRR (12 mois) + abonnements actifs / essais + churn + conversion.
 * Source réelle : BillingMetricsCalculationService (autorité MRR). Montants en cents.
 */
class PlatformCommercialOverviewWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string { return 'platform.commercial_overview'; }
    public function module(): string { return 'platform.billing'; }
    public function layout(): array { return ['default_w' => 8, 'default_h' => 5, 'min_w' => 3, 'max_w' => 12, 'min_h' => 2, 'max_h' => 8]; } // ADR-855 — family size profile (bounds only relaxed)
    public function category(): string { return 'commercial'; }
    public function component(): string { return 'PlatformCommercialOverview'; }
    public function tags(): array { return ['billing', 'commercial', 'overview']; }
    public function labelKey(): string { return 'platform.widgets.commercialOverview'; }
    public function descriptionKey(): string { return 'platform.widgets.commercialOverviewDesc'; }
    public function audience(): string { return 'platform'; }
    public function scope(): string { return 'both'; }
    public function resolution(): string { return 'server'; }
    public function permissions(): array { return ['view_billing']; }
    public function capabilities(): array { return []; }
    public function defaultConfig(): array { return []; }
    public function archetypes(): ?array { return null; }

    public function resolve(array $context): array
    {
        try {
            $m = app(BillingMetricsCalculationService::class)->calculate();

            return [
                'currency' => $m['currency'] ?? 'EUR',
                // KPI snapshot (photographie actuelle) — stats latérales
                'mrr' => (int) ($m['mrr'] ?? 0),
                'arr' => (int) ($m['arr'] ?? 0),
                'mrr_previous' => (int) ($m['mrr_previous_month'] ?? 0),
                'active_subscriptions' => (int) ($m['active_subscriptions'] ?? 0),
                'trialing_subscriptions' => (int) ($m['trialing_subscriptions'] ?? 0),
                // ADR-968 — null = not measurable (never a fake 0) ; the scalar MRR is the reporting currency's, the others apart
                'churn_rate' => $m['churn_rate'] ?? null,
                'trial_conversion_rate' => $m['trial_conversion_rate'] ?? null,
                'multi_currency' => (bool) ($m['multi_currency'] ?? false),
                'mrr_by_currency' => $m['mrr_by_currency'] ?? [],
                'other_currencies' => $m['other_currencies'] ?? [],
                'mrr_history_estimated' => true, // the MRR history is RECONSTRUCTED (ADR-841), never a recorded series
                // Série par défaut (mois courant, sans comparatif) — le front re-fetche sur
                // changement de période / navigation / comparatif via /billing/commercial-series.
                'series' => app(PlatformCommercialSeriesService::class)->series('month', null, false),
            ];
        } catch (\Throwable $e) {
            return ['error' => true];
        }
    }
}
