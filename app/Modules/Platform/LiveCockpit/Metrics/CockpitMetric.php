<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use Closure;

/**
 * ADR-967.6 (LC-1) — one metric : WHAT is measured (the widgets say HOW it is shown).
 *
 *  - quality  : canonical (exact, for a written definition) | estimated (legitimate, documented approximation) |
 *               unavailable (not measured : value null, never 0). A calculation bug is NEVER an estimate.
 *  - unit     : count | money (always per currency, never summed across currencies) | state | series | breakdown
 *  - period   : instant | rolling_5m | rolling_7d | rolling_30d | months_12 — written on screen, never « this month »
 *               when the window is rolling
 *  - permission : the permission of the existing source screen, checked BEFORE any computation or cache read
 *  - source   : the canonical service it reads (shown to operators ; no business computation of its own)
 *  - ttl      : freshness guaranteed (seconds) ; afterwards the last value is served as « stale », never silently
 *  - resolve  : returns ['value' => mixed, 'by_currency' => ?array] or ['quality' => 'unavailable', 'reason' => …]
 *               (a resolver may downgrade its quality at run time, e.g. several currencies)
 */
final class CockpitMetric
{
    public const QUALITIES = ['canonical', 'estimated', 'unavailable'];

    public function __construct(
        public readonly string $key,
        public readonly string $family,
        public readonly string $unit,
        public readonly string $period,
        public readonly string $quality,
        public readonly string $permission,
        public readonly string $source,
        public readonly int $ttl,
        public readonly ?Closure $resolve = null,
        public readonly ?string $reason = null,
    ) {}

    /** Device capability : fine-grained, one per metric (LC-3 : a device shows only what its capabilities cover). */
    public function capability(): string
    {
        return 'cockpit.metric.'.$this->key;
    }

    /** @return array<string, mixed> catalog entry, without any value */
    public function describe(): array
    {
        return [
            'key' => $this->key, 'family' => $this->family, 'unit' => $this->unit, 'period' => $this->period,
            'quality' => $this->quality, 'reason' => $this->reason, 'source' => $this->source,
            'permission' => $this->permission, 'ttl' => $this->ttl, 'capability' => $this->capability(),
        ];
    }

    public static function unavailable(string $key, string $family, string $unit, string $period, string $permission, string $reason, string $source = '—'): self
    {
        return new self($key, $family, $unit, $period, 'unavailable', $permission, $source, 3600, null, $reason);
    }
}
