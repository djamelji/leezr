<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Payment;
use App\Core\Billing\ReadModels\NextDueReadService;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-962.50 (F3) — « Prochaine échéance » : states read from existing data, never a planned charge invented from a
 * due date, and financial details served under view_billing only (not widened to view_companies).
 */
class Adr96250NextDueTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        $this->company = Company::create(['name' => 'Due Co', 'slug' => 'due-co', 'market_key' => 'FR', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
    }

    private function sub(array $attrs = []): Subscription
    {
        $id = DB::table('subscriptions')->insertGetId(array_merge([
            'company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'is_current' => 1,
            'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
            'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'provider' => 'internal', 'created_at' => now(), 'updated_at' => now(),
        ], $attrs));

        return Subscription::find($id);
    }

    private function card(): void
    {
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_payment_method_id' => 'pm_due',
            'method_key' => 'card', 'label' => 'Visa •••• 4242', 'is_default' => true, 'metadata' => []]);
    }

    private function read(): array
    {
        return NextDueReadService::forCompany($this->company->fresh());
    }

    public function test_a_healthy_renewal_says_when_how_much_and_how(): void
    {
        $sub = $this->sub();
        $this->card();

        $r = $this->read();
        $this->assertSame('renewal', $r['kind']);
        $this->assertSame($sub->current_period_end->toIso8601String(), $r['due_date']);
        $this->assertSame(2900, $r['amount_excl_tax_cents']);
        $this->assertTrue($r['price_proven']);
        $this->assertSame('Visa •••• 4242', $r['settlement']['method']['label']);
        $this->assertNull($r['settlement']['scheduled_debit_date'], 'a due date is never shown as a planned debit');
        $this->assertSame('ok', $r['state']);
        $this->assertSame('none', $r['next_action']);
    }

    public function test_an_unproven_price_is_blocked_with_its_reason(): void
    {
        // Unprovable : taken before price changes were audited (ADR-588), plan modified since — no history, no catalogue proof
        $this->sub(['plan_price_source' => 'provisional', 'created_at' => '2026-09-01 10:00:00']);
        \App\Core\Plans\Plan::where('key', 'pro')->update(['updated_at' => now()]);
        $this->card();

        $r = $this->read();
        $this->assertSame('blocked', $r['state']);
        $this->assertSame('no_billing_history', $r['reason']);
        $this->assertSame('confirm_price', $r['next_action']);
    }

    public function test_a_refused_payment_shows_the_planned_retry_and_the_last_attempt(): void
    {
        $sub = $this->sub(['status' => 'past_due']);
        $this->card();
        $draft = InvoiceIssuer::createDraft($this->company, $sub->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro', 2900);
        $inv = InvoiceIssuer::finalize($draft, true);
        $inv->update(['status' => 'overdue', 'next_retry_at' => now()->addDay()]);
        Payment::create(['company_id' => $this->company->id, 'subscription_id' => $sub->id, 'invoice_id' => $inv->id, 'amount' => $inv->amount_due,
            'currency' => 'EUR', 'status' => 'failed', 'provider' => 'stripe', 'provider_payment_id' => 'pi_refused_1']);

        $r = $this->read();
        $this->assertSame('retry_planned', $r['state']);
        $this->assertSame('payment_refused', $r['reason']);
        $this->assertSame('automatic_retry', $r['next_action']);
        $this->assertNotNull($r['next_action_at']);
        $this->assertSame('failed', $r['last_attempt']['status']);
        $this->assertSame('pi_refused_1', $r['last_attempt']['reference']);
        $this->assertSame($inv->number, $r['last_attempt']['invoice_number']);
    }

    public function test_no_payment_method_is_said(): void
    {
        $this->sub();

        $r = $this->read();
        $this->assertSame('no_payment_method', $r['state']);
        $this->assertSame('add_payment_method', $r['next_action']);
        $this->assertNull($r['settlement']['method']);
    }

    public function test_a_suspended_subscription_is_still_shown(): void
    {
        $this->sub(['status' => 'suspended', 'is_current' => null]);
        $this->company->update(['status' => 'suspended']);

        $r = $this->read();
        $this->assertTrue($r['has_subscription']);
        $this->assertSame('suspended', $r['state']);
    }

    public function test_served_under_view_billing_only(): void
    {
        $this->sub();
        $url = "/api/platform/billing/companies/{$this->company->id}/next-due";

        $role = PlatformRole::create(['key' => 'companies_reader_96250', 'name' => 'Companies reader']);
        $role->permissions()->sync(PlatformPermission::where('key', 'view_companies')->pluck('id')->all());
        $reader = PlatformUser::create(['first_name' => 'Read', 'last_name' => 'Er', 'email' => 'reader96250@test.com', 'password' => 'P@ssw0rd!Strong']);
        $reader->roles()->attach($role);
        $this->actingAs($reader, 'platform')->getJson($url)->assertForbidden();

        $billing = PlatformRole::create(['key' => 'billing_reader_96250', 'name' => 'Billing reader']);
        $billing->permissions()->sync(PlatformPermission::where('key', 'view_billing')->pluck('id')->all());
        $biller = PlatformUser::create(['first_name' => 'Bill', 'last_name' => 'Er', 'email' => 'biller96250@test.com', 'password' => 'P@ssw0rd!Strong']);
        $biller->roles()->attach($billing);
        $this->actingAs($biller, 'platform')->getJson($url)->assertOk()->assertJsonPath('state', 'no_payment_method')->assertJsonPath('amount_excl_tax_cents', 2900);
    }
}
