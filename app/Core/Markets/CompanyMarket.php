<?php

namespace App\Core\Markets;

use Illuminate\Support\Facades\DB;

/**
 * CU (ADR-907) — THE Market of a company : its own `market_key`, else the Market Platform DECLARED as default
 * (`markets.is_default`, data — the product rule « a company without a Market follows the default Market »), else none.
 * Never a hard-coded « FR ». Every Workforce consumer (zone, currency, rules, readiness) resolves through here.
 */
final class CompanyMarket
{
    /** @return object{key: string, timezone: ?string, currency: ?string}|null */
    public static function of(?int $companyId): ?object
    {
        $key = $companyId ? DB::table('companies')->where('id', $companyId)->value('market_key') : null;
        $q = DB::table('markets')->select('key', 'timezone', 'currency');
        $market = $key ? (clone $q)->where('key', $key)->first() : null;

        return $market ?: (clone $q)->where('is_default', true)->first();
    }

    public static function keyOf(?int $companyId): ?string
    {
        return self::of($companyId)?->key;
    }
}
