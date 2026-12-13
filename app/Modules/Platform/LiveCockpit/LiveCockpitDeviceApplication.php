<?php

namespace App\Modules\Platform\LiveCockpit;

use App\Core\Devices\Contracts\ConfigurableDeviceApplication;
use App\Core\Devices\Models\Device;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;

/**
 * ADR-967.8 (LC-1.2) — the Live Cockpit as a device application. Its capabilities ARE the metric registry : one
 * `cockpit.metric.{key}` per metric, grantable only by an operator who holds the metric's source permission (the
 * Device Manager enforces it at approval, at issuance and on every request, ADR-967.1/967.2). Nothing is computed here.
 * The capability set is the selection of a screen ; LC-4 profiles will be named selections of these same capabilities.
 */
final class LiveCockpitDeviceApplication implements ConfigurableDeviceApplication
{
    public const KEY = 'live_cockpit';

    public const PREFIX = 'cockpit.metric.';

    public function __construct(private readonly CockpitMetricRegistry $registry) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'devices.applications.live_cockpit';
    }

    public function ownerScopes(): array
    {
        return ['platform'];
    }

    public function capabilities(): array
    {
        $out = [];
        foreach ($this->registry->all() as $key => $m) {
            $out[$m->capability()] = ['label' => "liveCockpit.metrics.$key.label", 'permission' => $m->permission, 'group' => $m->family];
        }

        return $out;
    }

    public function configRules(): array
    {
        return [];
    }

    // ── ADR-967.11 (DM-4) : configuration contract ──────────────────────────
    public function configDefaults(): array
    {
        return ['display' => ['order' => [], 'hidden' => []]];
    }

    public function baseConfig(Device $device): array
    {
        return [];
    }

    public function normalizeConfig(Device $device, array $config): array
    {
        $granted = self::metricKeys($device->capabilities ?? []);
        $display = (array) ($config['display'] ?? []);
        $keys = fn ($list) => array_values(array_unique(array_intersect(array_filter((array) $list, 'is_string'), $granted)));

        return ['display' => ['order' => $keys($display['order'] ?? []), 'hidden' => $keys($display['hidden'] ?? [])]];
    }

    public function acceptsProfile(int $profileId): bool
    {
        return false;
    }

    public function groupRules(): array
    {
        return ['display' => ['order' => ['present', 'array', 'max:100'], 'order.*' => ['string', 'max:80'], 'hidden' => ['present', 'array', 'max:100'], 'hidden.*' => ['string', 'max:80']]];
    }

    /** @param  list<string>  $capabilities @return list<string> metric keys granted by these capabilities */
    public static function metricKeys(array $capabilities): array
    {
        return array_values(array_map(fn ($c) => substr($c, strlen(self::PREFIX)), array_filter($capabilities, fn ($c) => str_starts_with($c, self::PREFIX))));
    }
}
