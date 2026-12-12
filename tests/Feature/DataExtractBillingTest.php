<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-2 (ADR-966) — the company's billing detail really in the archive (lines, credit notes, payments, refunds, wallet,
 * add-ons, payment methods), never a Platform-internal or provider-side value, never a twin company's row.
 */
class DataExtractBillingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr');
        $this->company = $this->seedCompany('Facturée', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCompany(string $name, string $m): Company
    {
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $inv = DB::table('invoices')->insertGetId(['company_id' => $c->id, 'number' => "INV-$m-1", 'amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'amount_due' => 0, 'currency' => 'EUR',
            'status' => 'paid', 'issued_at' => '2026-03-01', 'period_start' => '2026-03-01', 'period_end' => '2026-04-01'] + $at);
        DB::table('invoice_lines')->insert(['invoice_id' => $inv, 'type' => 'plan', 'module_key' => null, 'description' => "Offre Pro $m", 'quantity' => 1, 'unit_amount' => 2900, 'amount' => 2900,
            'metadata' => json_encode(['analytics' => "internal-$m"]), 'created_at' => now()]);
        DB::table('invoice_lines')->insert(['invoice_id' => $inv, 'type' => 'addon', 'module_key' => 'logistics_shipments', 'description' => "Option expéditions $m", 'quantity' => 2, 'unit_amount' => 250, 'amount' => 500, 'created_at' => now()]);
        $note = DB::table('credit_notes')->insertGetId(['company_id' => $c->id, 'number' => "AV-$m-1", 'invoice_id' => $inv, 'amount' => 1200, 'currency' => 'EUR', 'reason' => "Geste commercial $m",
            'status' => 'issued', 'issued_at' => '2026-03-05 00:00:00', 'billing_snapshot' => json_encode(['legal_name' => "Raison $m"])] + $at);
        $pay = DB::table('payments')->insertGetId(['company_id' => $c->id, 'invoice_id' => $inv, 'amount' => 3480, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'stripe',
            'provider_payment_id' => "pi_secret_$m", 'metadata' => json_encode(['payment_intent' => "pi_meta_$m"])] + $at);
        DB::table('payment_refunds')->insert(['company_id' => $c->id, 'payment_id' => $pay, 'invoice_id' => $inv, 'credit_note_id' => $note, 'amount' => 1200, 'currency' => 'EUR', 'destination' => 'card',
            'status' => 'succeeded', 'origin' => 'credit_note', 'idempotency_key' => "idem-$m", 'reason_internal' => "Note interne Platform $m", 'reason_public' => "Remboursement de l'avoir $m",
            'contradiction_note' => "Contradiction $m", 'last_error' => "Erreur technique $m", 'provider_refund_id' => "re_secret_$m", 'processed_at' => '2026-03-06 10:00:00'] + $at);
        $wallet = DB::table('company_wallets')->insertGetId(['company_id' => $c->id, 'currency' => 'EUR', 'cached_balance' => 777777] + $at);
        DB::table('company_wallet_transactions')->insert(['wallet_id' => $wallet, 'type' => 'credit', 'amount' => 1500, 'balance_after' => 1500, 'source_type' => 'credit_note',
            'description' => "Crédit avoir $m", 'actor_type' => 'platform_user', 'idempotency_key' => "widem-$m", 'created_at' => now()]);
        DB::table('company_wallet_transactions')->insert(['wallet_id' => $wallet, 'type' => 'credit', 'amount' => 100, 'balance_after' => 1600, 'source_type' => 'admin_adjustment',
            'description' => "Geste suite litige interne $m", 'actor_type' => 'admin', 'created_at' => now()->addMinute()]);
        DB::table('company_addon_subscriptions')->insert(['company_id' => $c->id, 'module_key' => 'logistics_shipments', 'interval' => 'monthly', 'amount_cents' => 500, 'currency' => 'EUR',
            'activated_at' => '2026-02-01 00:00:00', 'deactivated_at' => '2026-03-01 00:00:00', 'deactivation_reason' => "Plus utile $m"] + $at);
        DB::table('company_payment_profiles')->insert(['company_id' => $c->id, 'provider_key' => 'stripe', 'method_key' => 'card', 'label' => "Carte $m", 'provider_payment_method_id' => "pm_secret_$m",
            'metadata' => json_encode(['brand' => 'visa', 'last4' => $m === 'EXP' ? '4242' : '1881', 'exp_month' => 3, 'exp_year' => 2029]), 'is_default' => true, 'preferred_debit_day' => 5] + $at);
        DB::table('company_payment_customers')->insert(['company_id' => $c->id, 'provider_key' => 'stripe', 'provider_customer_id' => "cus_secret_$m"] + $at);

        return $c;
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => (DB::table('memberships')->where('company_id', $this->company->id)->where('role', 'owner')->value('user_id')
            ?? tap(User::factory()->create(), fn ($u) => $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'owner']))->id)]); // the recipient is the owner (ADR-966.10)
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_billing_detail_is_really_exported(): void
    {
        $f = $this->archive();
        $lines = $this->rows($f['billing/invoice_lines.csv']);
        $this->assertSame([['INV-EXP-1', 'plan', 'Offre Pro EXP', '1', '29,00', '29,00'], ['INV-EXP-1', 'addon', 'Option expéditions EXP', '2', '2,50', '5,00']],
            array_map(fn ($r) => [$r['Facture'], $r['Type'], $r['Description'], $r['Quantité'], $r['Prix unitaire'], $r['Montant TTC']], $lines));
        $this->assertSame('logistics_shipments', $lines[1]['Module']);
        $note = $this->rows($f['billing/credit_notes.csv'])[0];
        $this->assertSame(['AV-EXP-1', 'INV-EXP-1', '12,00', 'Geste commercial EXP'], [$note['Numéro'], $note['Facture'], $note['Montant TTC'], $note['Motif']]);
        $this->assertStringContainsString('Raison EXP', $note['Coordonnées de facturation (JSON)'], 'JSON kept with its row');
        $pay = $this->rows($f['billing/payments.csv'])[0];
        $this->assertSame(['INV-EXP-1', '34,80', 'succeeded', 'stripe'], [$pay['Facture'], $pay['Montant TTC'], $pay['Statut'], $pay['Prestataire']]);
        $refund = $this->rows($f['billing/refunds.csv'])[0];
        $this->assertSame(['INV-EXP-1', 'AV-EXP-1', '12,00', 'card', 'credit_note', "Remboursement de l'avoir EXP"],
            [$refund['Facture'], $refund['Avoir'], $refund['Montant TTC'], $refund['Destination'], $refund['Origine'], $refund['Motif']]);
        $wallet = $this->rows($f['billing/wallet.csv'])[0];
        $this->assertSame(['credit', '15,00', '15,00', 'Crédit avoir EXP'], [$wallet['Type'], $wallet['Montant TTC'], $wallet['Solde après'], $wallet['Description']]);
        $adjust = $this->rows($f['billing/wallet.csv'])[1];
        $this->assertSame(['admin_adjustment', __('billing.wallet_adjustment')], [$adjust['Source'], $adjust['Description']], 'the operator\'s free reason is replaced, as on the company screen');
        $addon = $this->rows($f['billing/addons.csv'])[0];
        $this->assertSame(['logistics_shipments', '5,00', 'Plus utile EXP'], [$addon['Module'], $addon['Montant TTC'], $addon['Motif de désactivation']]);
        $card = $this->rows($f['billing/payment_methods.csv'])[0];
        $this->assertSame(['Carte EXP', 'visa', '4242', '03/2029', 'yes', '5'], [$card['Libellé du moyen'], $card['Réseau'], $card['4 derniers chiffres'], $card['Expiration'], $card['Par défaut'], $card['Jour de prélèvement']]);
    }

    public function test_never_platform_internal_provider_side_or_twin_values(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['internal-EXP', 'pi_secret', 'pi_meta', 'idem-EXP', 'widem', 'Note interne Platform', 'Contradiction EXP', 'Erreur technique', 're_secret', 'pm_secret', 'cus_secret',
            '7777,77', 'platform_user', 'TWIN', '1881', 'litige interne'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
