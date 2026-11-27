<?php

namespace App\Core\Decisions;

use App\Core\Home\HomeContext;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleManifest;
use App\Core\Modules\ModuleRegistry;

/**
 * ADR-912 (U1) — THE « À décider » read-model : one list, one count, for the menu badge, the home and the inbox page.
 *
 * The Core knows no business : it collects what the ACTIVE modules contribute (DecisionProvider), removes duplicates
 * (type + id), orders by age. `total` is the number of decisions (a grouped row counts its weight), `counts` the same
 * per type. A failing contribution is isolated — reported and named in `unavailable`, never a wrong « 0 ».
 */
class DecisionInboxBuilder
{
    /** @return array{items: array<int, array<string, mixed>>, counts: array<string, int>, total: int, unavailable: array<int, string>} */
    public static function build(HomeContext $ctx): array
    {
        $items = [];
        $unavailable = [];

        foreach (ModuleRegistry::forScope('company') as $manifest) {
            /** @var ModuleManifest $manifest */
            if ($manifest->capabilities->decisionProviders === [] || ! ModuleGate::isActive($ctx->company, $manifest->key)) {
                continue;
            }
            foreach ($manifest->capabilities->decisionProviders as $providerClass) {
                try {
                    foreach (app($providerClass)->decisions($ctx) as $item) {
                        $items[$item['type'].':'.$item['id']] ??= $item;
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $unavailable[] = $manifest->key;
                }
            }
        }

        $items = array_values($items);
        usort($items, fn ($a, $b) => strcmp((string) ($a['since'] ?? ''), (string) ($b['since'] ?? '')));

        $counts = [];
        foreach ($items as $i) {
            $counts[$i['type']] = ($counts[$i['type']] ?? 0) + self::weight($i);
        }

        return ['items' => $items, 'counts' => $counts, 'total' => array_sum($counts), 'unavailable' => array_values(array_unique($unavailable))];
    }

    public static function weight(array $item): int
    {
        return max(1, (int) ($item['weight'] ?? 1));
    }
}
