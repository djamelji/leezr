<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;

class BillingRevenueMtdWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string
    {
        return 'billing.revenue_mtd';
    }

    public function module(): string
    {
        return 'platform.billing';
    }

    public function layout(): array
    {
        return [
            'default_w' => 3,
            'default_h' => 2,
            'min_w' => 3,
            'max_w' => 6,
            'min_h' => 2,
            'max_h' => 4,
        ];
    }

    public function category(): string
    {
        return 'billing';
    }

    public function component(): string
    {
        return 'BillingRevenueMtd';
    }

    public function tags(): array
    {
        return ['revenue', 'mtd', 'kpi', 'billing'];
    }

    public function labelKey(): string
    {
        return 'platformBilling.widgets.revenueMtd';
    }

    public function descriptionKey(): string
    {
        return 'platformBilling.widgets.revenueMtdDesc';
    }

    public function audience(): string
    {
        return 'platform';
    }

    public function scope(): string
    {
        return 'both';
    }

    public function permissions(): array
    {
        return ['view_billing'];
    }

    public function capabilities(): array
    {
        return [];
    }

    public function defaultConfig(): array
    {
        return ['period' => 'mtd']; // ADR-968.5 — « depuis le 1er du mois » : the calendar month to date (was the last 30 days)
    }

    public function datasetKey(): ?string
    {
        return 'billing.kpis';
    }

    public function resolve(array $context): array
    {
        return $this->transform([], $context);
    }

    public function transform(array $dataset, array $context): array
    {
        return [
            'key' => $this->key(),
            'scope' => $context['scope'] ?? 'global',
            'currency' => $dataset['currency'] ?? null,
            'revenue' => $dataset['revenue'] ?? 0,
            'revenue_by_currency' => array_map(fn ($c) => $c['revenue'], $dataset['by_currency'] ?? []),
            'period' => $dataset['period'] ?? null, // ADR-968.5 — from / to / timezone of the measure
        ];
    }

    public function archetypes(): ?array
    {
        return null;
    }
}
