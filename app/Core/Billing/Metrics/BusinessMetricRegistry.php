<?php

namespace App\Core\Billing\Metrics;

use App\Core\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * BILL-SEAT-01 — registry of the business metrics modules declare (same pattern as DocumentProofRegistry, ADR-819).
 *
 * A metric nobody registered, or a counter that fails, is UNDETERMINED (null) : a price computed on it is never 0
 * (DECISIONS « Règle de calcul »). No counter is ever invented here (Q6 : no `users` metric for Fleet).
 */
final class BusinessMetricRegistry
{
    /** @var array<string, class-string<BusinessMetric>> */
    private static array $metrics = [];

    /** @param class-string<BusinessMetric> $class */
    public static function register(string $class): void
    {
        self::$metrics[app($class)->key()] = $class;
    }

    public static function for(?string $key): ?BusinessMetric
    {
        return $key !== null && isset(self::$metrics[$key]) ? app(self::$metrics[$key]) : null;
    }

    /** The determined count, or null when the metric is unregistered or its counter failed (undetermined). */
    public static function count(Company $company, ?string $key, CarbonImmutable $at): ?MetricCount
    {
        $metric = self::for($key);
        if ($metric === null) {
            return null;
        }
        try {
            $count = $metric->count($company, $at->startOfDay());
        } catch (\Throwable $e) {
            Log::channel('billing')->critical('[seat] metric counter failed — price undetermined, never 0', [
                'company_id' => $company->id, 'metric' => $key, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $count->companyId === (int) $company->id ? $count : null; // a count of another company is never used
    }
}
