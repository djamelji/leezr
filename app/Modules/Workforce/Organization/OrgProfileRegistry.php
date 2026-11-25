<?php

namespace App\Modules\Workforce\Organization;

/**
 * ADR-636 (W-E) — catalogue des profils organisationnels (`org_profile_key`) d'un JobDomain. Source unique de vérité
 * consommée par l'API (pas de switch en dur dans Vue). Un profil doit appartenir au JobDomain de la Company pour être valide.
 *
 * CU (ADR-907) — les profils sont des DONNÉES du JobDomain (`jobdomains.workforce_presets.org_profiles`, gouvernées par
 * Platform) ; ce module Workforce ne connaît aucun métier (ils étaient codés ici pour la logistique). Un JobDomain sans
 * profils n'en propose aucun.
 */
class OrgProfileRegistry
{
    /** @var array<string, array<int, array{key: string, label: string}>> */
    private static array $memo = [];

    /** Profils disponibles pour un JobDomain (données du JobDomain). */
    public static function forJobdomain(?string $jobdomainKey): array
    {
        if (! $jobdomainKey) {
            return [];
        }
        if (! array_key_exists($jobdomainKey, self::$memo)) {
            $presets = \App\Core\Jobdomains\Jobdomain::query()->where('key', $jobdomainKey)->value('workforce_presets');
            $presets = is_string($presets) ? json_decode($presets, true) : $presets;
            self::$memo[$jobdomainKey] = array_values(array_filter((array) ($presets['org_profiles'] ?? []), fn ($p) => is_array($p) && isset($p['key'], $p['label'])));
        }

        return self::$memo[$jobdomainKey];
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    public static function isValid(?string $jobdomainKey, ?string $profileKey): bool
    {
        if ($profileKey === null) {
            return true; // nullable / fallback autorisé
        }

        return collect(self::forJobdomain($jobdomainKey))->contains('key', $profileKey);
    }

    public static function label(?string $jobdomainKey, ?string $profileKey): ?string
    {
        return collect(self::forJobdomain($jobdomainKey))->firstWhere('key', $profileKey)['label'] ?? $profileKey;
    }
}
