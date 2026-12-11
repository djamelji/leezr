<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\AdminAdvancedMutationService;
use App\Core\Billing\CreditNote;
use App\Core\Billing\Invoice;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\Payment;
use App\Core\Billing\PaymentRefund;
use App\Core\Billing\PaymentRefundService;
use App\Core\Billing\ReadModels\FinanceReconciliationService;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-962.97 — the refund life cycle (Lot 5c-2) : the refundable amount per payment and per invoice, the operation
 * persisted before the provider is called with its own key, the provider's status respected (pending / failed release
 * nothing / never a credit note before success), webhooks matched without double documents, refunds made at the
 * provider recorded, the wallet destination atomic, a payment received after a void resolved without reviving the
 * invoice, uncertain submissions resumed with the same key, terminal states never regress.
 */
class Adr96297PaymentRefundTest extends TestCase
{
    use RefreshDatabase;

    public array $calls = [];

    public string $nextStatus = 'succeeded';

    public bool $throw = false;

    private Company $company;

    private Invoice $invoice;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        $this->company = Company::create(['name' => 'Refund Co', 'slug' => 'refund-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        WalletLedger::ensureWallet($this->company);
        $this->invoice = Invoice::create(['company_id' => $this->company->id, 'number' => 'INV-R-1', 'status' => 'paid', 'subtotal' => 2500, 'tax_amount' => 500,
            'tax_rate_bps' => 2000, 'amount' => 3000, 'amount_due' => 0, 'currency' => 'EUR', 'finalized_at' => now(), 'issued_at' => now(), 'paid_at' => now()]);
        $this->payment = Payment::create(['company_id' => $this->company->id, 'invoice_id' => $this->invoice->id, 'amount' => 3000, 'currency' => 'EUR',
            'status' => 'succeeded', 'provider' => 'stripe', 'provider_payment_id' => 'pi_r1']);

        $test = $this;
        $this->app->instance(StripePaymentAdapter::class, new class($test) extends StripePaymentAdapter
        {
            public function __construct(private $t) {}

            public function refund(string $providerPaymentId, int $amount, array $metadata = []): array
            {
                $this->t->calls[] = ['pi' => $providerPaymentId, 'amount' => $amount, 'key' => $metadata['idempotency_key'] ?? null];
                if ($this->t->throw) {
                    throw new RuntimeException('network timeout');
                }

                return ['provider_refund_id' => 're_'.md5($metadata['idempotency_key']), 'amount' => $amount, 'status' => $this->t->nextStatus, 'raw_response' => []];
            }
        });
    }

    private function service(): PaymentRefundService
    {
        return app(PaymentRefundService::class);
    }

    public function test_two_partial_refunds_of_the_same_amount_are_two_refunds_and_the_cap_holds(): void
    {
        $a = $this->service()->request($this->payment, 1000, 'bank', 'gesture A', 'Geste commercial', 'op-a');
        $b = $this->service()->request($this->payment, 1000, 'bank', 'gesture B', null, 'op-b');

        $this->assertSame(['refund-'.$a->id, 'refund-'.$b->id], array_column($this->calls, 'key'), 'each operation has its own provider key');
        $this->assertSame(['succeeded', 'succeeded'], [$a->status, $b->status]);
        $this->assertSame(2, CreditNote::where('invoice_id', $this->invoice->id)->count());
        $this->assertSame('Geste commercial', $a->creditNote->reason, 'the credit note carries the PUBLIC reason, never the internal one');
        $this->assertSame(2, LedgerEntry::where('entry_type', 'refund_issued')->distinct('reference_id')->count('reference_id'));
        $this->assertSame('succeeded', $this->payment->fresh()->status, 'partially refunded stays succeeded');
        $this->assertSame(['collected' => 3000, 'refunded' => 2000, 'reserved' => 0, 'refundable' => 1000], PaymentRefundService::allocation($this->payment->fresh()));

        try {
            $this->service()->request($this->payment, 1001, 'bank', 'too much', null, 'op-c');
            $this->fail('beyond the refundable amount');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('refundable', $e->getMessage());
        }

        // replay of the same operation : same refund, no provider call
        $this->assertSame($a->id, $this->service()->request($this->payment, 1000, 'bank', 'gesture A', null, 'op-a')->id);
        $this->assertCount(2, $this->calls);

        $this->service()->request($this->payment, 1000, 'bank', 'rest', null, 'op-d');
        $this->assertSame('refunded', $this->payment->fresh()->status, 'fully refunded');
    }

    public function test_a_pending_refund_reserves_its_amount_and_issues_nothing_a_failed_one_releases_it(): void
    {
        $this->nextStatus = 'pending';
        $r = $this->service()->request($this->payment, 3000, 'bank', 'full', null, 'op-p');

        $this->assertSame('pending', $r->status);
        $this->assertNull($r->credit_note_id, 'no document claims a refund that is only pending');
        $this->assertSame(0, PaymentRefundService::allocation($this->payment)['refundable'], 'its amount is reserved');
        $this->assertThrows(fn () => $this->service()->request($this->payment, 1, 'wallet', 'x', null, 'op-w'), RuntimeException::class);

        // the provider reports the failure : nothing was given back, the amount is released
        $this->service()->syncFromProvider('stripe', ['id' => $r->provider_refund_id, 'amount' => 3000, 'status' => 'failed', 'failure_reason' => 'expired_or_canceled_card'], $this->payment);
        $r->refresh();
        $this->assertSame(['failed', 'expired_or_canceled_card'], [$r->status, $r->failure_code]);
        $this->assertSame(0, CreditNote::count());
        $this->assertSame(3000, PaymentRefundService::allocation($this->payment)['refundable']);

        // ADR-962.97 addendum — a « succeeded » the provider confirms after a local failure : the money DID leave. It is
        // established (document, ledger, allocation), the contradiction is kept and visible until an operator closes it.
        $this->service()->syncFromProvider('stripe', ['id' => $r->provider_refund_id, 'amount' => 3000, 'status' => 'succeeded'], $this->payment);
        $r->refresh();
        $this->assertSame(['succeeded', 'provider_succeeded_after_failed', 'succeeded'], [$r->status, $r->contradiction, $r->provider_status]);
        $this->assertNotNull($r->credit_note_id, 'a real bank movement is never left out of the books');
        $this->assertSame(1, \App\Core\Billing\LedgerEntry::where('entry_type', 'refund_issued')->where('reference_id', $r->credit_note_id)->distinct()->count('reference_id'));
        $this->assertSame(0, PaymentRefundService::allocation($this->payment)['refundable']);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'billing.refund_contradiction', 'target_id' => (string) $r->id]);
        $types = fn () => collect(\App\Core\Billing\ReadModels\FinanceReconciliationService::report()['anomalies'])->pluck('type')->all();
        $this->assertContains('refund_contradiction', $types());

        // a replay of the same event changes nothing (one document)
        $this->service()->syncFromProvider('stripe', ['id' => $r->provider_refund_id, 'amount' => 3000, 'status' => 'succeeded'], $this->payment);
        $this->assertSame(1, CreditNote::count());

        // closed by an operator with a note : the anomaly disappears, the contradiction stays in history
        $this->assertThrows(fn () => $this->service()->resolveContradiction(PaymentRefund::create(['company_id' => $this->company->id, 'payment_id' => $this->payment->id,
            'amount' => 1, 'currency' => 'EUR', 'destination' => 'bank', 'status' => 'failed', 'origin' => 'platform', 'idempotency_key' => 'nc']), 'x', null), RuntimeException::class);
        $this->service()->resolveContradiction($r, 'Vérifié chez Stripe : re_ réussi le 11/12', null);
        $r->refresh();
        $this->assertNotNull($r->contradiction_resolved_at);
        $this->assertSame('provider_succeeded_after_failed', $r->contradiction);
        $this->assertNotContains('refund_contradiction', $types());
    }

    public function test_money_the_provider_returned_stays_a_gap_until_regularized_never_closed_by_a_note(): void
    {
        $r = $this->service()->request($this->payment, 1000, 'bank', 'partial', null, 'op-s');
        $note = $r->credit_note_id;
        $posted = fn () => LedgerEntry::where('entry_type', 'refund_issued')->count();
        $postings = $posted();

        // the provider confirms the money came back : the restitution is reversed, its amount refundable again
        $this->service()->syncFromProvider('stripe', ['id' => $r->provider_refund_id, 'amount' => 1000, 'status' => 'failed', 'failure_reason' => 'lost_or_stolen_card'], $this->payment);
        $r->refresh();
        $this->assertSame(['reversed', 'provider_failed_after_succeeded', 'failed'], [$r->status, $r->contradiction, $r->provider_status]);
        $this->assertSame('issued', CreditNote::find($note)->status, 'a document is never rewritten');
        $this->assertSame(3000, PaymentRefundService::allocation($this->payment)['refundable']);
        $types = fn () => collect(FinanceReconciliationService::report()['anomalies'])->pluck('type')->all();
        $this->assertContains('refund_reversed', $types());
        $this->assertNotContains('refund_contradiction', $types(), 'the gap first, the paperwork after');
        $this->assertSame(1, LedgerEntry::where('entry_type', 'refund_reversed')->where('account_code', 'CASH')->where('debit', 1000)->count(),
            'the cash that came back is in the ledger at once');

        // a late « pending » changes nothing ; an operator NOTE cannot close a real gap
        $this->service()->transition($r->fresh(), 'pending', null, true);
        $this->assertSame('reversed', $r->fresh()->status);
        $admin = \App\Platform\Models\PlatformUser::create(['first_name' => 'R', 'last_name' => 'A', 'email' => 'refund-c@test.com', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(\App\Platform\Models\PlatformRole::where('key', 'super_admin')->first());
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/refunds/{$r->id}/resolve-contradiction", ['note' => 'vu'])->assertStatus(422);
        $this->assertContains('refund_reversed', $types());

        // regularization : a new bank restitution REUSING the credit note — no second document, no second posting
        $res = $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/refunds/{$r->id}/regularize", ['idempotency_key' => 'reg-1'])->assertOk();
        $new = PaymentRefund::find($res->json('refund.id'));
        $this->assertSame(['succeeded', $r->id, $note], [$new->status, $new->regularizes_refund_id, $new->credit_note_id]);
        $this->assertSame(1, CreditNote::count(), 'one document for the whole story');
        $this->assertSame($postings, $posted());
        // ADR-962.97 addendum 3 — but every real cash movement has its entry : out, back in, out again → net one outflow
        $cash = fn () => (int) LedgerEntry::where('account_code', 'CASH')->whereIn('entry_type', ['refund_issued', 'refund_reversed', 'refund_reissued'])
            ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as out_')->value('out_');
        $this->assertSame(1, LedgerEntry::where('entry_type', 'refund_reversed')->where('account_code', 'CASH')->count());
        $this->assertSame(1, LedgerEntry::where('entry_type', 'refund_reissued')->where('account_code', 'CASH')->count());
        $this->assertSame(1000, $cash());
        $this->assertSame(2000, PaymentRefundService::allocation($this->payment)['refundable']);
        $this->assertNotContains('refund_reversed', $types());
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/refunds/{$r->id}/regularize", ['idempotency_key' => 'reg-2'])->assertStatus(409);

        // now the closure is administrative only : allowed, history kept
        $this->assertContains('refund_contradiction', $types());
        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/refunds/{$r->id}/resolve-contradiction", ['note' => 'Régularisé par #'.$new->id])->assertOk();
        $this->assertSame([$admin->id, 'provider_failed_after_succeeded'], [$r->fresh()->contradiction_resolved_by, $r->fresh()->contradiction]);
        $this->assertNotContains('refund_contradiction', $types());
    }

    public function test_a_provider_refund_beyond_the_collection_is_recorded_and_flagged(): void
    {
        $this->service()->request($this->payment, 2500, 'bank', 'x', null, 'op-a');
        $this->service()->syncFromProvider('stripe', ['id' => 're_dashboard_big', 'amount' => 1000, 'status' => 'succeeded'], $this->payment);

        $this->assertSame(2, PaymentRefund::where('status', 'succeeded')->count(), 'the real bank movement is recorded');
        $anomaly = collect(\App\Core\Billing\ReadModels\FinanceReconciliationService::report()['anomalies'])->firstWhere('type', 'refund_over_allocation');
        $this->assertSame(500, $anomaly['amount_cents']);
        app()->setLocale('en'); // a webhook runs in the application's default locale : the document stays in the company's market language
        $this->service()->syncFromProvider('stripe', ['id' => 're_dashboard_2', 'amount' => 100, 'status' => 'succeeded'], $this->payment);
        $this->assertSame('Remboursement', CreditNote::find(PaymentRefund::where('provider_refund_id', 're_dashboard_2')->value('credit_note_id'))->reason);
    }

    public function test_the_webhook_of_a_leezr_refund_creates_no_second_document_a_stripe_dashboard_refund_is_recorded(): void
    {
        $r = $this->service()->request($this->payment, 1000, 'bank', 'r', null, 'op-1');
        $processor = app(\App\Core\Billing\Stripe\StripeEventProcessor::class);
        $charge = ['id' => 'ch_1', 'payment_intent' => 'pi_r1', 'currency' => 'eur', 'refunded' => false, 'refunds' => ['data' => [
            ['id' => $r->provider_refund_id, 'amount' => 1000, 'status' => 'succeeded'],
            ['id' => 're_dashboard', 'amount' => 500, 'status' => 'succeeded'],
        ]]];
        $processor->process(['id' => 'evt_1', 'type' => 'charge.refunded', 'data' => ['object' => $charge]]);
        $processor->process(['id' => 'evt_2', 'type' => 'charge.refunded', 'data' => ['object' => $charge]]); // duplicate

        $this->assertSame(2, PaymentRefund::count(), 'the Leezr refund matched, the dashboard refund recorded once');
        $this->assertSame(2, CreditNote::count());
        $dash = PaymentRefund::where('provider_refund_id', 're_dashboard')->firstOrFail();
        $this->assertSame(['provider', 'succeeded', 500], [$dash->origin, $dash->status, $dash->amount]);
        $this->assertSame(1500, PaymentRefundService::allocation($this->payment)['refundable']);

        // a refund webhook arriving BEFORE the provider id was recorded is matched by the Leezr id it carries
        $this->throw = true;
        $u = $this->service()->request($this->payment, 700, 'bank', 'u', null, 'op-u');
        $this->assertSame('requested', $u->status, 'uncertain : kept requested, amount reserved');
        $processor->process(['id' => 'evt_3', 'type' => 'refund.updated', 'data' => ['object' => ['id' => 're_late', 'payment_intent' => 'pi_r1', 'amount' => 700,
            'status' => 'succeeded', 'metadata' => ['leezr_refund_id' => (string) $u->id]]]]);
        $this->assertSame(['succeeded', 're_late'], [$u->fresh()->status, $u->fresh()->provider_refund_id]);
        $this->assertSame(3, PaymentRefund::count());
    }

    public function test_an_uncertain_submission_is_resumed_with_the_same_key(): void
    {
        $this->throw = true;
        $r = $this->service()->request($this->payment, 1200, 'bank', 'r', null, 'op-x');
        $this->assertSame('requested', $r->status);
        $this->assertNotNull($r->last_error);

        $this->throw = false;
        PaymentRefund::whereKey($r->id)->update(['updated_at' => now()->subMinutes(10)]);
        $this->artisan('billing:refunds-resume')->assertSuccessful();

        $this->assertSame(['refund-'.$r->id, 'refund-'.$r->id], array_column($this->calls, 'key'), 'the same operation, the same key');
        $this->assertSame('succeeded', $r->fresh()->status);

        // beyond 23 h it is never retried blindly : it is shown as an anomaly
        $this->throw = true;
        $old = $this->service()->request($this->payment, 300, 'bank', 'o', null, 'op-old');
        PaymentRefund::whereKey($old->id)->update(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $calls = count($this->calls);
        $this->artisan('billing:refunds-resume')->assertSuccessful();
        $this->assertCount($calls, $this->calls);
        $this->assertContains('refund_uncertain', array_column(FinanceReconciliationService::report($this->company->id)['anomalies'], 'type'));
    }

    public function test_wallet_destination_is_atomic_and_credit_notes_share_the_cap(): void
    {
        $r = $this->service()->request($this->payment, 1000, 'wallet', 'to wallet', null, 'op-w');

        $this->assertSame([], $this->calls, 'no provider call');
        $this->assertSame(['succeeded', 'applied'], [$r->status, $r->creditNote->status]);
        $this->assertSame(1000, WalletLedger::balance($this->company));

        // a manual credit note can no longer give back more than the invoice, refunds included
        $admin = app(AdminAdvancedMutationService::class);
        $admin->issueCreditNote($this->invoice, 1500, 'gesture', true, 'cn-1');
        $this->assertThrows(fn () => $admin->issueCreditNote($this->invoice, 600, 'too much', true, 'cn-2'), RuntimeException::class);
        $this->assertThrows(fn () => $this->service()->request($this->payment, 600, 'bank', 'too much', null, 'op-z'), RuntimeException::class);
        $this->assertSame(500, PaymentRefundService::invoiceHeadroom($this->invoice));
    }

    public function test_a_payment_after_void_is_an_anomaly_until_given_back_and_the_invoice_stays_void(): void
    {
        $this->invoice->update(['status' => 'void', 'voided_at' => now()->subDay(), 'paid_at' => null]);
        $types = fn () => array_column(FinanceReconciliationService::report($this->company->id)['anomalies'], 'type');
        $this->assertContains('payment_after_void', $types());

        $admin = app(AdminAdvancedMutationService::class);
        $part = $admin->refund($this->invoice, 1000, 'late payment', 'pav-1', null, 'wallet');
        $this->assertSame('payment_after_void', $part['refund']->origin);
        $left = collect(FinanceReconciliationService::report($this->company->id)['anomalies'])->firstWhere('type', 'payment_after_void');
        $this->assertSame(2000, $left['amount_cents'], 'a partial resolution leaves the rest visible');

        $admin->refund($this->invoice, 2000, 'late payment', 'pav-2', null, 'bank');
        $this->assertNotContains('payment_after_void', $types());
        $this->assertSame('void', $this->invoice->fresh()->status, 'the invoice is never revived');
    }

    public function test_the_admin_path_refuses_an_ambiguous_or_providerless_bank_refund(): void
    {
        $admin = app(AdminAdvancedMutationService::class);
        Payment::create(['company_id' => $this->company->id, 'invoice_id' => $this->invoice->id, 'amount' => 500, 'currency' => 'EUR',
            'status' => 'succeeded', 'provider' => 'stripe', 'provider_payment_id' => 'pi_r2']);

        $this->assertThrows(fn () => $admin->refund($this->invoice, 100, 'r', 'amb'), RuntimeException::class, 'choose the payment');
        $ok = $admin->refund($this->invoice, 100, 'r', 'named', $this->payment->id);
        $this->assertSame($this->payment->id, $ok['refund']->payment_id);

        $this->payment->update(['provider' => 'internal']);
        Payment::where('provider_payment_id', 'pi_r2')->update(['provider' => 'internal']);
        $this->assertThrows(fn () => $admin->refund($this->invoice, 100, 'r', 'noprov'), RuntimeException::class, 'wallet');
        $this->assertSame(1, PaymentRefund::count(), 'no credit note « refunded to the bank » without a bank');
    }

    public function test_the_company_history_shows_the_refund_life_cycle_without_internal_text(): void
    {
        $this->nextStatus = 'pending';
        $r = $this->service()->request($this->payment, 800, 'bank', 'INTERNAL churn note', 'Remboursement partiel', 'op-h');
        $page = \App\Core\Billing\ReadModels\CompanyFinancialHistoryReadService::page($this->company, ['type' => 'refund']);

        $row = $page['data'][0];
        $this->assertSame(['refund:'.$r->id, 'refund_attempt', 'pending', 'bank', 'Remboursement partiel', 'payment:'.$this->payment->id, null],
            [$row['ref'], $row['nature'], $row['status'], $row['destination'], $row['reason'], $row['payment_ref'], $row['credit_note_ref']]);
        $this->assertStringNotContainsString('INTERNAL', json_encode($page));

        $this->service()->syncFromProvider('stripe', ['id' => $r->provider_refund_id, 'amount' => 800, 'status' => 'succeeded'], $this->payment);
        $row = \App\Core\Billing\ReadModels\CompanyFinancialHistoryReadService::page($this->company, ['type' => 'refund'])['data'][0];
        $this->assertSame(['refunded', 'succeeded'], [$row['nature'], $row['status']], 'money given back is never shown as collected');
        $this->assertNotNull($row['credit_note_ref']);
        $note = \App\Core\Billing\ReadModels\CompanyFinancialHistoryReadService::page($this->company, ['type' => 'credit_note'])['data'][0];
        $this->assertSame(['refund', 'refund:'.$r->id], [$note['kind'], $note['refund_ref']], 'the document points to its restitution : one operation');
    }

    public function test_the_platform_endpoints_show_the_allocation_and_refund_through_the_life_cycle(): void
    {
        $admin = \App\Platform\Models\PlatformUser::create(['first_name' => 'R', 'last_name' => 'A', 'email' => 'refund-admin@test.com', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(\App\Platform\Models\PlatformRole::where('key', 'super_admin')->first());
        $viewer = \App\Platform\Models\PlatformUser::create(['first_name' => 'V', 'last_name' => 'W', 'email' => 'viewer@test.com', 'password' => 'P@ssw0rd!Strong']);

        $this->actingAs($viewer, 'platform')->getJson("/api/platform/billing/invoices/{$this->invoice->id}/refundable")->assertForbidden();

        $res = $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/invoices/{$this->invoice->id}/refund", [
            'amount' => 1200, 'reason' => 'internal: customer churn', 'public_reason' => 'Remboursement partiel', 'destination' => 'bank', 'idempotency_key' => 'ui-1',
        ])->assertOk();
        $this->assertSame('succeeded', $res->json('refund.status'));

        $view = $this->actingAs($admin, 'platform')->getJson("/api/platform/billing/invoices/{$this->invoice->id}/refundable")->assertOk();
        $this->assertSame(['collected' => 3000, 'refunded' => 1200, 'reserved' => 0, 'refundable' => 1800],
            array_intersect_key($view->json('payments.0'), array_flip(['collected', 'refunded', 'reserved', 'refundable'])));
        $this->assertSame(1800, $view->json('invoice_headroom'));
        $this->assertSame('internal: customer churn', $view->json('refunds.0.reason_internal'));

        $this->actingAs($admin, 'platform')->postJson("/api/platform/billing/invoices/{$this->invoice->id}/refund", [
            'amount' => 1801, 'reason' => 'x', 'idempotency_key' => 'ui-2',
        ])->assertStatus(409);
    }
}
