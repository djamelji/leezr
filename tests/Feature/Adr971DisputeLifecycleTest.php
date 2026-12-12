<?php

namespace Tests\Feature;

use App\Core\Billing\CreditNote;
use App\Core\Billing\Disputes\BillingDispute;
use App\Core\Billing\Disputes\DisputeClaimWriteOff;
use App\Core\Billing\Disputes\BillingDisputeMovement;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\LedgerService;
use App\Core\Billing\Payment;
use App\Core\Billing\ReadModels\FinanceReconciliationService;
use App\Core\Billing\ReadModels\ReceivablesReadService;
use App\Core\Billing\Stripe\StripeEventProcessor;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * ADR-971 — complete Stripe dispute cycle : canonical record, real funds movements, ledger, order / duplicate safety,
 * late win, human write-off, reconciliation, no sanction.
 */
class Adr971DisputeLifecycleTest extends TestCase
{
    use ActivatesCompanyModules;
    use RefreshDatabase;

    private Company $company;

    private Subscription $subscription;

    private Payment $payment;

    private int $evt = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        $owner = User::factory()->create();
        $this->company = Company::create(['name' => 'Dispute Co', 'slug' => 'dispute-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->activateCompanyModules($this->company);
        $this->subscription = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->endOfMonth()]);
        $invoice = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($invoice, 'plan', 'Pro plan', 2900);
        $invoice = InvoiceIssuer::finalize($invoice);
        $this->payment = Payment::create(['invoice_id' => $invoice->id, 'company_id' => $this->company->id, 'subscription_id' => $this->subscription->id,
            'provider' => 'stripe', 'provider_payment_id' => 'pi_971', 'amount' => (int) $invoice->amount, 'currency' => 'EUR', 'status' => 'succeeded']);
        $invoice->forceFill(['status' => 'paid', 'paid_at' => now(), 'amount_due' => 0])->save();
    }

    private function send(string $type, string $status, array $bts = [], int $amount = 2900, string $dp = 'dp_971', string $pi = 'pi_971', string $cur = 'eur', ?int $at = null): object
    {
        return app(StripeEventProcessor::class)->process(['id' => 'evt_971_'.(++$this->evt), 'type' => $type, 'created' => $at, 'data' => ['object' => [
            'id' => $dp, 'object' => 'dispute', 'charge' => 'ch_'.$dp, 'payment_intent' => $pi, 'amount' => $amount, 'currency' => $cur,
            'reason' => 'fraudulent', 'status' => $status, 'created' => now()->timestamp, 'evidence_details' => ['due_by' => now()->addDays(7)->timestamp],
            'balance_transactions' => $bts,
        ]]]);
    }

    private static function withdrawal(int $amount = 2900, int $fee = 1500, string $id = 'txn_971_w', string $cur = 'eur'): array
    {
        return ['id' => $id, 'object' => 'balance_transaction', 'amount' => -$amount, 'fee' => $fee, 'currency' => $cur, 'created' => now()->timestamp];
    }

    private static function reinstatement(int $amount = 2900, int $fee = 0, string $id = 'txn_971_r', string $cur = 'eur'): array
    {
        return ['id' => $id, 'object' => 'balance_transaction', 'amount' => $amount, 'fee' => $fee, 'currency' => $cur, 'created' => now()->timestamp];
    }

    private function otherPayment(Company $company, string $pi, string $currency = 'EUR', int $amount = 5000): Payment
    {
        $sub = Subscription::where('company_id', $company->id)->first() ?? Subscription::create(['company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly',
            'status' => 'active', 'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->endOfMonth()]);
        $inv = InvoiceIssuer::createDraft($company, $sub->id);
        InvoiceIssuer::addLine($inv, 'plan', 'Pro plan', $amount);
        $inv = InvoiceIssuer::finalize($inv);
        $p = Payment::create(['invoice_id' => $inv->id, 'company_id' => $company->id, 'subscription_id' => $sub->id, 'provider' => 'stripe',
            'provider_payment_id' => $pi, 'amount' => (int) $inv->amount, 'currency' => $currency, 'status' => 'succeeded']);
        $inv->forceFill(['status' => 'paid', 'paid_at' => now(), 'amount_due' => 0])->save();

        return $p;
    }

    private function gap(string $cur = 'EUR', ?int $companyId = null): int
    {
        return (int) collect(FinanceReconciliationService::report($companyId ?? $this->company->id)['by_currency'])->firstWhere('currency', $cur)['gap_cash_vs_payments'];
    }

    private function balance(): array
    {
        return LedgerService::trialBalance($this->company->id);
    }

    public function test_opening_records_the_dispute_and_the_withdrawal_with_its_fee(): void
    {
        $r = $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $this->assertSame('dispute_created', $r->action);
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame([$this->company->id, $this->payment->id, $this->payment->invoice_id, 2900, 'EUR', 'needs_response', null],
            [$d->company_id, $d->payment_id, $d->invoice_id, $d->amount, $d->currency, $d->status, $d->outcome]);
        $this->assertNotNull($d->evidence_due_by);
        $b = $this->balance();
        $this->assertEqualsWithDelta(2900, $b['DISPUTED_FUNDS'], 0.001);
        $this->assertEqualsWithDelta(1500, $b['DISPUTE_FEES'], 0.001);
        $this->assertEqualsWithDelta((int) $this->payment->amount - 4400, $b['CASH'], 0.001);
        $this->assertSame(0, (int) round(array_sum(LedgerEntry::where('company_id', $this->company->id)->get()->map(fn ($e) => (float) $e->debit - (float) $e->credit)->all())));
    }

    public function test_warning_inquiry_moves_no_funds(): void
    {
        $this->send('charge.dispute.created', 'warning_needs_response');
        $this->send('charge.dispute.closed', 'warning_closed');
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame('warning_closed', $d->outcome);
        $this->assertSame(0, LedgerEntry::where('reference_type', 'like', 'dispute%')->count());
    }

    public function test_won_dispute_reinstates_funds_and_keeps_the_fee_as_a_cost(): void
    {
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $this->send('charge.dispute.updated', 'under_review', [self::withdrawal()]);
        $this->send('charge.dispute.funds_reinstated', 'won', [self::withdrawal(), self::reinstatement()]);
        $this->send('charge.dispute.closed', 'won', [self::withdrawal(), self::reinstatement()]);
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame('won', $d->outcome);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
        $this->assertEqualsWithDelta(0, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(1500, $b['DISPUTE_FEES'], 0.001);
        $this->assertSame(2, BillingDisputeMovement::withoutCompanyScope()->count());
    }

    public function test_lost_dispute_becomes_a_claim_never_written_off_automatically(): void
    {
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]); // replay
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
        $this->assertEqualsWithDelta(2900, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(0, $b['BAD_DEBT'], 0.001);
        $this->assertSame('paid', $this->payment->invoice->fresh()->status, 'the invoice is never revived');
        $this->assertSame('succeeded', $this->payment->fresh()->status);
        $this->assertSame('active', $this->subscription->fresh()->status, 'no sanction');
        $this->assertSame('active', $this->company->fresh()->status);
        $snap = app(ReceivablesReadService::class)->snapshot($this->company->id);
        $this->assertSame(['open_count' => 0, 'open_contested_cents' => 0, 'lost_recoverable_count' => 1, 'lost_recoverable_cents' => 2900, 'written_off_cents' => 0], $snap['disputes']['EUR']);
        $this->assertSame([], $snap['currencies'], 'a dispute never enters invoice receivables');
    }

    public function test_events_out_of_order_and_duplicates_converge(): void
    {
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);           // closing arrives first
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]); // then the older opening
        $this->send('charge.dispute.funds_withdrawn', 'needs_response', [self::withdrawal()]);
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame(['lost', 'lost'], [$d->status, $d->outcome], 'an older status never overwrites a terminal one');
        $this->assertSame(1, BillingDisputeMovement::withoutCompanyScope()->count());
        $b = $this->balance();
        $this->assertEqualsWithDelta(2900, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(1500, $b['DISPUTE_FEES'], 0.001);
        $this->assertSame(3, $d->events()->count());
        $this->assertSame(2, $d->events()->where('applied', false)->count());
    }

    public function test_late_win_reverses_the_claim_and_an_old_replay_cannot_undo_it(): void
    {
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $this->send('charge.dispute.funds_reinstated', 'won', [self::withdrawal(), self::reinstatement()]);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]); // stale replay
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame('won', $d->outcome);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
    }

    public function test_partial_dispute_and_returned_fee(): void
    {
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal(1000, 1500)], 1000);
        $this->send('charge.dispute.closed', 'won', [self::withdrawal(1000, 1500), self::reinstatement(1000, -1500)], 1000);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTE_FEES'], 0.001);
        $this->assertEqualsWithDelta((int) $this->payment->amount, $b['CASH'], 0.001);
    }

    public function test_unknown_payment_is_not_recorded(): void
    {
        $r = app(StripeEventProcessor::class)->process(['id' => 'evt_foreign', 'type' => 'charge.dispute.updated', 'data' => ['object' => [
            'id' => 'dp_foreign', 'payment_intent' => 'pi_elsewhere', 'amount' => 100, 'currency' => 'eur', 'status' => 'under_review', 'balance_transactions' => []]]]);
        $this->assertFalse(BillingDispute::withoutCompanyScope()->exists());
        $this->assertNotSame('dispute_under_review', $r->action);
    }

    public function test_reconciliation_stays_balanced_through_the_cycle(): void
    {
        $gap = fn () => collect(FinanceReconciliationService::report($this->company->id)['by_currency'])->firstWhere('currency', 'EUR')['gap_cash_vs_payments'];
        $this->assertSame(0, $gap());
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $this->assertSame(0, $gap());
        $this->send('charge.dispute.closed', 'won', [self::withdrawal(), self::reinstatement()]);
        $this->assertSame(0, $gap());
        $types = collect(FinanceReconciliationService::report($this->company->id)['anomalies'])->pluck('type');
        $this->assertNotContains('dispute_movement_not_posted', $types);
        $this->assertNotContains('cash_ledger_vs_payments_mismatch', $types);
    }

    public function test_platform_supervision_and_human_write_off(): void
    {
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $admin = PlatformUser::create(['first_name' => 'D', 'last_name' => 'Admin', 'email' => 'd971@test.com', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());
        $id = BillingDispute::withoutCompanyScope()->value('id');

        $this->actingAs($admin, 'platform')->getJson('/api/platform/billing/disputes?state=open')->assertOk()
            ->assertJsonPath('disputes.0.withdrawn_cents', 2900)->assertJsonPath('disputes.0.fees_cents', 1500)->assertJsonPath('disputes.0.outcome', null);
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/disputes/{$id}/write-off-claim", ['reason' => 'Client insolvable'])->assertStatus(409);

        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/disputes/{$id}/write-off-claim", [])->assertStatus(422);
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/disputes/{$id}/write-off-claim", ['reason' => 'Client insolvable'])->assertOk()->assertJsonPath('replayed', false);
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/disputes/{$id}/write-off-claim", ['reason' => 'Client insolvable'])->assertOk()->assertJsonPath('replayed', true);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(2900, $b['BAD_DEBT'], 0.001);
        $this->assertSame(2900, app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes']['EUR']['written_off_cents']);
        $this->actingAs($admin, 'platform')->getJson("/api/platform/billing/disputes/{$id}")->assertOk()->assertJsonCount(2, 'dispute.history');

        $viewer = PlatformUser::create(['first_name' => 'V', 'last_name' => 'Iewer', 'email' => 'v971@test.com', 'password' => 'P@ssw0rd!Strong']);
        if ($role = PlatformRole::where('key', 'viewer')->first()) {
            $viewer->roles()->attach($role);
        }
        $this->actingAs($viewer, 'platform')->postJson("/api/platform/billing/disputes/{$id}/write-off-claim", ['reason' => 'Client insolvable'])->assertStatus(403);
    }

    public function test_dispute_after_a_partial_refund_keeps_cash_reconciled(): void
    {
        $cn = CreditNote::create(['number' => 'CN-971', 'company_id' => $this->company->id, 'invoice_id' => $this->payment->invoice_id, 'amount' => 1000,
            'currency' => 'EUR', 'reason' => 'geste', 'status' => 'applied', 'issued_at' => now()]);
        LedgerService::recordRefundIssued($cn);
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal(1900)], 1900);
        $this->assertSame(1900, BillingDispute::withoutCompanyScope()->sole()->amount);
        $this->assertSame(0, $this->gap());
    }

    public function test_dispute_on_a_voided_invoice_never_revives_it(): void
    {
        $this->payment->invoice->forceFill(['status' => 'void'])->save();
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $this->assertSame('void', $this->payment->invoice->fresh()->status);
        $this->assertSame([], app(ReceivablesReadService::class)->snapshot($this->company->id)['currencies']);
        $this->assertSame(2900, app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes']['EUR']['lost_recoverable_cents']);
    }

    public function test_late_win_after_a_human_write_off_recovers_the_loss(): void
    {
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $d = BillingDispute::withoutCompanyScope()->sole();
        app(DisputeClaimWriteOff::class)->execute($d, 1, 'Client insolvable');
        $this->assertEqualsWithDelta(2900, $this->balance()['BAD_DEBT'], 0.001);

        $this->send('charge.dispute.funds_reinstated', 'won', [self::withdrawal(), self::reinstatement()]);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['BAD_DEBT'], 0.001, 'the written-off loss is recovered');
        $this->assertEqualsWithDelta(0, $b['DISPUTE_RECOVERABLE'], 0.001, 'the claim never goes negative');
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
        $this->assertSame(0, app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes']['EUR']['written_off_cents']);
        $this->assertNotNull($d->fresh()->claim_written_off_at, 'the human decision stays in the history');
        $this->assertSame(0, $this->gap());
    }

    public function test_mixed_disputes_won_and_lost_on_two_payments(): void
    {
        $this->otherPayment($this->company, 'pi_971_b');
        $this->send('charge.dispute.closed', 'won', [self::withdrawal(), self::reinstatement()]);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal(5000, 1500, 'txn_b_w')], 5000, 'dp_971_b', 'pi_971_b');
        $b = $this->balance();
        $this->assertEqualsWithDelta(5000, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(3000, $b['DISPUTE_FEES'], 0.001);
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
        $this->assertSame(['dp_971' => 'won', 'dp_971_b' => 'lost'], BillingDispute::withoutCompanyScope()->orderBy('provider_dispute_id')->pluck('outcome', 'provider_dispute_id')->all());
        $this->assertSame(0, $this->gap());
    }

    public function test_company_isolation(): void
    {
        $other = Company::create(['name' => 'Other 971', 'slug' => 'other-971', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->otherPayment($other, 'pi_971_o');
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal(5000, 1500, 'txn_o_w')], 5000, 'dp_971_o', 'pi_971_o');
        $this->assertSame($other->id, BillingDispute::withoutCompanyScope()->sole()->company_id);
        $this->assertSame([], app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes']);
        $this->assertSame(1, app(ReceivablesReadService::class)->snapshot($other->id)['disputes']['EUR']['open_count']);
        $this->assertEqualsWithDelta(0, $this->balance()['DISPUTED_FUNDS'], 0.001);
        $this->assertSame(0, $this->gap());
        $this->assertSame(0, $this->gap('EUR', $other->id));
    }

    public function test_multi_currency_is_never_mixed(): void
    {
        $this->otherPayment($this->company, 'pi_971_usd', 'USD', 4000);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal(4000, 1500, 'txn_usd_w', 'usd')], 4000, 'dp_971_usd', 'pi_971_usd', 'usd');
        $this->send('charge.dispute.created', 'needs_response', [self::withdrawal()]);
        $snap = app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes'];
        $this->assertSame(4000, $snap['USD']['lost_recoverable_cents']);
        $this->assertSame(0, $snap['EUR']['lost_recoverable_cents']);
        $this->assertSame(['open_count' => 1, 'open_contested_cents' => 2900], array_slice($snap['EUR'], 0, 2, true));
        $this->assertSame(0, $this->gap('USD'));
        $this->assertSame(0, $this->gap('EUR'));
        $usd = LedgerEntry::where('company_id', $this->company->id)->where('currency', 'USD')->where('account_code', 'DISPUTE_RECOVERABLE')->sum('debit');
        $this->assertEqualsWithDelta(4000, (float) $usd, 0.001);
    }

    // ── ADR-971.9 — ordering beyond the movement count ─────────────────

    public function test_contradictory_outcomes_with_the_same_movements_follow_stripe_event_time(): void
    {
        $t = now()->timestamp;
        $this->send('charge.dispute.closed', 'won', [self::withdrawal()], at: $t + 60);   // the recent event arrives first
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()], at: $t);       // an older contradictory one
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame(['won', false], [$d->outcome, $d->needs_provider_check]);

        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()], at: $t + 120); // a later one does win
        $this->assertSame('lost', $d->fresh()->outcome);
        $this->assertEqualsWithDelta(2900, $this->balance()['DISPUTE_RECOVERABLE'], 0.001);
    }

    public function test_undecidable_outcomes_are_flagged_then_reconciled_with_the_provider_object(): void
    {
        $t = now()->timestamp;
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()], at: $t);
        $this->send('charge.dispute.closed', 'won', [self::withdrawal()], at: $t);
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->assertSame(['lost', true], [$d->outcome, $d->needs_provider_check], 'not applied, flagged — never a guess');
        $this->assertContains('dispute_needs_provider_check', collect(FinanceReconciliationService::report($this->company->id)['anomalies'])->pluck('type'));

        $this->mock(\App\Core\Billing\Adapters\StripePaymentAdapter::class, fn ($m) => $m->shouldReceive('retrieveDispute')->once()->with('dp_971')->andReturn([
            'id' => 'dp_971', 'charge' => 'ch_dp_971', 'payment_intent' => 'pi_971', 'amount' => 2900, 'currency' => 'eur', 'status' => 'won',
            'balance_transactions' => [self::withdrawal(), self::reinstatement()]]));
        $this->artisan('billing:disputes-reconcile')->assertSuccessful();
        $d->refresh();
        $this->assertSame(['won', false], [$d->outcome, $d->needs_provider_check]);
        $b = $this->balance();
        $this->assertEqualsWithDelta(0, $b['DISPUTE_RECOVERABLE'], 0.001);
        $this->assertEqualsWithDelta(0, $b['DISPUTED_FUNDS'], 0.001);
    }

    public function test_a_movement_received_after_the_closing_is_still_posted(): void
    {
        $this->send('charge.dispute.closed', 'won', [self::withdrawal()]);
        $this->assertEqualsWithDelta(2900, $this->balance()['DISPUTED_FUNDS'], 0.001);
        $this->send('charge.dispute.funds_reinstated', 'won', [self::withdrawal(), self::reinstatement()]);
        $this->assertEqualsWithDelta(0, $this->balance()['DISPUTED_FUNDS'], 0.001);
        $this->assertSame(0, $this->gap());
    }

    // ── ADR-971.10 — settlement currency ≠ invoice currency ────────────

    public function test_settlement_in_another_currency_is_kept_apart_and_never_converted(): void
    {
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal(3200, 1700, 'txn_fx_w', 'usd') + ['exchange_rate' => 1.10345]]); // invoice & dispute in EUR
        $this->assertEqualsWithDelta(1.10345, (float) BillingDisputeMovement::withoutCompanyScope()->sole()->exchange_rate, 1e-9, 'the Stripe rate is kept as evidence');
        $b = LedgerEntry::where('company_id', $this->company->id)->where('reference_type', 'like', 'dispute%')->distinct()->pluck('currency')->all();
        $this->assertSame(['USD'], $b, 'the settlement currency, never a converted amount');
        $this->assertSame(0, $this->gap('USD'));
        $this->assertSame(0, $this->gap('EUR'));
        $this->assertSame(3200, app(ReceivablesReadService::class)->snapshot($this->company->id)['disputes']['USD']['lost_recoverable_cents']);
        $d = BillingDispute::withoutCompanyScope()->sole();
        $this->expectException(\DomainException::class);
        app(DisputeClaimWriteOff::class)->execute($d, 1, 'Revue devise');
    }

    // ── ADR-971.11 — one economic loss never booked twice ──────────────

    public function test_dispute_write_off_overlapping_a_credit_note_is_refused_and_reported(): void
    {
        CreditNote::create(['number' => 'CN-971-B', 'company_id' => $this->company->id, 'invoice_id' => $this->payment->invoice_id, 'amount' => 1000,
            'currency' => 'EUR', 'reason' => 'geste', 'status' => 'issued', 'issued_at' => now()]);
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal()]);
        $this->assertContains('dispute_overlaps_credit', collect(FinanceReconciliationService::report($this->company->id)['anomalies'])->pluck('type'));
        try {
            app(DisputeClaimWriteOff::class)->execute(BillingDispute::withoutCompanyScope()->sole(), 1, 'Client insolvable');
            $this->fail('double loss accepted');
        } catch (\DomainException) {
        }
        $this->assertEqualsWithDelta(0, $this->balance()['BAD_DEBT'], 0.001);
        $this->assertEqualsWithDelta(2900, $this->balance()['DISPUTE_RECOVERABLE'], 0.001);
    }

    public function test_partial_payment_invoice_write_off_and_dispute_write_off_combine_within_the_invoice(): void
    {
        $inv = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($inv, 'plan', 'Pro plan', 5000);
        $inv = InvoiceIssuer::finalize($inv);
        $total = (int) $inv->amount;
        Payment::create(['invoice_id' => $inv->id, 'company_id' => $this->company->id, 'subscription_id' => $this->subscription->id, 'provider' => 'stripe',
            'provider_payment_id' => 'pi_971_part', 'amount' => 3000, 'currency' => 'EUR', 'status' => 'succeeded']);
        $inv->forceFill(['status' => 'overdue', 'amount_due' => $total - 3000])->save();
        LedgerService::recordWriteOff($inv->fresh());                                  // the unpaid remainder
        $this->send('charge.dispute.closed', 'lost', [self::withdrawal(3000, 1500, 'txn_part_w')], 3000, 'dp_971_part', 'pi_971_part');
        $r = app(DisputeClaimWriteOff::class)->execute(BillingDispute::withoutCompanyScope()->where('provider_dispute_id', 'dp_971_part')->sole(), 1, 'Client insolvable');
        $this->assertSame(3000, $r['written_off_cents']);
        $bad = (int) round((float) LedgerEntry::where('company_id', $this->company->id)->where('account_code', 'BAD_DEBT')->selectRaw('SUM(debit) - SUM(credit) n')->value('n'));
        $this->assertSame($total, $bad, 'remainder + disputed part = the invoice, never more');
    }
}
