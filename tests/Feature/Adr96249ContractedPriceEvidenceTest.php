<?php

namespace Tests\Feature;

use App\Core\Billing\ContractedPriceEvidence;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\ReadModels\PlanPricingGovernanceService;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Plans\Plan;
use App\Modules\Platform\Billing\UseCases\ApproveSubscriptionUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-962.49 (F1) — an established, unchanged contract renews without a human ; the tariff review keeps only what
 * is not proven, with the exact reason. The catalog is never proof (ADR-593) : only the subscription's own history.
 */
class Adr96249ContractedPriceEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Plan::where('key', 'pro')->update(['price_monthly' => 3000, 'price_yearly' => 30000]);
    }

    private function sub(string $slug, ?string $source, ?int $cents, string $status = 'active'): Subscription
    {
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'market_key' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $id = DB::table('subscriptions')->insertGetId([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => $status, 'is_current' => $status === 'pending' ? null : 1,
            'current_period_start' => now()->subMonth(), 'current_period_end' => now()->subDays(2),
            'plan_price_cents' => $cents, 'plan_price_source' => $source, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Subscription::find($id);
    }

    /** A finalized invoice of this subscription for [start, end) with these plan lines (unit amounts). */
    private function invoice(Subscription $sub, string $start, string $end, array $planAmounts, string $lineType = 'plan'): Invoice
    {
        $draft = InvoiceIssuer::createDraft($sub->company, $sub->id, $start, $end);
        foreach ($planAmounts as $a) {
            InvoiceIssuer::addLine($draft, $lineType, 'Pro', $a);
        }

        return InvoiceIssuer::finalize($draft, true);
    }

    public function test_full_period_history_equal_to_the_snapshot_is_proof(): void
    {
        $sub = $this->sub('co-proof', 'provisional', 2900);
        $this->invoice($sub, '2026-09-01', '2026-10-01', [2900]);
        $this->invoice($sub, '2026-10-01', '2026-11-01', [2900]);

        $e = ContractedPriceEvidence::evaluate($sub);
        $this->assertTrue($e['proven']);
        $this->assertCount(2, $e['invoice_ids']);
    }

    public function test_what_is_not_proof(): void
    {
        $this->assertSame('missing_snapshot', ContractedPriceEvidence::evaluate($this->sub('co-null', null, null))['reason']);
        $this->assertSame('no_billing_history', ContractedPriceEvidence::evaluate($this->sub('co-none', 'provisional', 2900))['reason']);

        $prorated = $this->sub('co-prorata', 'provisional', 2900);
        $this->invoice($prorated, '2026-10-15', '2026-11-01', [1500]);
        $this->assertSame('no_full_period_invoice', ContractedPriceEvidence::evaluate($prorated)['reason'], 'a prorated period proves nothing');

        $other = $this->sub('co-other', 'provisional', 2900);
        $this->invoice($other, '2026-10-01', '2026-11-01', [2500]);
        $this->assertSame('history_mismatch', ContractedPriceEvidence::evaluate($other)['reason'], 'billed amount differs from the snapshot');

        $changing = $this->sub('co-changing', 'provisional', 2900);
        $this->invoice($changing, '2026-09-01', '2026-10-01', [2500]);
        $this->invoice($changing, '2026-10-01', '2026-11-01', [2900]);
        $this->assertSame('history_mismatch', ContractedPriceEvidence::evaluate($changing)['reason'], 'amounts differ over time');

        $legacy = $this->sub('co-legacy', 'provisional', 2900);
        $this->invoice($legacy, '2026-10-01', '2026-11-01', [990], 'subscription'); // the DEV demo history
        $this->assertSame('history_mismatch', ContractedPriceEvidence::evaluate($legacy)['reason'], 'no plan line');

        $catalog = $this->sub('co-catalog', 'provisional', 3000); // equal to the CURRENT catalog, no history
        $this->assertFalse(ContractedPriceEvidence::evaluate($catalog)['proven'], 'the catalog is never proof');
    }

    public function test_renewal_promotes_a_proven_contract_audits_it_and_bills_without_approval(): void
    {
        $sub = $this->sub('co-renew', 'provisional', 2900);
        $start = $sub->current_period_start->copy()->subMonthNoOverflow();
        $this->invoice($sub, $start->toDateString(), $sub->current_period_start->toDateString(), [2900]);
        $this->invoice($sub, $sub->current_period_start->toDateString(), $sub->current_period_end->toDateString(), [2900]);

        Artisan::call('billing:renew', ['--ids' => (string) $sub->id]);

        $sub->refresh();
        $this->assertSame('reconstructed', $sub->plan_price_source);
        $this->assertSame(2900, (int) $sub->plan_price_cents, 'the amount never changes');
        $this->assertFalse((bool) data_get($sub->metadata, 'pricing_review_required', false));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'subscription.contracted_price_reconstructed', 'target_id' => (string) $sub->id]);
        $new = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->orderByDesc('id')->first();
        $this->assertSame(2900, (int) $new->lines()->where('type', 'plan')->value('unit_amount'), 'billed at the contracted price, not the catalog (3000)');
        $this->assertSame(3, Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->count());
    }

    public function test_renewal_keeps_an_unproven_contract_in_review_with_its_exact_reason(): void
    {
        $sub = $this->sub('co-hold', 'provisional', 2900);
        $this->invoice($sub, '2026-10-01', '2026-11-01', [990], 'subscription');

        Artisan::call('billing:renew', ['--ids' => (string) $sub->id]);

        $sub->refresh();
        $this->assertSame('provisional', $sub->plan_price_source);
        $this->assertSame('history_mismatch', data_get($sub->metadata, 'pricing_review_reason'));
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->count(), 'no invoice, no blind billing');
        $row = collect(PlanPricingGovernanceService::reviewSubscriptions())->firstWhere('subscription_id', $sub->id);
        $this->assertSame('history_mismatch', $row['review_reason']);
    }

    public function test_reconstruct_command_promotes_a_matching_proven_snapshot(): void
    {
        $sub = $this->sub('co-cmd', 'provisional', 2900);
        $this->invoice($sub, '2026-10-01', '2026-11-01', [2900]);

        Artisan::call('billing:reconstruct-contracted-price');
        $this->assertSame('provisional', $sub->fresh()->plan_price_source, 'dry-run writes nothing');

        Artisan::call('billing:reconstruct-contracted-price', ['--apply' => true]);
        $this->assertSame('reconstructed', $sub->fresh()->plan_price_source);
    }

    public function test_approval_without_a_contracted_price_is_refused_with_an_explanation(): void
    {
        $pending = $this->sub('co-pending', null, null, 'pending');

        try {
            app(ApproveSubscriptionUseCase::class)->execute($pending->id);
            $this->fail('approval must be refused');
        } catch (ValidationException $e) {
            $message = $e->errors()['subscription'][0];
            $this->assertNotSame('platformBilling.approval.missingContractedPrice', $message, 'a sentence, not a key');
            $this->assertSame(__('platformBilling.approval.missingContractedPrice'), $message);
        }

        $this->assertSame('pending', $pending->fresh()->status);
        $ids = collect(PlanPricingGovernanceService::reviewSubscriptions())->pluck('subscription_id');
        $this->assertTrue($ids->contains($pending->id), 'the request is listed where its price can be confirmed');
    }

    public function test_approval_with_its_snapshot_keeps_it(): void
    {
        $pending = $this->sub('co-pending-ok', 'subscribed', 2900, 'pending');

        $approved = app(ApproveSubscriptionUseCase::class)->execute($pending->id);

        $this->assertSame('active', $approved->status);
        $this->assertSame(2900, (int) $approved->plan_price_cents);
        $this->assertSame('subscribed', $approved->plan_price_source);
    }
}
