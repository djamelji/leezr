<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\CreditNote;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * ADR-962.95 — the Company financial history : three existing sources, a Company-safe allow-list projection, the nature
 * of every row (funds / attempt / document / wallet), filters, a stable server-side pagination, tenant isolation of the
 * three sources (wallet movements through the company's own wallet), and no Platform-internal field in the invoice
 * detail nor in the activity journal.
 */
class Adr96295CompanyFinancialHistoryTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        [$this->company, $this->owner] = $this->makeCompany('hist-co');
    }

    private function makeCompany(string $slug): array
    {
        $owner = User::factory()->create();
        $company = Company::create(['name' => $slug, 'slug' => $slug, 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->activateCompanyModules($company);
        WalletLedger::ensureWallet($company);

        return [$company, $owner];
    }

    private function invoice(Company $c, string $number): Invoice
    {
        return Invoice::create(['company_id' => $c->id, 'number' => $number, 'status' => 'paid', 'subtotal' => 2900, 'tax_amount' => 580,
            'tax_rate_bps' => 2000, 'amount' => 3480, 'amount_due' => 0, 'currency' => 'EUR', 'finalized_at' => now(), 'issued_at' => now()]);
    }

    private function api(?Company $as = null)
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => ($as ?? $this->company)->id]);
    }

    /** A month of operations : a failed then a succeeded payment, a wallet debit, a refund credit note credited to the wallet, an adjustment. */
    private function story(): array
    {
        $inv = $this->invoice($this->company, 'INV-H-1');
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'method_key' => 'card',
            'provider_payment_method_id' => 'pm_visa', 'label' => 'Visa •••• 4242', 'is_default' => true]);

        Carbon::setTestNow('2026-11-01 10:00:00');
        $failed = Payment::create(['company_id' => $this->company->id, 'invoice_id' => $inv->id, 'amount' => 3480, 'currency' => 'EUR', 'status' => 'failed',
            'provider' => 'stripe', 'provider_payment_id' => 'pi_secret_1', 'metadata' => ['failure_code' => 'expired_card', 'failure_message' => 'Raw bank text #42', 'stripe_customer_id' => 'cus_x', 'idempotency_key' => 'idem-1']]);
        Carbon::setTestNow('2026-11-02 10:00:00');
        $paid = Payment::create(['company_id' => $this->company->id, 'invoice_id' => $inv->id, 'amount' => 3000, 'currency' => 'EUR', 'status' => 'succeeded',
            'provider' => 'stripe', 'provider_payment_id' => 'pi_secret_2', 'metadata' => ['stripe_payment_method' => 'pm_visa']]);
        WalletLedger::credit(company: $this->company, amount: 1000, sourceType: 'admin_adjustment', description: 'Internal note: goodwill for ticket #77');
        $debit = WalletLedger::debit(company: $this->company, amount: 480, sourceType: 'invoice_payment', sourceId: $inv->id);
        Carbon::setTestNow('2026-11-05 10:00:00');
        $credit = WalletLedger::credit(company: $this->company, amount: 500, sourceType: 'credit_note');
        $note = CreditNote::create(['number' => 'AV-1', 'company_id' => $this->company->id, 'invoice_id' => $inv->id, 'amount' => 500, 'currency' => 'EUR',
            'reason' => 'refund', 'status' => 'applied', 'issued_at' => now(), 'applied_at' => now(), 'wallet_transaction_id' => $credit->id,
            'metadata' => ['type' => 'stripe_refund', 'provider_refund_id' => 're_secret']]);
        $credit->update(['source_id' => $note->id]);
        CreditNote::create(['number' => 'AV-DRAFT', 'company_id' => $this->company->id, 'invoice_id' => $inv->id, 'amount' => 100, 'currency' => 'EUR', 'reason' => 'draft', 'status' => 'draft']);
        Carbon::setTestNow();

        return compact('inv', 'failed', 'paid', 'debit', 'credit', 'note');
    }

    public function test_the_history_merges_the_three_sources_with_their_nature_and_an_allow_listed_projection(): void
    {
        $s = $this->story();
        $res = $this->api()->getJson('/api/billing/history?per_page=50')->assertOk();
        $rows = collect($res->json('data'))->keyBy('ref');

        $this->assertSame(6, $res->json('total'), '2 payments + 1 issued credit note + 3 wallet movements ; a draft is not a document yet');
        $this->assertSame('credit_note:'.$s['note']->id, $res->json('data.0.ref'), 'most recent first');

        $failed = $rows['payment:'.$s['failed']->id];
        $this->assertSame(['attempt', 'failed', 'method_unusable'], [$failed['nature'], $failed['status'], $failed['failure_reason']]);
        $paid = $rows['payment:'.$s['paid']->id];
        $this->assertSame(['funds', 'online', 'Visa •••• 4242', 'INV-H-1'], [$paid['nature'], $paid['channel'], $paid['method'], $paid['invoice']['number']]);

        $note = $rows['credit_note:'.$s['note']->id];
        $this->assertSame(['document', 'refund', true, 'wallet:'.$s['credit']->id], [$note['nature'], $note['kind'], $note['credited_to_wallet'], $note['wallet_ref']]);

        $debit = $rows['wallet:'.$s['debit']->id];
        $this->assertSame(['wallet', 'debit', 'invoice_settlement', $s['inv']->id], [$debit['nature'], $debit['status'], $debit['origin'], $debit['invoice']['id']]);
        $adjust = $rows->first(fn ($r) => ($r['origin'] ?? null) === 'adjustment');
        $this->assertSame(['credit', 1000], [$adjust['status'], $adjust['amount']]);

        // Allow-list : exactly these keys, and nothing internal anywhere in the response
        $this->assertSame(['ref', 'type', 'id', 'invoice', 'subscription_id', 'occurred_at', 'nature', 'status', 'amount', 'currency', 'channel', 'method', 'failure_reason'], array_keys($failed));
        $this->assertSame(['ref', 'type', 'id', 'invoice', 'subscription_id', 'occurred_at', 'nature', 'status', 'amount', 'currency', 'origin', 'balance_after', 'credit_note_ref'], array_keys($debit));
        foreach (['pi_secret', 'cus_x', 'idem-1', 'Raw bank text', 'goodwill', 're_secret', 'provider_payment_id', 'metadata', 'description', 'idempotency'] as $needle) {
            $this->assertStringNotContainsString($needle, $res->getContent(), "« {$needle} » must never reach Company");
        }
    }

    public function test_filters_and_a_stable_pagination(): void
    {
        $s = $this->story();

        $this->assertSame(2, $this->api()->getJson('/api/billing/history?type=payment')->json('total'));
        $this->assertSame(['payment:'.$s['failed']->id], array_column($this->api()->getJson('/api/billing/history?type=payment&status=failed')->json('data'), 'ref'));
        $this->assertSame(2, $this->api()->getJson('/api/billing/history?type=wallet&status=credit')->json('total'));
        $this->assertSame(1, $this->api()->getJson('/api/billing/history?type=credit_note')->json('total'));
        $this->assertSame(1, $this->api()->getJson('/api/billing/history?from=2026-11-01&to=2026-11-01')->json('total'));
        $this->api()->getJson('/api/billing/history?type=ledger')->assertStatus(422);

        // Three rows share 2026-11-02 10:00:00 : pages of 2 never overlap nor skip one
        $all = array_column($this->api()->getJson('/api/billing/history?per_page=50')->json('data'), 'ref');
        $paged = [];
        foreach ([1, 2, 3] as $p) {
            $paged = [...$paged, ...array_column($this->api()->getJson("/api/billing/history?per_page=2&page={$p}")->json('data'), 'ref')];
        }
        $this->assertSame($all, $paged);
        $this->assertSame(3, $this->api()->getJson('/api/billing/history?per_page=2')->json('last_page'));
    }

    public function test_the_detail_links_an_operation_to_what_touched_the_same_invoice(): void
    {
        $s = $this->story();

        $d = $this->api()->getJson('/api/billing/history/payment/'.$s['paid']->id)->assertOk();
        $this->assertSame('payment:'.$s['paid']->id, $d->json('item.ref'));
        $this->assertEqualsCanonicalizing(
            ['payment:'.$s['failed']->id, 'credit_note:'.$s['note']->id, 'wallet:'.$s['debit']->id],
            array_column($d->json('related'), 'ref'),
            'the other attempt, the credit note and the wallet settlement of the same invoice',
        );

        $n = $this->api()->getJson('/api/billing/history/credit_note/'.$s['note']->id)->assertOk();
        $this->assertContains('wallet:'.$s['credit']->id, array_column($n->json('related'), 'ref'), 'a credit note credited to the wallet shows that credit — one operation, not two refunds');
    }

    public function test_no_company_reads_another_companys_operations(): void
    {
        $s = $this->story();
        [$other, $otherOwner] = $this->makeCompany('other-co');
        $theirs = $this->invoice($other, 'INV-O-1');
        $theirPay = Payment::create(['company_id' => $other->id, 'invoice_id' => $theirs->id, 'amount' => 999, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'stripe']);
        $theirTx = WalletLedger::credit(company: $other, amount: 999, sourceType: 'admin_adjustment');
        $theirNote = CreditNote::create(['number' => 'AV-O', 'company_id' => $other->id, 'invoice_id' => $theirs->id, 'amount' => 999, 'currency' => 'EUR', 'reason' => 'x', 'status' => 'issued', 'issued_at' => now()]);

        $this->assertStringNotContainsString('999', $this->api()->getJson('/api/billing/history?per_page=100')->getContent());
        $this->api()->getJson('/api/billing/history/payment/'.$theirPay->id)->assertNotFound();
        $this->api()->getJson('/api/billing/history/credit_note/'.$theirNote->id)->assertNotFound();
        $this->api()->getJson('/api/billing/history/wallet/'.$theirTx->id)->assertNotFound();
        $this->api()->getJson('/api/billing/history/ledger/1')->assertNotFound();

        // and the other company sees only its own three operations
        $this->assertSame(3, $this->actingAs($otherOwner)->withHeaders(['X-Company-Id' => $other->id])->getJson('/api/billing/history')->json('total'));
        // a member of another company cannot use this company's header
        $this->actingAs($otherOwner)->withHeaders(['X-Company-Id' => $this->company->id])->getJson('/api/billing/history')->assertForbidden();
    }

    public function test_the_company_invoice_detail_and_activity_carry_no_platform_internal_field(): void
    {
        $s = $this->story();
        $s['inv']->update(['wallet_credit_applied' => 480]); // settled from the balance, fed by a Platform adjustment
        $detail = $this->api()->getJson('/api/billing/invoices/'.$s['inv']->id)->assertOk();
        $this->assertSame(__('billing.wallet_adjustment'), $detail->json('invoice.wallet_credit_sources.0.description'), 'the operator\'s reason is internal');
        $this->assertStringNotContainsString('goodwill', $detail->getContent());
        $this->assertArrayNotHasKey('ledger_entries', $detail->json('invoice'));
        $this->assertArrayNotHasKey('provider_payment_id', $detail->json('invoice.payments.0'));
        $this->assertStringNotContainsString('pi_secret', $detail->getContent());

        CompanyAuditLog::create(['company_id' => $this->company->id, 'action' => 'plan.changed', 'severity' => 'info', 'created_at' => now(),
            'metadata' => ['from_plan' => 'pro', 'to_plan' => 'business', 'correlation_id' => 'corr-9', 'stripe_customer_id' => 'cus_x']]);
        $events = $this->api()->getJson('/api/billing/timeline')->assertOk()->json('events');
        $this->assertSameJsonContent(['from_plan' => 'pro', 'to_plan' => 'business'], $events[0]['metadata']);
    }
}
