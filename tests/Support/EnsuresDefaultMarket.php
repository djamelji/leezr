<?php

namespace Tests\Support;

/**
 * CU (ADR-907) — tests whose companies have no `market_key` relied on a silent French fallback. The product rule is
 * « a company without a Market follows the Market Platform declared as default » : this provides that reference row
 * (as `system:sync` does in every environment), nothing more.
 */
trait EnsuresDefaultMarket
{
    protected function ensureDefaultMarket(): void
    {
        \App\Core\Markets\Market::query()->updateOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR',
            'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '', 'is_default' => true]);
    }
}
