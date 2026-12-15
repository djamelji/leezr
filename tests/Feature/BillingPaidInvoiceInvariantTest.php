<?php

namespace Tests\Feature;

use App\Core\Billing\CreditNote;
use App\Core\Billing\Invoice;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-MF3B-C (P0) — invariant : a paid invoice owes nothing, and a credit note never gives back more than its invoice.
 * Applied to what the application and the demo data produce (FinanceDemoSeeder). Historical rows already stored are
 * NOT touched by this test — it guards what is produced from now on.
 */
class BillingPaidInvoiceInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_finance_data_respects_the_paid_and_credit_invariants(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        $company = Company::create(['name' => 'Leezr Logistics', 'slug' => 'leezr-logistics', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        \App\Core\Billing\Subscription::create(['company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->endOfMonth()]);

        $this->seed(\Database\Seeders\FinanceDemoSeeder::class);

        $this->assertGreaterThan(0, Invoice::withoutGlobalScopes()->where('status', 'paid')->count(), 'the seeder produced paid invoices');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('status', 'paid')->where('amount_due', '<>', 0)->count(), 'a paid invoice owes nothing');

        foreach (CreditNote::query()->whereNotNull('invoice_id')->get() as $cn) {
            $this->assertLessThanOrEqual((int) Invoice::withoutGlobalScopes()->find($cn->invoice_id)->amount, (int) $cn->amount, 'a credit note never exceeds its invoice');
        }
    }
}
