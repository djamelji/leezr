<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use Illuminate\Support\Facades\Cache;

/**
 * ADR-967.6 (LC-1) — value cache of the metrics. Called only AFTER the permission check (the registry filters first).
 *
 *  - computed_at is the real instant of the computation, never reset by a cache read ;
 *  - fresh while younger than the metric TTL ; past it, the last value is kept (10 × TTL) and served as « stale »
 *    only while another request recomputes it (stampede protection : one computation at a time per metric) ;
 *  - a failing computation is reported as an ERROR (distinct from « unavailable » and from « stale »), never cached,
 *    never turned into a 0 ;
 *  - forget() invalidates one metric at once (LC-2 : a business event refreshes exactly the metrics it affects,
 *    whatever their TTL) ;
 *  - LC-2 race guard : forget() bumps a per-metric GENERATION. A computation that started before the forget (it may
 *    have read the data as it was before the business fact) never stores its result as fresh : the next read
 *    computes again. An older value can therefore never overwrite the effect of a newer fact.
 */
final class CockpitMetricCache
{
    private const PREFIX = 'cockpit:metric:';

    /** @return array<string, mixed> */
    public function read(CockpitMetric $m): array
    {
        if ($m->resolve === null) { // declared unavailable : nothing to compute
            return $this->present($m, ['quality' => 'unavailable', 'reason' => $m->reason, 'value' => null, 'by_currency' => null, 'computed_at' => now()->toIso8601String()], 'fresh');
        }

        $key = self::PREFIX.$m->key;
        $entry = Cache::get($key);
        if ($entry !== null && $entry['fresh_until'] > now()->getTimestamp()) {
            return $this->present($m, $entry, 'fresh');
        }

        $lock = Cache::lock($key.':compute', 30);
        if (! $lock->get()) {
            if ($entry !== null) {
                return $this->present($m, $entry, 'stale');           // someone else is recomputing
            }
            $entry = $lock->block(10, fn () => Cache::get($key));    // first computation in flight : wait for it
            if ($entry !== null) {
                return $this->present($m, $entry, 'fresh');
            }
            $lock->get() || throw new \RuntimeException("cockpit metric {$m->key} : computation lock unavailable");
        }

        try {
            $generation = $this->generation($m->key);
            $fresh = $this->compute($m);
            if ($fresh === null) {
                return $entry !== null ? ['error' => true] + $this->present($m, $entry, 'stale') : $this->error($m);
            }
            if ($this->generation($m->key) !== $generation) {
                $fresh['fresh_until'] = 0; // invalidated while computing : kept as the last value, recomputed at the next read
            }
            Cache::put($key, $fresh, max($m->ttl * 10, 600));

            return $this->present($m, $fresh, 'fresh');
        } finally {
            $lock->release();
        }
    }

    public function forget(string $metricKey): void
    {
        Cache::forever(self::PREFIX.$metricKey.':gen', $this->generation($metricKey) + 1);
        Cache::forget(self::PREFIX.$metricKey);
    }

    private function generation(string $metricKey): int
    {
        return (int) Cache::get(self::PREFIX.$metricKey.':gen', 0);
    }

    /** @return array<string, mixed>|null null when the source failed */
    private function compute(CockpitMetric $m): ?array
    {
        try {
            $r = ($m->resolve)();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        $quality = $r['quality'] ?? $m->quality;

        return [
            'quality' => $quality,
            'reason' => $r['reason'] ?? ($quality === $m->quality ? $m->reason : null),
            'value' => $quality === 'unavailable' ? null : ($r['value'] ?? null),
            'by_currency' => $quality === 'unavailable' ? null : ($r['by_currency'] ?? null),
            'today' => $quality === 'unavailable' ? null : ($r['today'] ?? null), // owner : « 6, et +1 aujourd'hui »
            'computed_at' => now()->toIso8601String(),
            'fresh_until' => now()->getTimestamp() + $m->ttl,
        ];
    }

    /** @return array<string, mixed> */
    private function present(CockpitMetric $m, array $entry, string $freshness): array
    {
        return [
            'key' => $m->key, 'family' => $m->family, 'unit' => $m->unit, 'period' => $m->period,
            'quality' => $entry['quality'], 'reason' => $entry['reason'], 'freshness' => $freshness, 'error' => false,
            'value' => $entry['value'], 'by_currency' => $entry['by_currency'], 'today' => isset($entry['today']['day']) && $entry['today']['day'] === CockpitDailyMovements::currentDay() ? $entry['today'] : null, 'as_of' => $entry['computed_at'],
        ];
    }

    /** @return array<string, mixed> */
    private function error(CockpitMetric $m): array
    {
        return [
            'key' => $m->key, 'family' => $m->family, 'unit' => $m->unit, 'period' => $m->period,
            'quality' => $m->quality, 'reason' => null, 'freshness' => null, 'error' => true,
            'value' => null, 'by_currency' => null, 'as_of' => null,
        ];
    }
}
