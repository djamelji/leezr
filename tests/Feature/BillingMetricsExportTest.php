<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\Subscription;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-311: Prometheus metrics export tests.
 */
class BillingMetricsExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
    }

    public function test_metrics_requires_valid_token(): void
    {
        config(['billing.metrics.token' => 'secret-token']);

        $response = $this->getJson('/api/platform/billing/metrics-export');

        $response->assertStatus(403);
    }

    public function test_metrics_returns_prometheus_format(): void
    {
        config(['billing.metrics.token' => 'secret-token']);

        $response = $this->getJson('/api/platform/billing/metrics-export', [
            'Authorization' => 'Bearer secret-token',
        ]);

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->assertStringContainsString('billing_subscriptions_total', $response->getContent());
        $this->assertStringContainsString('billing_invoices_total', $response->getContent());
    }

    public function test_metrics_counts_match_database(): void
    {
        config(['billing.metrics.token' => 'secret-token']);

        $company = Company::create([
            'name' => 'Metrics Co',
            'slug' => 'metrics-co',
            'plan_key' => 'starter',
            'status' => 'active',
            'market_key' => 'FR',
            'jobdomain_key' => 'logistique',
        ]);

        Subscription::create([
            'company_id' => $company->id,
            'plan_key' => 'starter',
            'billing_interval' => 'monthly',
            'status' => 'active',
            'is_current' => true,
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
            'amount' => 2900,
            'currency' => 'EUR',
        ]);

        Invoice::create([
            'company_id' => $company->id,
            'status' => 'open',
            'subtotal' => 2900,
            'amount' => 2900,
            'amount_due' => 2900,
            'currency' => 'EUR',
        ]);

        $response = $this->getJson('/api/platform/billing/metrics-export', [
            'Authorization' => 'Bearer secret-token',
        ]);

        $content = $response->getContent();

        $this->assertStringContainsString('billing_subscriptions_total{status="active"} 1', $content);
        $this->assertStringContainsString('billing_invoices_total{status="open"} 1', $content);
    }

    /** LC-1 audit (2026-12-12) — revenue from the REVENUE account (credit − debit) and wallets from cached_balance, per currency */
    public function test_revenue_and_wallets_are_read_from_the_real_columns_per_currency(): void
    {
        config(['billing.metrics.token' => 'secret-token']);
        $company = Company::create(['name' => 'Rev Co', 'slug' => 'rev-co', 'plan_key' => 'starter', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $entry = fn (string $code, int $debit, int $credit, string $currency, string $at) => \App\Core\Billing\LedgerEntry::create(['company_id' => $company->id, 'entry_type' => 'test',
            'account_code' => $code, 'debit' => $debit, 'credit' => $credit, 'currency' => $currency, 'reference_type' => 'invoice', 'reference_id' => 1, 'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'recorded_at' => $at]);
        $entry('REVENUE', 0, 2900, 'EUR', now()->toDateTimeString());
        $entry('REVENUE', 400, 0, 'EUR', now()->toDateTimeString());
        $entry('REVENUE', 0, 5000, 'CHF', now()->toDateTimeString());
        $entry('REVENUE', 0, 9999, 'EUR', now()->subMonths(2)->toDateTimeString()); // a previous month
        $entry('AR', 2900, 0, 'EUR', now()->toDateTimeString()); // another account
        \App\Core\Billing\CompanyWallet::create(['company_id' => $company->id, 'currency' => 'EUR', 'cached_balance' => 1234]);

        $body = $this->get('/api/platform/billing/metrics-export', ['Authorization' => 'Bearer secret-token'])->assertOk()->getContent();
        $this->assertStringContainsString('billing_revenue_month_cents{currency="EUR"} 2500', $body);
        $this->assertStringContainsString('billing_revenue_month_cents{currency="CHF"} 5000', $body);
        $this->assertStringContainsString('billing_wallet_balance_total_cents{currency="EUR"} 1234', $body);
    }
}
