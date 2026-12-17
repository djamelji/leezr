<?php

namespace App\Core\Modules\Pricing;

/** BILL-SEAT-01 — a price that cannot be determined is refused, never read as 0 (P1 → P5). */
final class UndeterminedPriceException extends \InvalidArgumentException
{
    public function __construct(public readonly string $moduleKey, public readonly string $reason)
    {
        parent::__construct("pricing_undetermined: module '{$moduleKey}' ({$reason}).");
    }
}
