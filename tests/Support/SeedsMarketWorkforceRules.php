<?php

namespace Tests\Support;

/**
 * C2.2.1 (ADR-907) — a company in a CONFIGURED Market : the seeded FR workforce values (all « to review »). Publishing in a
 * Market where no labour rule is configured now needs an explicit acknowledgement ; tests about other features publish
 * in a configured Market instead.
 */
trait SeedsMarketWorkforceRules
{
    protected function seedMarketWorkforceRules(string $market = 'FR'): void
    {
        \App\Core\Markets\Market::updateOrCreate(['key' => $market], ['name' => $market, 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => strtolower($market), 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
    }
}
