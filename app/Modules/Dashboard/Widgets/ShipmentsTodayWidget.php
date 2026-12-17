<?php

namespace App\Modules\Dashboard\Widgets;

use App\Core\Models\Shipment;
use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;

class ShipmentsTodayWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string
    {
        return 'shipments.today';
    }

    public function module(): string
    {
        return 'logistics_shipments';
    }

    public function layout(): array { return ['default_w' => 3, 'default_h' => 2, 'min_w' => 3, 'max_w' => 6, 'min_h' => 2, 'max_h' => 2]; } // ADR-856 — KPI family bounds

    public function category(): string
    {
        return 'operations';
    }

    public function component(): string
    {
        return 'ShipmentsToday';
    }

    public function tags(): array
    {
        return ['shipments', 'kpi', 'operations'];
    }

    public function labelKey(): string
    {
        return 'shipments.widgets.today';
    }

    public function descriptionKey(): string
    {
        return 'shipments.widgets.todayDesc';
    }

    public function audience(): string
    {
        return 'company';
    }

    public function scope(): string
    {
        return 'company';
    }

    public function resolution(): string
    {
        return 'server';
    }

    public function permissions(): array
    {
        return ['shipments.view'];
    }

    public function capabilities(): array
    {
        return [];
    }

    public function defaultConfig(): array
    {
        return [];
    }

    public function resolve(array $context): array
    {
        $companyId = (int) $context['company_id'];
        $today = Shipment::where('company_id', $companyId)
            ->scheduledToday($companyId) // ADR-956 : the company's day
            ->get(['scheduled_at', 'status']);
        // R2.3 (G7) — the day's departures by hour of the company's wall clock (cancelled ones are not departures), for
        // the company home's day timeline ; the count is unchanged.
        $zone = \App\Core\Workforce\ShiftTime::companyZone($companyId);
        $departures = $today->where('status', '!=', Shipment::STATUS_CANCELED)
            ->groupBy(fn ($s) => $s->scheduled_at->copy()->setTimezone($zone)->format('H:00'))
            ->map(fn ($g, $at) => ['at' => $at, 'count' => $g->count(), 'delivered' => $g->where('status', Shipment::STATUS_DELIVERED)->count()])
            ->sortKeys()->values()->all();

        return [
            'key' => $this->key(),
            'scope' => 'company',
            'data' => ['count' => $today->count(), 'departures' => $departures],
        ];
    }

    public function archetypes(): ?array
    {
        return ['management', 'operations_center'];
    }
}
