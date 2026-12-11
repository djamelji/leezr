<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Billing audit lot 3 (ADR-962.86) — one renewal invoice per subscription period, guaranteed by the database. */
class RenewalInvoiceUniquenessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
    }

    private function due(): Subscription
    {
        $company = Company::create(['name' => 'Uniq', 'slug' => 'uniq-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'address_country_code' => 'FR', 'plan_key' => 'pro']);

        return Subscription::create([
            'company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => true, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed',
            'current_period_start' => now()->subMonth()->subDays(2), 'current_period_end' => now()->subDays(2),
        ]);
    }

    public function test_the_renewal_invoice_carries_its_period_key_and_is_issued_once(): void
    {
        $sub = $this->due();
        Artisan::call('billing:renew');
        Artisan::call('billing:renew');

        $invoices = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->get();
        $this->assertCount(1, $invoices);
        $this->assertStringStartsWith("renewal:{$sub->id}:", $invoices->first()->renewal_key);
    }

    public function test_the_database_refuses_a_second_renewal_for_the_same_period(): void
    {
        $sub = $this->due();
        Artisan::call('billing:renew');
        $key = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->value('renewal_key');

        $this->expectException(UniqueConstraintViolationException::class);
        InvoiceIssuer::createDraft($sub->company, $sub->id)->forceFill(['renewal_key' => $key])->save();
    }

    public function test_a_voided_renewal_frees_its_period(): void
    {
        $sub = $this->due();
        Artisan::call('billing:renew');
        $invoice = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->first();
        $key = $invoice->renewal_key;

        $invoice->forceFill(['status' => 'void', 'voided_at' => now()])->save();
        $this->assertNull($invoice->fresh()->renewal_key);

        $again = InvoiceIssuer::createDraft($sub->company, $sub->id)->forceFill(['renewal_key' => $key]);
        $again->save();
        $this->assertSame($key, $again->fresh()->renewal_key);
    }
}
