<?php

namespace App\Core\Workforce;

use Database\Seeders\LeaveTypeSeeder;

/**
 * RC (doc 40) — a Market is READY for Workforce only when the product carries its own reference leave types for it
 * (FR today ; GB falls back to FR and is NOT ready). Until then, Workforce modules can not be ACTIVATED for a company of
 * that Market (new activations only : an activation already in place is never withdrawn). Its dated working-time rules
 * are shown beside it in Platform › Référentiels ; no legal rule is invented here.
 */
final class WorkforceMarketReadiness
{
    public static function isWorkforceModule(string $moduleKey): bool
    {
        return $moduleKey === 'workforce' || str_starts_with($moduleKey, 'workforce_');
    }

    public static function ready(?string $marketKey): bool
    {
        // a company without a Market follows the default Market (as the rest of the product) : never blocked by omission
        $marketKey ??= \App\Core\Markets\Market::query()->where('is_default', true)->value('key') ?? 'FR';

        return LeaveTypeSeeder::hasOwnTypes($marketKey);
    }
}
