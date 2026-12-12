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
use Tests\Support\GivesFinancialBasis;
use Tests\TestCase;

/**
 * ADR-962.49 (F1) — an established, unchanged contract renews without a human ; the tariff review keeps only what
 * is not proven, with the exact reason. The catalog is never proof (ADR-593) : only the subscription's own history.
 */
class Adr96249ContractedPriceEvidenceTest extends TestCase
{
    use RefreshDatabase, GivesFinancialBasis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Plan::where('key', 'pro')->update(['price_monthly' => 3000, 'price_yearly' => 30000]);
    }

    private function sub(string $slug, ?string $source, ?int $cents, string $status = 'active', $createdAt = null): Subscription
    {
        $createdAt ??= now();
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'market_key' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $id = DB::table('subscriptions')->insertGetId([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => $status, 'is_current' => $status === 'pending' ? null : 1,
            'current_period_start' => now()->subMonth(), 'current_period_end' => now()->subDays(2),
            'plan_price_cents' => $cents, 'plan_price_source' => $source, 'created_at' => $createdAt, 'updated_at' => $createdAt,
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
        // billing audit lot 3 : without history, the price published on the subscription day is the other evidence — here it differs
        $this->assertSame('catalog_mismatch', ContractedPriceEvidence::evaluate($this->sub('co-none', 'provisional', 2900))['reason']);

        $prorated = $this->sub('co-prorata', 'provisional', 2900);
        $this->invoice($prorated, '2026-10-15', '2026-11-01', [1500]);
        $this->assertFalse(ContractedPriceEvidence::evaluate($prorated)['proven'], 'a prorated period proves nothing (and 2900 is not the published 3000)');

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

        // the CURRENT catalog is never proof : the plan changed after the subscription (audited), the snapshot equals the new price
        $changed = $this->sub('co-catalog', 'provisional', 3000, 'active', now()->subDays(20));
        $this->publicPriceChange(2500, 3000, now()->subDays(10));
        $this->assertSame('catalog_mismatch', ContractedPriceEvidence::evaluate($changed)['reason'], 'the current catalog is never proof');

        // subscribed before price changes were audited, plan modified since : not provable
        $old = $this->sub('co-old', 'provisional', 3000, 'active', \Carbon\Carbon::parse('2026-09-01'));
        $this->assertSame('no_billing_history', ContractedPriceEvidence::evaluate($old)['reason'], 'an unaudited period proves nothing');
    }

    private function publicPriceChange(int $from, int $to, $at): void
    {
        $plan = \App\Core\Plans\Plan::where('key', 'pro')->first();
        $log = \App\Core\Audit\PlatformAuditLog::create(['action' => 'plan.public_price_changed', 'target_type' => 'plan', 'target_id' => (string) $plan->id,
            'actor_type' => 'system', 'severity' => 'warning', 'created_at' => $at, 'diff_before' => ['price_monthly' => $from, 'price_yearly' => $from * 10], 'diff_after' => ['price_monthly' => $to, 'price_yearly' => $to * 10]]);
        $log->forceFill(['created_at' => $at])->save();
    }

    /** Billing audit lot 3 (2026-12-11) — the price published on the subscription day (audited catalogue history) is proof. */
    public function test_the_price_published_on_the_subscription_day_is_proof(): void
    {
        // subscribed before audits, but the plan was never modified since : the current price was the published one
        \App\Core\Plans\Plan::where('key', 'pro')->update(['updated_at' => \Carbon\Carbon::parse('2026-08-01')]);
        $legacy = $this->sub('co-legacy-untouched', 'provisional', 3000, 'active', \Carbon\Carbon::parse('2026-09-01'));
        $this->assertTrue(ContractedPriceEvidence::evaluate($legacy)['proven']);

        // no change since : the published price is the current one
        $same = $this->sub('co-same', 'provisional', 3000, 'active', now()->subDays(20));
        $e = ContractedPriceEvidence::evaluate($same);
        $this->assertTrue($e['proven']);
        $this->assertSame('proven_by_catalog_at_subscription', $e['reason']);

        // the plan went up AFTER the subscription : the old published price (audit « before ») is the contract — kept
        $kept = $this->sub('co-kept', 'provisional', 2500, 'active', now()->subDays(20));
        $this->publicPriceChange(2500, 3000, now()->subDays(10));
        $this->assertTrue(ContractedPriceEvidence::evaluate($kept)['proven'], 'the historical tariff is kept');

        // promotion keeps the amount, says which evidence, audits it
        $this->assertTrue(ContractedPriceEvidence::promote($kept, 'test'));
        $this->assertSame('catalog_at_subscription', $kept->fresh()->plan_price_source);
        $this->assertSame(2500, (int) $kept->fresh()->plan_price_cents);
        $this->assertTrue($kept->fresh()->hasReliableContractedPrice());
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'subscription.contracted_price_reconstructed', 'target_id' => (string) $kept->id]);
    }

    /** Billing audit lot 3 — every reliable provenance fits the column (MySQL VARCHAR ; SQLite would not catch it). */
    public function test_every_provenance_fits_its_column(): void
    {
        foreach (array_merge(Subscription::RELIABLE_PRICE_SOURCES, ['provisional']) as $source) {
            $this->assertLessThanOrEqual(40, strlen($source), $source);
        }
    }

    /** Billing audit lot 3 — the catalogue history is complete because EVERY path that changes a price audits it. */
    public function test_every_public_price_change_is_audited_whatever_the_path(): void
    {
        $plan = Plan::where('key', 'pro')->first();
        $count = fn () => \App\Core\Audit\PlatformAuditLog::where('action', 'plan.public_price_changed')->where('target_id', (string) $plan->id)->count();

        $plan->update(['name' => 'Pro renamed']);
        $this->assertSame(0, $count(), 'no price change, no price audit');

        $plan->update(['price_monthly' => 3500]); // e.g. system:sync adopted / evolved, a script
        $this->assertSame(1, $count());
        $log = \App\Core\Audit\PlatformAuditLog::where('action', 'plan.public_price_changed')->latest('id')->first();
        $this->assertSameJsonContent(['price_monthly' => 3000, 'price_yearly' => 30000], $log->diff_before);
        $this->assertSameJsonContent(['price_monthly' => 3500, 'price_yearly' => 30000], $log->diff_after);

        app(\App\Modules\Platform\Plans\UseCases\UpsertPlanUseCase::class)->execute($plan->id, ['price_monthly' => 40, 'price_yearly' => 300]);
        $this->assertSame(2, $count(), 'Platform edit audited once, never twice');
    }

    /** Billing audit lot 3 — plan prices carry no currency : an invoice in another currency than the wallet's is never catalogue proof. */
    public function test_the_catalogue_is_no_proof_across_currencies(): void
    {
        $sub = $this->sub('co-usd', 'provisional', 3000, 'active', now()->subDays(20));
        $inv = $this->invoice($sub, now()->subDays(20)->toDateString(), now()->subDays(5)->toDateString(), [2000]); // prorated
        $this->assertTrue(ContractedPriceEvidence::evaluate($sub)['proven'], 'same currency : the published price proves it');

        $inv->forceFill(['currency' => 'USD'])->saveQuietly();
        $e = ContractedPriceEvidence::evaluate($sub->fresh());
        $this->assertFalse($e['proven']);
        $this->assertSame('no_full_period_invoice', $e['reason']);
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
        $this->giveFinancialBasis($pending->company); // Lot 6a-bis : an approval is not a payment

        $approved = app(ApproveSubscriptionUseCase::class)->execute($pending->id);

        $this->assertSame('active', $approved->status);
        $this->assertSame(2900, (int) $approved->plan_price_cents);
        $this->assertSame('subscribed', $approved->plan_price_source);
    }
}
