<?php

namespace App\Core\Markets;

/**
 * CU (ADR-907) — THE currency of a company : its Market's currency. Never a hard-coded « EUR » (companies have no
 * currency column : every `$company->currency ?? 'EUR'` silently gave euros to any Market). No Market or no currency
 * → an explicit refusal, never another country's currency.
 */
final class MarketCurrency
{
    public static function ofCompany(?int $companyId): string
    {
        $currency = CompanyMarket::of($companyId)?->currency;
        if (! is_string($currency) || $currency === '') {
            throw new \DomainException(__('validation.market_currency_missing'));
        }

        return $currency;
    }
}
