<?php

namespace App\Modules\Platform\LiveCockpit\Profiles;

use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;

/**
 * Mission 2 (owner, real Smart TV) — Leezr's ready-made display profiles : a screen is usable at once, chosen at the
 * pairing. Each is PRESENTATION (views and their order) plus the indicators it RECOMMENDS — a recommendation the
 * operator sees and validates in the capability picker, never a grant : the device still gets only what the operator
 * ticked and may grant (ADR-967.8). Created on first use, idempotent ; never deleted nor renamed (their settings stay
 * editable, like any profile).
 */
final class CockpitNativeProfiles
{
    public const STANDARD = 'standard';

    /** key => [name, views order, hidden views, recommended metrics (keys or « family:x »)] */
    private const DEFINITIONS = [
        'standard' => ['Command Center — Standard', CockpitDisplaySettings::VIEWS, [], // the default presentation
            ['billing.mrr', 'companies.active', 'users.company_accounts', 'billing.collected_month', 'billing.collected_daily_30d', 'users.logins_hourly_24h', 'sessions.company_5m', 'system.alerts_active']],
        'finance' => ['Command Center — Finance', ['finance', 'trends', 'overview'], ['commercial', 'activity', 'systems'], ['family:finance']],
        'commercial' => ['Command Center — Commercial', ['commercial', 'overview'], ['trends', 'finance', 'activity', 'systems'], ['family:commercial']],
        'activity' => ['Command Center — Activité', ['activity', 'overview'], ['trends', 'finance', 'commercial', 'systems'], ['family:activity', 'users.logins_hourly_24h']],
        'infrastructure' => ['Command Center — Infrastructure', ['systems', 'overview'], ['trends', 'finance', 'commercial', 'activity'], ['family:technical']],
    ];

    public function __construct(private readonly CockpitMetricRegistry $registry) {}

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /** A native profile's presentation as Leezr ships it (null : not a native key). */
    public function originSettings(?string $nativeKey): ?array
    {
        $def = self::DEFINITIONS[$nativeKey ?? ''] ?? null;

        return $def === null ? null
            : CockpitDisplaySettings::normalize(['views' => ['order' => $def[1], 'hidden' => $def[2]]], array_keys($this->registry->all()));
    }

    /** The native profiles, created if missing (a name already taken by an operator's profile gets « (Leezr) »). */
    public function ensure(): void
    {
        foreach (self::DEFINITIONS as $key => [$name]) {
            if (CockpitProfile::query()->where('native_key', $key)->exists()) {
                continue;
            }
            $taken = CockpitProfile::query()->where('name', $name)->exists();
            CockpitProfile::query()->create([
                'name' => $taken ? "$name (Leezr)" : $name,
                'native_key' => $key,
                'settings' => $this->originSettings($key),
            ]);
        }
    }

    /** owner / ChatGPT : the celebrations each Leezr profile recommends receiving — proposed, never granted by the profile */
    private const CELEBRATIONS = [
        'standard' => ['company_created', 'payment_succeeded', 'subscription_activated'],
        'finance' => ['payment_succeeded', 'subscription_activated'],
        'commercial' => ['company_created', 'subscription_activated'],
        'activity' => ['company_created'],
        'infrastructure' => [],
    ];

    /** @return list<string> the celebration capabilities a native profile recommends ; [] for any other profile */
    public function recommendedCelebrations(?string $nativeKey): array
    {
        return array_map(fn ($k) => 'cockpit.celebration.'.$k, self::CELEBRATIONS[$nativeKey ?? ''] ?? []);
    }

    /** @return list<string> the metric keys a native profile recommends (existing ones only) ; [] for any other profile */
    public function recommended(?string $nativeKey): array
    {
        $def = self::DEFINITIONS[$nativeKey ?? ''] ?? null;
        if ($def === null) {
            return [];
        }
        $out = [];
        foreach ($def[3] as $item) {
            if (str_starts_with($item, 'family:')) {
                foreach ($this->registry->all() as $key => $m) {
                    if ($m->family === substr($item, 7)) {
                        $out[] = $key;
                    }
                }
            } elseif ($this->registry->get($item) !== null) {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }
}
