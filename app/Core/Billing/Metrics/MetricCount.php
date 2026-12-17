<?php

namespace App\Core\Billing\Metrics;

/** BILL-SEAT-01 — a determined count of a business metric for one company on one day (aggregates only, no personal data). */
final class MetricCount
{
    /** @param array<string, int> $breakdown */
    public function __construct(
        public readonly string $metric,
        public readonly int $companyId,
        public readonly string $at,
        public readonly int $quantity,
        public readonly array $breakdown = [],
    ) {}
}
