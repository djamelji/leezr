<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Platform\Models\PlatformUser;

/**
 * ADR-967.6 (LC-1) — the closed registry of Live Cockpit metrics. A metric is visible (catalog) and computed (values)
 * only for an operator holding its source permission ; view_live_cockpit is checked upstream by the route.
 */
final class CockpitMetricRegistry
{
    public const MAX_KEYS_PER_CALL = 50;

    /** @var array<string, CockpitMetric>|null */
    private ?array $metrics = null;

    /** @return array<string, CockpitMetric> */
    public function all(): array
    {
        if ($this->metrics === null) {
            $this->metrics = [];
            foreach ([...CommercialMetrics::all(), ...FinanceMetrics::all(), ...OperationsMetrics::all()] as $m) {
                if (isset($this->metrics[$m->key])) {
                    throw new \LogicException("Duplicate cockpit metric {$m->key}");
                }
                $this->metrics[$m->key] = $m;
            }
        }

        return $this->metrics;
    }

    public function get(string $key): ?CockpitMetric
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, CockpitMetric> the metrics this operator may see — never more */
    public function forOperator(PlatformUser $operator): array
    {
        $held = [];

        return array_filter($this->all(), function (CockpitMetric $m) use ($operator, &$held) {
            return $held[$m->permission] ??= $operator->hasPermission($m->permission);
        });
    }
}
