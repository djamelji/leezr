<?php

namespace Tests\Feature;

use App\Core\Billing\AdminInvoiceMutationService;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\InvoicePayNowService;
use App\Core\Billing\LedgerService;
use App\Core\Billing\WalletLedger;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-969.4 — the ledger's receivable (AR) equals the canonical receivable (amount_due of the open claims, net of write-offs)
 * through the real cycle : issuance, wallet before / after issuance, offline payment, void (unpaid, after wallet, partially
 * paid), write-off. Debit = credit in every case ; a void leaves no revenue on the unpaid part ; replays post nothing twice.
 */
class Adr969LedgerCycleTest extends TestCase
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

    private function issued(Company $c, int $ht = 10000): Invoice
    {
        $inv = InvoiceIssuer::createDraft($c);
        InvoiceIssuer::addLine($inv, 'plan', 'Plan', $ht);

        return InvoiceIssuer::finalize($inv->fresh(), true);
    }

    private function check(string $label, Company $c, array $accounts = []): void
    {
        $ar = (int) DB::table('financial_ledger_entries')->where('company_id', $c->id)->where('account_code', 'AR')->sum(DB::raw('debit - credit'));
        $claims = app(\App\Core\Billing\ReadModels\ReceivablesReadService::class)->snapshot($c->id)['currencies']['EUR']['outstanding_cents'] ?? 0;
        $bal = DB::table('financial_ledger_entries')->where('company_id', $c->id)->selectRaw('sum(debit) d, sum(credit) c')->first();
        $this->assertSame($claims, $ar, "$label : ledger AR = canonical receivable");
        $this->assertSame((int) $bal->d, (int) $bal->c, "$label : balanced");
        $acc = DB::table('financial_ledger_entries')->where('company_id', $c->id)->selectRaw('account_code, sum(credit - debit) n')->groupBy('account_code')->pluck('n', 'account_code')->map(fn ($v) => (int) $v)->all();
        foreach ($accounts as $code => $net) {
            $this->assertSame($net, $acc[$code] ?? 0, "$label : $code");
        }
    }

    public function test_ledger_receivable_follows_the_invoice_cycle(): void
    {
        $mk = fn ($s) => Company::create(['name' => $s, 'slug' => $s, 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);

        $a = $mk('s1-issued');
        $this->issued($a);
        $this->check('S1 issued', $a);

        $b = $mk('s2-wallet-before');
        WalletLedger::credit($b, 5000, 'admin_adjustment');
        $this->issued($b);
        $this->check('S2 wallet before issue', $b);

        $c = $mk('s3-wallet-paynow');
        $this->issued($c);
        WalletLedger::credit($c, 5000, 'admin_adjustment');
        InvoicePayNowService::payNow($c, 'k3');
        $this->check('S3 wallet pay-now partial', $c, ['REVENUE' => 5833, 'VAT_PAYABLE' => 1167]); // = S2 : the moment of the wallet changes nothing

        $d = $mk('s4-offline');
        $i = $this->issued($d);
        app(AdminInvoiceMutationService::class)->markPaidOffline($i, 'k4');
        $this->check('S4 paid offline', $d);

        $e = $mk('s5-void');
        $i = $this->issued($e);
        app(AdminInvoiceMutationService::class)->void($i, 'k5');
        $this->check('S5 void unpaid', $e, ['REVENUE' => 0, 'VAT_PAYABLE' => 0]);
        app(AdminInvoiceMutationService::class)->void($i->fresh(), 'k5'); // replay
        LedgerService::recordInvoiceVoided($i->fresh());
        $this->check('S5 replayed', $e, ['REVENUE' => 0]);

        $f = $mk('s6-void-wallet');
        WalletLedger::credit($f, 5000, 'admin_adjustment');
        $i = $this->issued($f);
        app(AdminInvoiceMutationService::class)->void($i, 'k6');
        $this->check('S6 void after wallet', $f);

        $g = $mk('s7-writeoff');
        $i = $this->issued($g);
        $i->update(['status' => 'uncollectible']);
        LedgerService::recordWriteOff($i);
        $this->check('S7 write-off', $g);

        $h = $mk('s8-paynow-void-rest');
        $i = $this->issued($h);
        WalletLedger::credit($h, 3000, 'admin_adjustment');
        InvoicePayNowService::payNow($h, 'k8');
        app(AdminInvoiceMutationService::class)->void($i->fresh(), 'k8v');
        $this->check('S8 partial then void', $h);
    }
}
