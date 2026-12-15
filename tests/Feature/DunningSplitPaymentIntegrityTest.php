<?php

namespace Tests\Feature;

use App\Core\Billing\Dunning\DunningRetryStrategy;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\Payment;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-MF3B-C (P0) — a dunning payment made partly by the wallet and partly by card settles the invoice for real :
 * amount_due 0, wallet_credit_applied = what the wallet paid, no receivable left in the ledger, balanced entries, no
 * double debit of the wallet, no double count of the card share — whatever the order (engine first, webhook first) and
 * however many times it runs. A card share that is not received settles nothing.
 */
class DunningSplitPaymentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        Carbon::setTestNow(Carbon::parse('2026-03-10'));

        $this->company = Company::create(['name' => 'Split Co', 'slug' => 'split-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->subscription = Subscription::create([
            'company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'current_period_start' => Carbon::parse('2026-03-01'), 'current_period_end' => Carbon::parse('2026-03-31'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function overdueInvoice(int $amount = 2900): Invoice
    {
        $invoice = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($invoice, 'plan', 'Pro plan', $amount);
        $invoice = InvoiceIssuer::finalize($invoice);
        $invoice->update(['status' => 'overdue', 'due_at' => Carbon::parse('2026-03-01')]);

        return $invoice->fresh();
    }

    private function receivable(): int
    {
        return (int) LedgerEntry::where('company_id', $this->company->id)->where('account_code', 'AR')->sum('debit')
            - (int) LedgerEntry::where('company_id', $this->company->id)->where('account_code', 'AR')->sum('credit');
    }

    private function assertLedgerBalanced(): void
    {
        foreach (LedgerEntry::where('company_id', $this->company->id)->get()->groupBy('correlation_id') as $cid => $rows) {
            $this->assertSame((int) $rows->sum('debit'), (int) $rows->sum('credit'), "entries of correlation {$cid} are balanced");
        }
    }

    private function finalize(Invoice $invoice, array $split): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($invoice, $split) {
            $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->first();

            return DunningRetryStrategy::finalizeSplitPayment($locked, $split, $locked->retry_count + 1);
        });
    }

    private function split(int $wallet, int $card, string $pi = 'pi_split_1'): array
    {
        return ['wallet_amount' => $wallet, 'provider_amount' => $card, 'provider_payment_id' => $pi, 'provider_key' => 'stripe'];
    }

    public function test_successful_split_settles_invoice_wallet_and_ledger(): void
    {
        $invoice = $this->overdueInvoice(2900);
        $due = $invoice->amount_due;
        WalletLedger::credit($this->company, 1000, 'admin_adjustment', actorType: 'platform_user', actorId: 1);

        $this->assertTrue($this->finalize($invoice, $this->split(1000, $due - 1000)));

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(0, (int) $invoice->amount_due);
        $this->assertSame(1000, (int) $invoice->wallet_credit_applied, 'exactly what the wallet paid');
        $this->assertSame(0, WalletLedger::balance($this->company));
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, $this->receivable(), 'no receivable left in the ledger');
        $this->assertLedgerBalanced();
    }

    public function test_rerun_never_debits_the_wallet_twice_nor_counts_the_card_twice(): void
    {
        $invoice = $this->overdueInvoice(2900);
        $due = $invoice->amount_due;
        WalletLedger::credit($this->company, 1500, 'admin_adjustment', actorType: 'platform_user', actorId: 1);
        $this->assertTrue($this->finalize($invoice, $this->split(1000, $due - 1000)));

        // the engine re-runs : a paid invoice is never processed again
        Carbon::setTestNow(Carbon::parse('2026-03-20'));
        DunningEngine::processOverdueInvoices();

        $invoice->refresh();
        $this->assertSame(1000, (int) $invoice->wallet_credit_applied);
        $this->assertSame(500, WalletLedger::balance($this->company), 'the wallet is debited once');
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count(), 'the card share is recorded once');
        $this->assertSame(0, $this->receivable());
        $this->assertLedgerBalanced();
    }

    public function test_webhook_first_then_engine_settles_once(): void
    {
        $invoice = $this->overdueInvoice(2900);
        $due = $invoice->amount_due;
        WalletLedger::credit($this->company, 1000, 'admin_adjustment', actorType: 'platform_user', actorId: 1);

        // the card share confirmed by the provider before the engine finalizes : taken off what is due, never « paid »
        Payment::create(['company_id' => $this->company->id, 'subscription_id' => $this->subscription->id, 'invoice_id' => $invoice->id,
            'amount' => $due - 1000, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'stripe', 'provider_payment_id' => 'pi_split_1']);
        $invoice->update(['amount_due' => 1000]); // what StripeEventProcessor now does for a partial amount

        $this->assertTrue($this->finalize($invoice, $this->split(1000, $due - 1000)));

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(0, (int) $invoice->amount_due);
        $this->assertSame(1000, (int) $invoice->wallet_credit_applied);
        $this->assertSame(0, WalletLedger::balance($this->company));
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, $this->receivable());
        $this->assertLedgerBalanced();
    }

    public function test_split_that_does_not_cover_what_is_due_is_never_paid(): void
    {
        $invoice = $this->overdueInvoice(2900);
        $due = $invoice->amount_due;
        WalletLedger::credit($this->company, 500, 'admin_adjustment', actorType: 'platform_user', actorId: 1);

        // computed outside the lock with more wallet than is now available : the debit is refused, the card share stays
        $this->assertFalse($this->finalize($invoice, $this->split(1000, $due - 1000)));

        $invoice->refresh();
        $this->assertSame('overdue', $invoice->status, 'never « paid » on a partial settlement');
        $this->assertSame(1000, (int) $invoice->amount_due, 'what is due says the card share was received');
        $this->assertSame(0, (int) $invoice->wallet_credit_applied);
        $this->assertSame(500, WalletLedger::balance($this->company));
        $this->assertSame(1000, $this->receivable(), 'the ledger still holds exactly what is due');
        $this->assertLedgerBalanced();
    }

    public function test_full_wallet_dunning_payment_leaves_no_receivable(): void
    {
        $invoice = $this->overdueInvoice(2900);
        $due = $invoice->amount_due;
        $invoice->update(['next_retry_at' => Carbon::parse('2026-03-09')]);
        WalletLedger::credit($this->company, 5000, 'admin_adjustment', actorType: 'platform_user', actorId: 1);

        DunningEngine::processOverdueInvoices();

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(0, (int) $invoice->amount_due);
        $this->assertSame($due, (int) $invoice->wallet_credit_applied);
        $this->assertSame(0, $this->receivable());
        $this->assertLedgerBalanced();
    }
}
