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

    /**
     * Mission 2 (ChatGPT D2-E) — what a celebration may say beyond its counters, each OFF unless granted : the new
     * customer's trade name (view_companies) ; the plan and billing period (view_billing). Two separate capabilities,
     * extended only with a fresh second factor like any capability, never by a profile (presentation only).
     */
    public const CELEBRATION_COMPANY_NAME = 'cockpit.celebration.company_name';

    public const CELEBRATION_SUBSCRIPTION = 'cockpit.celebration.subscription';

    /**
     * Owner on DEV / ChatGPT (GO célébrations indépendantes) — RECEIVING a celebration is its own capability, independent
     * from the indicators shown : a finance screen may celebrate a new customer. Each is granted like any capability
     * (fresh second factor), never by a profile ; never given silently to existing screens.
     */
    public const CELEBRATE_COMPANY_CREATED = 'cockpit.celebration.company_created';

    public const CELEBRATE_PAYMENT_SUCCEEDED = 'cockpit.celebration.payment_succeeded';

    public const CELEBRATE_SUBSCRIPTION_ACTIVATED = 'cockpit.celebration.subscription_activated';

    /** the celebrated event types each receiving capability lets through */
    public const CELEBRATED_EVENTS = [
        self::CELEBRATE_COMPANY_CREATED => ['company.created'],
        self::CELEBRATE_PAYMENT_SUCCEEDED => ['payment.succeeded'],
        self::CELEBRATE_SUBSCRIPTION_ACTIVATED => ['subscription.activated', 'trial.converted'],
    ];

    /** receiving first, then the details — a detail means nothing without a celebration to carry it (owner : « ranger ») */
    public const CELEBRATION_CAPABILITIES = [
        self::CELEBRATE_COMPANY_CREATED => 'view_companies',
        self::CELEBRATE_PAYMENT_SUCCEEDED => 'view_billing',
        self::CELEBRATE_SUBSCRIPTION_ACTIVATED => 'view_billing',
        self::CELEBRATION_COMPANY_NAME => 'view_companies',
        self::CELEBRATION_SUBSCRIPTION => 'view_billing',
    ];

    /** the details : shown only with at least one of these receiving capabilities */
    public const CELEBRATION_DETAILS = [self::CELEBRATION_COMPANY_NAME, self::CELEBRATION_SUBSCRIPTION];

    /** @param list<string> $capabilities @return list<string> the event types this screen celebrates */
    public static function celebratedTypes(array $capabilities): array
    {
        $types = [];
        foreach (self::CELEBRATED_EVENTS as $capability => $events) {
            if (in_array($capability, $capabilities, true)) {
                array_push($types, ...$events);
            }
        }

        return array_values(array_unique($types));
    }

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
        foreach (self::CELEBRATION_CAPABILITIES as $capability => $permission) {
            $out[$capability] = ['label' => 'liveCockpit.capabilities.'.substr($capability, strlen('cockpit.celebration.')), 'permission' => $permission, 'group' => 'celebrations']
                + (in_array($capability, self::CELEBRATION_DETAILS, true) ? ['requires' => array_keys(self::CELEBRATED_EVENTS)] : []);
        }

        return $out;
    }

    public function configRules(): array
    {
        return [];
    }

    // ── ADR-967.11 (DM-4) contract ; ADR-967.12 (LC-4) settings and shared profiles ──
    public function configDefaults(): array
    {
        return Profiles\CockpitDisplaySettings::defaults();
    }

    /** The shared profile of the screen, if any (presentation only). */
    public function baseConfig(Device $device): array
    {
        return $device->profile_id ? (array) (Profiles\CockpitProfile::query()->find($device->profile_id)?->settings ?? []) : [];
    }

    public function normalizeConfig(Device $device, array $config): array
    {
        return Profiles\CockpitDisplaySettings::normalize($config, self::metricKeys($device->capabilities ?? []));
    }

    public function acceptsProfile(int $profileId): bool
    {
        return Profiles\CockpitProfile::query()->whereKey($profileId)->exists();
    }

    public function groupRules(): array
    {
        return Profiles\CockpitDisplaySettings::groupRules();
    }

    /** @param  list<string>  $capabilities @return list<string> metric keys granted by these capabilities */
    public static function metricKeys(array $capabilities): array
    {
        return array_values(array_map(fn ($c) => substr($c, strlen(self::PREFIX)), array_filter($capabilities, fn ($c) => str_starts_with($c, self::PREFIX))));
    }
}
