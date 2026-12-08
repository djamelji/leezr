<?php

namespace App\Modules\Dashboard\Widgets;

use App\Core\Models\Shipment;
use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;

class DriversActiveWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string
    {
        return 'drivers.active';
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
        return 'DriversActive';
    }

    public function tags(): array
    {
        return ['drivers', 'kpi', 'operations'];
    }

    public function labelKey(): string
    {
        return 'shipments.widgets.driversActive';
    }

    public function descriptionKey(): string
    {
        return 'shipments.widgets.driversActiveDesc';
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
        return ['shipments.assign'];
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
        // ADR-956 — distinct PEOPLE on the road (employee with or without an account ; else the legacy account)
        $count = Shipment::distinctDrivers(Shipment::where('company_id', $context['company_id'])->where('status', 'in_transit'));

        return [
            'key' => $this->key(),
            'scope' => 'company',
            'data' => ['count' => $count],
        ];
    }

    public function archetypes(): ?array
    {
        return ['management', 'operations_center'];
    }
}
