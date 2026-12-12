<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-5b (ADR-966) — expense claims and their receipts (shared file rule ; never a receipt the antivirus has not cleared),
 * announcements and read receipts, arrival invitations (answers to ORDINARY fields only ; never a token, a code, a delivery
 * error nor a candidate's unvalidated file), exit documents without pay figures, referrals without the link token,
 * contract amendments with their changes, pay values masked (ADR-966.11) — and never a twin's row.
 */
class DataExtractHrDetailsTest extends TestCase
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
        $this->company = $this->seedCompany('Humaine', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCompany(string $name, string $m): Company
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $hr = User::factory()->create(['first_name' => "Rita $m", 'last_name' => 'RH']);
        DB::table('memberships')->insert(['user_id' => $hr->id, 'company_id' => $c->id, 'role' => 'owner'] + $at);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Hugo', 'last_name' => "Rh $m", 'employee_number' => "E-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        Storage::disk('local')->put("expenses/{$c->id}/ticket-$m.pdf", "%PDF ticket $m");
        Storage::disk('local')->put("expenses/{$c->id}/pending-$m.pdf", "%PDF NOT-SCANNED-$m");
        foreach ([['ticket', 'clean', 4200], ['pending', 'pending', 1500]] as [$f, $scan, $amount]) {
            DB::table('workforce_expenses')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'spent_on' => '2026-03-05', 'category' => 'meal', 'amount_cents' => $amount,
                'currency' => 'EUR', 'description' => "Repas $f $m", 'receipt_path' => "expenses/{$c->id}/$f-$m.pdf", 'receipt_name' => "$f.pdf", 'receipt_status' => $scan,
                'receipt_engine' => "ENGINE-$m"] + $at);
        }
        $ann = DB::table('workforce_announcements')->insertGetId(['company_id' => $c->id, 'title' => "Réunion $m", 'body' => "Ordre du jour $m", 'created_by' => $hr->id] + $at);
        DB::table('workforce_announcement_receipts')->insert(['company_id' => $c->id, 'announcement_id' => $ann, 'employee_id' => $e->id, 'read_at' => now()] + $at);
        $inv = DB::table('onboarding_invitations')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'purpose' => 'arrival', 'candidate_email' => strtolower($m).'@cand.test',
            'token_hash' => "TOKEN-$m", 'code_hash' => "CODE-$m", 'delivery_error' => "SMTP-ERR-$m", 'hr_message' => "Bienvenue $m",
            'snapshot' => json_encode(['version' => 1, 'items' => [['code' => 'phone', 'kind' => 'field', 'label' => 'Téléphone', 'required' => false, 'sensitive' => false, 'internal' => "INT-$m"]]])] + $at);
        $plain = DB::table('field_definitions')->insertGetId(['company_id' => $c->id, 'code' => "shoe_size_$m", 'scope' => 'company_user', 'label' => 'Pointure', 'type' => 'string'] + $at);
        $secret = DB::table('field_definitions')->insertGetId(['company_id' => $c->id, 'code' => "nir_$m", 'scope' => 'company_user', 'label' => 'NIR', 'type' => 'string',
            'validation_rules' => json_encode(['sensitive' => true])] + $at);
        DB::table('onboarding_values')->insert([['onboarding_invitation_id' => $inv, 'field_definition_id' => $plain, 'value' => json_encode("43-$m")] + $at,
            ['onboarding_invitation_id' => $inv, 'field_definition_id' => $secret, 'value' => json_encode("NIR-SECRET-$m")] + $at]);
        DB::table('onboarding_uploads')->insert(['company_id' => $c->id, 'onboarding_invitation_id' => $inv, 'document_code' => 'id_card', 'files' => json_encode([['path' => "uploads/CANDIDATE-FILE-$m.pdf"]]),
            'scan_engine' => "SCAN-$m"] + $at);
        DB::table('workforce_exit_documents')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'termination_date' => '2026-03-31', 'kind' => 'work_certificate',
            'versions' => json_encode([['version' => 1, 'at' => '2026-03-31', 'released' => true]]), 'handover' => json_encode(['date' => '2026-03-31', 'method' => 'hand', 'note' => "Remis $m"]),
            'corrections' => json_encode([['value' => 'STC-AMOUNT-'.$m]]), 'payment_confirmation' => json_encode(['reference' => "PAY-REF-$m"])] + $at);
        DB::table('workforce_referrals')->insert(['company_id' => $c->id, 'referrer_user_id' => $hr->id, 'channel' => 'link', 'status' => 'submitted', 'referred_name' => "Zoé Cooptée $m",
            'token_hash' => "REF-TOKEN-$m", 'consent_at' => now()] + $at);
        $contract = DB::table('workforce_employment_contracts')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2024-06-01'] + $at);
        DB::table('workforce_contract_amendments')->insert(['company_id' => $c->id, 'contract_id' => $contract, 'employee_id' => $e->id, 'type' => 'salary', 'effective_date' => '2026-04-01',
            'reason' => "Promotion $m", 'changes' => json_encode([['field' => 'base_salary_cents', 'before' => 380000, 'after' => 987123], ['field' => 'job_title', 'before' => 'Agent', 'after' => "Chef $m"]])] + $at);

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

    public function test_hr_details_are_really_exported(): void
    {
        $f = $this->archive();
        $expenses = $this->rows($f['workforce/hr/expenses.csv']);
        $this->assertSame(['included', 'excluded_by_policy'], array_column($expenses, 'Justificatif (statut)'));
        $this->assertSame('%PDF ticket EXP', $f[$expenses[0]["Justificatif dans l'archive"]]);
        $this->assertSame(['E-EXP', '4200', 'Repas ticket EXP'], [$expenses[0]['Salarié (matricule)'], $expenses[0]['Montant (centimes)'], $expenses[0]['Description']]);
        $this->assertSame(['Réunion EXP', 'Ordre du jour EXP'], array_values(array_intersect_key($this->rows($f['workforce/hr/announcements.csv'])[0], array_flip(['Intitulé', 'Contenu']))));
        $this->assertSame('E-EXP', $this->rows($f['workforce/hr/announcement_receipts.csv'])[0]['Salarié (matricule)']);
        $inv = $this->rows($f['workforce/hr/onboarding_invitations.csv'])[0];
        $this->assertSame(['exp@cand.test', 'Bienvenue EXP'], [$inv['E-mail du candidat'], $inv['Message RH']]);
        $this->assertSame([['shoe_size_EXP', '"43-EXP"']], array_map(fn ($r) => [$r['Champ'], $r['Valeur']], $this->rows($f['workforce/hr/onboarding_answers.csv'])), 'ordinary field answers only');
        $this->assertSame('id_card', $this->rows($f['workforce/hr/onboarding_uploads.csv'])[0]['Document demandé']);
        $this->assertStringContainsString('Remis EXP', $this->rows($f['workforce/hr/exit_documents.csv'])[0]['Remise (JSON)']);
        $this->assertSame('Zoé Cooptée EXP', $this->rows($f['workforce/referral/referrals.csv'])[0]['Personne cooptée']);
        $this->assertSame(['salary', 'Promotion EXP'], array_values(array_intersect_key($this->rows($f['workforce/contracts/amendments.csv'])[0], array_flip(['Type', 'Motif']))));
        \Tests\Support\ExtractContract::assertSameJson('[{"field":"base_salary_cents","before":null,"after":null,"masked":true},{"field":"job_title","before":"Agent","after":"Chef EXP"}]',
            $this->rows($f['workforce/contracts/amendments.csv'])[0]['Changements (JSON, rémunération masquée)'], 'the application\'s rule without the pay right (ADR-966.11)');

        $manifest = json_decode($f['manifest.json'], true);
        $this->assertContains(['part' => 'expense_receipts', 'reason' => 'excluded_by_policy', 'count' => 1], $manifest['missing']);
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'onboarding_answers_classified', '1 ');
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'exit_pay_elsewhere', '1 ', 'workforce:exit_pay');
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'unclassified_keys', 'onboarding_invitations.snapshot', 'items.*.internal');
    }

    public function test_never_a_secret_an_unscanned_file_a_sensitive_answer_pay_or_the_twin(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['NOT-SCANNED', 'ENGINE-EXP', 'TOKEN-EXP', 'CODE-EXP', 'SMTP-ERR', 'INT-EXP', 'NIR-SECRET', 'CANDIDATE-FILE', 'SCAN-EXP', 'STC-AMOUNT', 'PAY-REF', 'REF-TOKEN',
            '987123', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
