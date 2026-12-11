<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Billing audit lot 3 — the renewed period starts where the previous one really ended (ADR-632 convention) : a legacy
 * inclusive end 30/11 23:59:59 renews 01/12 → 01/01 (exclusive), not « 30/11 → 30/12 ».
 */
class RenewalPeriodBoundsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Carbon::setTestNow('2026-12-12 00:00:04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sub(string $start, string $end): Subscription
    {
        $c = Company::create(['name' => 'Bounds', 'slug' => 'bounds-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'address_country_code' => 'FR', 'plan_key' => 'pro']);

        return Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => true, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'current_period_start' => $start, 'current_period_end' => $end]);
    }

    public function test_a_legacy_inclusive_end_renews_from_the_next_midnight(): void
    {
        $sub = $this->sub('2026-11-01 00:00:00', '2026-11-30 23:59:59');
        Artisan::call('billing:renew');

        $invoice = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->firstOrFail();
        $this->assertSame('2026-12-01 00:00:00', $invoice->period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 00:00:00', $invoice->period_end->format('Y-m-d H:i:s'));
        $this->assertSame(2900, (int) $invoice->lines()->where('type', 'plan')->value('unit_amount'), 'a full month, no prorata');
    }

    public function test_a_midnight_end_is_already_exclusive(): void
    {
        $sub = $this->sub('2026-11-01 00:00:00', '2026-12-01 00:00:00');
        Artisan::call('billing:renew');

        $invoice = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->firstOrFail();
        $this->assertSame('2026-12-01 00:00:00', $invoice->period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 00:00:00', $invoice->period_end->format('Y-m-d H:i:s'));
    }
}
