<?php

namespace Tests\Feature;

use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Plans\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Billing audit lot 3 (ADR-962.86) — contracted-price reconciliation report. Replaces ADR-589, which OVERWROTE the
 * contracted amount with the first invoice's line : an amount is never changed any more, a contradiction is never
 * overridden, only PROVEN provenances are promoted (with --apply), the report is idempotent.
 */
class ReconstructContractedPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Plan::where('key', 'pro')->update(['price_monthly' => 3000, 'price_yearly' => 30000, 'updated_at' => now()]);
    }

    private function sub(string $slug, ?int $cents, string $source = 'provisional', $createdAt = null): Subscription
    {
        $createdAt ??= now()->subDays(20);
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'market_key' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $id = DB::table('subscriptions')->insertGetId([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'is_current' => 1,
            'current_period_start' => now()->subMonth(), 'current_period_end' => now()->addDays(2),
            'plan_price_cents' => $cents, 'plan_price_source' => $source, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return Subscription::find($id);
    }

    private function fullInvoice(Subscription $sub, int $amount): void
    {
        $draft = InvoiceIssuer::createDraft($sub->company, $sub->id, '2026-10-01', '2026-11-01');
        InvoiceIssuer::addLine($draft, 'plan', 'Pro', $amount);
        InvoiceIssuer::finalize($draft, true);
    }

    private function report(bool $apply = false): array
    {
        Artisan::call('billing:reconcile-contracted-prices', array_filter(['--json' => true, '--apply' => $apply]));

        return json_decode(Artisan::output(), true);
    }

    public function test_the_report_classifies_without_writing_and_never_changes_an_amount(): void
    {
        $this->sub('co-reliable', 3000, 'subscribed');
        $byHistory = $this->sub('co-history', 2900);
        $this->fullInvoice($byHistory, 2900);
        $byCatalogue = $this->sub('co-catalogue', 3000);
        $contradicted = $this->sub('co-contradicted', 5000);
        $this->fullInvoice($contradicted, 3000); // billed 3000, snapshot says 5000 : never overridden
        $unknown = $this->sub('co-unknown', 3000, 'provisional', '2026-09-01'); // before audits, plan modified since

        $r = $this->report();
        $this->assertSame('dry-run', $r['mode']);
        $this->assertSame(['reliable' => 1, 'proven' => 2, 'promoted' => 0, 'contradicted' => 1, 'indeterminable' => 1], $r['counts']);
        $rows = collect($r['rows'])->keyBy('subscription_id');
        $this->assertSame('reconstructed', $rows[$byHistory->id]['proposed_source']);
        $this->assertSame('catalog_at_subscription', $rows[$byCatalogue->id]['proposed_source']);
        $this->assertSame('history_mismatch', $rows[$contradicted->id]['reason']);
        $this->assertSame('no_billing_history', $rows[$unknown->id]['reason']);
        $this->assertSame('provisional', $byHistory->fresh()->plan_price_source, 'dry-run writes nothing');
        $this->assertDatabaseMissing('platform_audit_logs', ['action' => 'subscription.contracted_price_reconstructed']);

        $applied = $this->report(true);
        $this->assertSame(2, $applied['counts']['promoted']);
        $this->assertSame('reconstructed', $byHistory->fresh()->plan_price_source);
        $this->assertSame('catalog_at_subscription', $byCatalogue->fresh()->plan_price_source);
        $this->assertSame(5000, (int) $contradicted->fresh()->plan_price_cents, 'a contradiction is never overridden');
        $this->assertSame('provisional', $contradicted->fresh()->plan_price_source);
        $this->assertSame(2, \App\Core\Audit\PlatformAuditLog::where('action', 'subscription.contracted_price_reconstructed')->count());

        // idempotent : the promoted ones are now reliable, nothing more is written
        $again = $this->report(true);
        $this->assertSame(['reliable' => 3, 'proven' => 0, 'promoted' => 0, 'contradicted' => 1, 'indeterminable' => 1], $again['counts']);
        $this->assertSame(2, \App\Core\Audit\PlatformAuditLog::where('action', 'subscription.contracted_price_reconstructed')->count());
    }

    public function test_the_former_command_name_still_answers_with_a_dry_run(): void
    {
        $this->sub('co-alias', 3000);
        Artisan::call('billing:reconstruct-contracted-price');
        $this->assertStringContainsString('[DRY-RUN] reliable=0 proven=1 promoted=0', Artisan::output());
    }
}
