<?php

namespace Tests\Feature;

use App\Core\Billing\LedgerEntry;
use App\Core\Billing\ReadModels\FinanceReconciliationService;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Billing Cockpit 2.0 — PRIORITY 1 reconciliation (read-only). Proves the ledger↔documents
 * reconciliation and that divergences surface as explicit anomalies (never masked), per currency,
 * in integer cents.
 */
class FinanceReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        // ADR-969 — the real id (MySQL never resets auto-increment between tests : « 1 » broke the payments foreign key)
        $this->cid = Company::create(['jobdomain_key' => 'logistique', 'name' => 'Co1', 'slug' => 'co1', 'market_key' => 'FR'])->id;
    }

    private int $cid;

    private function invoice(array $a): int
    {
        return DB::table('invoices')->insertGetId(array_merge([
            'company_id' => $this->cid, 'number' => 'INV-'.uniqid(), 'amount' => 0, 'subtotal' => 0, 'tax_amount' => 0,
            'amount_due' => 0, 'currency' => 'EUR', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ], $a));
    }

    private function ledger(array $a): void
    {
        LedgerEntry::create(array_merge([
            'company_id' => $this->cid, 'currency' => 'EUR', 'debit' => 0, 'credit' => 0,
            'reference_type' => 'invoice', 'reference_id' => 1,
            'correlation_id' => 'rec-'.uniqid(), 'recorded_at' => now(),
        ], $a));
    }

    public function test_reconciled_scenario_has_no_ar_gap_or_anomalies(): void
    {
        // Invoice TTC 2280 (HT 1900 + VAT 380), open, amount_due 2280.
        $inv = $this->invoice(['amount' => 2280, 'subtotal' => 1900, 'tax_amount' => 380, 'amount_due' => 2280, 'status' => 'open']);
        $this->ledger(['reference_id' => $inv, 'entry_type' => 'invoice_issued', 'account_code' => 'AR', 'debit' => 2280]);
        $this->ledger(['reference_id' => $inv, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'credit' => 1900]);
        $this->ledger(['reference_id' => $inv, 'entry_type' => 'invoice_issued', 'account_code' => 'VAT_PAYABLE', 'credit' => 380]);

        $r = FinanceReconciliationService::report();
        $eur = collect($r['by_currency'])->firstWhere('currency', 'EUR');

        $this->assertSame(2280, $eur['ledger_ar']);
        $this->assertSame(2280, $eur['invoices_outstanding']);
        $this->assertSame(0, $eur['gap_ar_vs_invoices'], 'ledger AR reconciles to invoice amount_due');
        $this->assertFalse($r['multi_currency']);
        $this->assertCount(0, $r['anomalies']);
    }

    public function test_receivables_drilldown_explains_net_as_gross_minus_writeoff(): void
    {
        // Reproduce PROD: 3 open invoices (2280+3480+1080 = 6840 TTC) + 1 uncollectible written-off (3480).
        foreach ([2280, 3480, 1080] as $due) {
            $this->invoice(['amount' => $due, 'amount_due' => $due, 'status' => 'open']);
        }
        $wo = $this->invoice(['amount' => 3480, 'amount_due' => 3480, 'status' => 'uncollectible']);
        // Ledger: AR debits for all 4, write-off credit for the uncollectible one.
        foreach ([2280, 3480, 1080, 3480] as $i => $d) {
            $this->ledger(['reference_id' => $i + 1, 'entry_type' => 'invoice_issued', 'account_code' => 'AR', 'debit' => $d]);
        }
        $this->ledger(['reference_id' => $wo, 'entry_type' => 'writeoff', 'account_code' => 'AR', 'credit' => 3480]);
        $this->ledger(['reference_id' => $wo, 'entry_type' => 'writeoff', 'account_code' => 'BAD_DEBT', 'debit' => 3480]);

        $eur = collect(FinanceReconciliationService::receivablesBreakdown())->firstWhere('currency', 'EUR');

        $this->assertSame(10320, $eur['gross_documents_cents'], 'gross = 103,20 €');
        $this->assertSame(3480, $eur['written_off_cents'], 'written-off (uncollectible) = 34,80 €');
        $this->assertSame(6840, $eur['net_recoverable_cents'], 'net = 68,40 € = gross − write-off');
        $this->assertSame(6840, $eur['ledger_ar_cents']);
        $this->assertTrue($eur['reconciled'], 'documents net of write-offs reconciles to ledger AR');
        $this->assertSame(4, count($eur['invoices']));
    }

    public function test_revenue_drilldown_total_equals_kpi_for_the_period(): void
    {
        foreach ([[1, 1900], [2, 2900], [3, 900]] as [$ref, $ht]) {
            $this->ledger(['reference_id' => $ref, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'credit' => $ht, 'recorded_at' => now()->copy()->subDays(3)]);
        }
        // An old REVENUE credit outside the 30-day window must be excluded.
        $this->ledger(['reference_id' => 9, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'credit' => 3480, 'recorded_at' => now()->copy()->subMonths(5)]);

        $eur = collect(FinanceReconciliationService::revenueBreakdown(now()->copy()->subDays(30), now()))->firstWhere('currency', 'EUR');

        $this->assertSame(5700, $eur['revenue_ht_cents'], 'drill-down total = 57,00 € = KPI revenue 30d');
        $this->assertSame(3, count($eur['invoices']), 'only the 3 in-window invoices contribute');
    }

    public function test_aging_buckets_by_due_date_and_separates_written_off(): void
    {
        $asOf = \Carbon\Carbon::parse('2026-06-01');
        // not due (due in future)
        $this->invoice(['amount' => 1000, 'amount_due' => 1000, 'status' => 'open', 'due_at' => '2026-06-20']);
        // 0-30 (due 15 days ago)
        $this->invoice(['amount' => 2000, 'amount_due' => 2000, 'status' => 'open', 'due_at' => '2026-05-17']);
        // 31-60 (due 45 days ago)
        $this->invoice(['amount' => 3000, 'amount_due' => 3000, 'status' => 'open', 'due_at' => '2026-04-17']);
        // 90+ (due ~150 days ago)
        $this->invoice(['amount' => 4000, 'amount_due' => 4000, 'status' => 'open', 'due_at' => '2026-01-02']);
        // written off (uncollectible WITH its ledger write-off) — excluded from recoverable buckets
        $wo = $this->invoice(['amount' => 3480, 'amount_due' => 3480, 'status' => 'uncollectible', 'due_at' => '2026-02-01']);
        $this->ledger(['reference_id' => $wo, 'entry_type' => 'writeoff', 'account_code' => 'BAD_DEBT', 'debit' => 3480]);
        // ADR-968.3 — uncollectible WITHOUT write-off (a failed SEPA debit) : still a claim, in recovery, in its age bucket (61-90)
        $this->invoice(['amount' => 500, 'amount_due' => 500, 'status' => 'uncollectible', 'due_at' => '2026-03-20']);
        // void and paid never count
        $this->invoice(['amount' => 700, 'amount_due' => 700, 'status' => 'void', 'due_at' => '2026-01-02']);
        $this->invoice(['amount' => 900, 'amount_due' => 0, 'status' => 'paid', 'due_at' => '2026-01-02']);

        $eur = collect(FinanceReconciliationService::agingReport(null, $asOf))->firstWhere('currency', 'EUR');

        $this->assertSame(1000, $eur['buckets']['not_due']);
        $this->assertSame(2000, $eur['buckets']['d0_30']);
        $this->assertSame(3000, $eur['buckets']['d31_60']);
        $this->assertSame(500, $eur['buckets']['d61_90'], 'the claim in recovery keeps its age');
        $this->assertSame(4000, $eur['buckets']['d90_plus']);
        $this->assertSame(3480, $eur['buckets']['written_off'], 'bad debt reported separately');
        $this->assertSame(9500, $eur['overdue_cents'], 'overdue = 2000+3000+500+4000 (not_due + write-off excluded)');
        $this->assertSame(500, $eur['in_recovery_cents']);
        $this->assertSame(10500, $eur['net_recoverable_cents'], 'recoverable excludes the written-off balance');
        $this->assertSame(13980, $eur['total_documentary_cents']);
    }

    public function test_divergences_surface_as_anomalies(): void
    {
        // (1) AR gap: invoice amount_due 1000 but no AR ledger debit → ledger_ar(0) ≠ outstanding(1000).
        $this->invoice(['amount' => 1000, 'subtotal' => 1000, 'amount_due' => 1000, 'status' => 'open']);

        // (2) VAT anomaly: taxed invoice issued to the ledger WITHOUT a VAT_PAYABLE line (booked TTC).
        $inv2 = $this->invoice(['amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'amount_due' => 0, 'status' => 'paid']);
        $this->ledger(['reference_id' => $inv2, 'entry_type' => 'invoice_issued', 'account_code' => 'AR', 'debit' => 3480]);
        $this->ledger(['reference_id' => $inv2, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'credit' => 3480]);

        // (3) Unreconciled payment: a succeeded payment with no ledger payment_received entry.
        DB::table('payments')->insert(['company_id' => $this->cid, 'amount' => 3480, 'currency' => 'EUR', 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now()]);

        $r = FinanceReconciliationService::report();
        $types = collect($r['anomalies'])->pluck('type')->all();

        $this->assertContains('ar_ledger_vs_invoices_mismatch', $types);
        $this->assertContains('revenue_booked_without_vat_split', $types);
        $this->assertContains('payment_not_reconciled', $types);

        // The KPI is NOT silently adjusted: the gap is reported with its exact cents.
        $arAnomaly = collect($r['anomalies'])->firstWhere('type', 'ar_ledger_vs_invoices_mismatch');
        // ledger_ar = 3480 (inv2 AR debit); invoices_outstanding = 1000 (inv1 open) + 0 (inv2 paid) = 1000.
        $this->assertSame(2480, $arAnomaly['gap_cents']);
    }
}
