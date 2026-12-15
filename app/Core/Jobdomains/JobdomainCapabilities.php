<?php

namespace App\Core\Jobdomains;

use App\Core\Fields\TagDictionary;
use App\Core\Models\Company;

/**
 * MF-4 (C5 / C6) — what a trade DECLARES, read by the universal engines (they iterate it, they never name a sector) :
 *   population  : dimensions of who a person is for the trade (values, confirmation, title hints, dependencies) and
 *                 the activity evidence (activity tag → dimension value) ;
 *   act_presets : act types the trade suggests (names and units, never a price) ;
 *   activities  : activities a position or a person may declare, in addition to the universal ones (TagDictionary).
 *
 * Code defaults come from the trade's sector data (JobdomainRegistry) ; Platform overrides a whole block through the
 * administered overlay `jobdomains.capabilities` (block-wise replace). A trade created in Platform starts with none :
 * it asks nothing sector-specific until it declares it, without a deploy.
 */
final class JobdomainCapabilities
{
    public const BLOCKS = ['population', 'act_presets', 'activities'];

    /** universal dimensions every trade may use (Core vocabulary — no sector value) */
    public const UNIVERSAL_DIMENSIONS = [
        ['key' => 'night_work', 'label' => 'Travail de nuit au contrat', 'order' => 30, 'confirm' => false, 'depends_on' => null, 'universal' => true,
            'values' => [['key' => 'contractual', 'label' => 'Prévu au contrat'], ['key' => 'none', 'label' => 'Non prévu (exceptionnel)']], 'title_hints' => []],
    ];

    /** @var array<string, array> per trade key, for the request (scoped binding ; forgotten when a trade is saved) */
    private array $memo = [];

    public static function for(?string $jobdomainKey): array
    {
        return app(self::class)->resolve($jobdomainKey);
    }

    public static function forCompany(?Company $company): array
    {
        return self::for($company?->jobdomain_key);
    }

    public function resolve(?string $key): array
    {
        if (! $key) {
            return self::normalize([]);
        }

        return $this->memo[$key] ??= self::merge(self::code($key), $this->overlay($key));
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    private function overlay(string $key): ?array
    {
        $raw = Jobdomain::query()->where('key', $key)->value('capabilities');

        return is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
    }

    /** the trade's code defaults (its sector data) */
    public static function code(?string $key): array
    {
        return self::normalize($key ? (array) ((JobdomainRegistry::definitions()[$key] ?? [])['capabilities'] ?? []) : []);
    }

    /** a block present in the overlay replaces the code block entirely */
    public static function merge(array $code, ?array $overlay): array
    {
        $out = $code;
        foreach (self::BLOCKS as $b) {
            if (is_array($overlay) && array_key_exists($b, $overlay)) {
                $out[$b] = $overlay[$b];
            }
        }

        return self::normalize($out);
    }

    public static function normalize(array $c): array
    {
        $dims = collect((array) (($c['population'] ?? [])['dimensions'] ?? []))->map(fn ($d) => [
            'key' => (string) $d['key'], 'label' => (string) ($d['label'] ?? $d['key']), 'order' => (int) ($d['order'] ?? 100),
            'confirm' => (bool) ($d['confirm'] ?? false), 'depends_on' => ! empty($d['depends_on']) ? (array) $d['depends_on'] : null,
            'values' => collect((array) ($d['values'] ?? []))->map(fn ($v) => ['key' => (string) $v['key'], 'label' => (string) ($v['label'] ?? $v['key'])])->values()->all(),
            'title_hints' => (array) ($d['title_hints'] ?? []),
        ])->values()->all();

        return [
            'population' => ['dimensions' => $dims, 'activity_evidence' => (array) (($c['population'] ?? [])['activity_evidence'] ?? [])],
            'act_presets' => collect((array) ($c['act_presets'] ?? []))->map(fn ($p) => ['key' => (string) $p['key'], 'name' => (string) $p['name'], 'unit' => $p['unit'] ?? null])->values()->all(),
            'activities' => collect((array) ($c['activities'] ?? []))->map(fn ($a) => ['key' => (string) $a['key'], 'label' => (string) ($a['label'] ?? $a['key'])])->values()->all(),
        ];
    }

    /** the trade's dimensions and the universal ones, in display order */
    public static function dimensions(array $caps): array
    {
        $declared = $caps['population']['dimensions'];
        $keys = array_column($declared, 'key');
        $universal = array_values(array_filter(self::UNIVERSAL_DIMENSIONS, fn ($u) => ! in_array($u['key'], $keys, true)));

        return collect(array_merge($declared, $universal))->sortBy('order')->values()->all();
    }

    public static function dimension(array $caps, string $key): ?array
    {
        return collect(self::dimensions($caps))->firstWhere('key', $key);
    }

    /** @return list<string> the values declared for a dimension ([] when the trade declares none) */
    public static function values(array $caps, string $dimension): array
    {
        return array_column(self::dimension($caps, $dimension)['values'] ?? [], 'key');
    }

    /** activities a position or a person may declare : the universal ones and the trade's own */
    public static function activityKeys(array $caps): array
    {
        return array_values(array_unique(array_merge(TagDictionary::ACTIVITIES, array_column($caps['activities'], 'key'))));
    }

    /** M-D.3 (K1) view read by the legal inference : {confirm, title_hints, activity_evidence, depends_on} */
    public static function populationCapability(array $caps): array
    {
        $dims = $caps['population']['dimensions'];
        if ($dims === [] && $caps['population']['activity_evidence'] === []) {
            return [];
        }

        return [
            'confirm' => array_values(array_column(array_filter($dims, fn ($d) => $d['confirm']), 'key')),
            'title_hints' => collect($dims)->filter(fn ($d) => $d['title_hints'] !== [])->mapWithKeys(fn ($d) => [$d['key'] => $d['title_hints']])->all(),
            'activity_evidence' => $caps['population']['activity_evidence'],
            'depends_on' => collect($dims)->filter(fn ($d) => $d['depends_on'] !== null)->mapWithKeys(fn ($d) => [$d['key'] => $d['depends_on']])->all(),
        ];
    }
}
