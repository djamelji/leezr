<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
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
 * P1b-7b (ADR-966.11) — acts, pay and departure pay : CLOSED by default ; once opened, really exported for a recipient
 * holding the permission on the whole company (ADR-966.12), never an author's internal id nor the twin's data.
 */
class DataExtractActsPayTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN = ['core.documents:documents' => ['decision' => 'historical'], 'workforce:acts' => ['decision' => 'owner, test'],
        'workforce:exit_pay' => ['decision' => 'owner, test'], 'workforce_contract:compensation' => ['decision' => 'owner, test']];

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        CompanyPermissionCatalog::sync();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr');
        [$this->company, $this->owner] = $this->seedCompany('Actes', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: User} */
    private function seedCompany(string $name, string $m): array
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $owner = User::factory()->create(['first_name' => "Olga $m", 'last_name' => 'Owner']);
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Salarié $m", 'employee_number' => "MAT-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $type = DB::table('workforce_act_types')->insertGetId(['company_id' => $c->id, 'key' => "livraison_$m", 'name' => "Livraison $m"] + $at);
        $rate = DB::table('workforce_act_rates')->insertGetId(['company_id' => $c->id, 'act_type_id' => $type, 'scope' => 'company', 'amount_cents' => 4321, 'currency' => 'EUR',
            'effective_from' => '2026-01-01', 'created_by' => $owner->id] + $at);
        DB::table('workforce_act_records')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'act_type_id' => $type, 'date' => '2026-03-02', 'quantity' => 3,
            'unit_amount_cents' => 4321, 'total_cents' => 12963, 'currency' => 'EUR', 'rate_id' => $rate, 'status' => 'approved', 'reference' => "BL-$m", 'declared_by' => $owner->id] + $at);
        $contract = DB::table('workforce_employment_contracts')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2024-06-01'] + $at);
        DB::table('workforce_compensation_plans')->insert(['company_id' => $c->id, 'contract_id' => $contract, 'compensation_type' => 'monthly', 'base_salary_cents' => 314159,
            'currency' => 'EUR', 'effective_from' => '2024-06-01', 'benefits' => json_encode([['code' => 'TR', 'label' => "Titres-restaurant $m", 'amount_cents' => 900, 'is_cash' => false, 'hidden_key' => "BENEFIT-HIDDEN-$m"]])] + $at);
        DB::table('workforce_contract_amendments')->insert(['company_id' => $c->id, 'contract_id' => $contract, 'employee_id' => $e->id, 'type' => 'salary', 'effective_date' => '2026-03-01',
            'status' => 'applied', 'changes' => json_encode([['field' => 'base_salary_cents', 'before' => 300000, 'after' => 271828], ['field' => 'job_title', 'before' => 'Agent', 'after' => 'Chef']])] + $at);
        $settlement = DB::table('workforce_exit_settlements')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'termination_date' => '2026-03-31', 'end_kind' => 'resignation',
            'inputs' => json_encode(['other_element' => ['value' => 5000, 'reason' => "Prime $m", 'label' => 'Prime', 'by' => $owner->id, 'at' => '2026-03-10T10:00:00+00:00']]),
            'inputs_fingerprint' => "FP-$m", 'computed_by' => $owner->id] + $at);
        DB::table('workforce_exit_settlement_items')->insert(['company_id' => $c->id, 'settlement_id' => $settlement, 'item_key' => 'paid_leave_indemnity', 'gross_cents' => 161803,
            'state' => 'validated', 'origin' => json_encode(['method' => 'tenth', 'rule' => ['layer' => 'law', 'reference' => 'L3141-24']]),
            'justification' => json_encode(['rule' => 'L3141-24', 'tenth_cents' => 161803, 'brand_new_key' => "UNCLASSIFIED-$m"]), 'missing' => json_encode([]),
            'history' => json_encode([['action' => 'validated', 'at' => '2026-03-12', 'by' => $owner->id]])] + $at);
        DB::table('workforce_exit_documents')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'termination_date' => '2026-03-31', 'kind' => 'settlement_receipt', 'status' => 'open',
            'corrections' => json_encode(['net_paid' => ['value' => 141421, 'reason' => "Écart $m", 'by' => $owner->id, 'at' => '2026-03-12', 'history' => []]]),
            'payment_confirmation' => json_encode(['reference' => "VIR-$m", 'debited_on' => '2026-03-31', 'by' => $owner->id, 'at' => '2026-03-31'])] + $at);

        return [$c, $owner];
    }

    /** @return array<string, string> */
    private function archive(?User $recipient = null): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => ($recipient ?? $this->owner)->id]);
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

    public function test_closed_by_default(): void
    {
        $f = $this->archive();
        $this->assertSame([], array_values(array_filter(array_keys($f), fn ($n) => str_starts_with($n, 'workforce/acts/') || str_starts_with($n, 'workforce/departures/')
            || in_array($n, ['workforce/contracts/compensation_plans.csv', 'workforce/contracts/amendment_pay_changes.csv'], true))));
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['12963', '314159', '271828', '161803', '141421', 'VIR-EXP', 'BL-EXP'] as $never) {
            $this->assertStringNotContainsString($never, $all, "locked : $never");
        }
        // the content of the JSON cell, not its key order (a MySQL JSON column normalises it)
        \Tests\Support\ExtractContract::assertSameJson('[{"field":"base_salary_cents","before":null,"after":null,"masked":true},{"field":"job_title","before":"Agent","after":"Chef"}]',
            $this->rows($f['workforce/contracts/amendments.csv'])[0]['Changements (JSON, rémunération masquée)'], 'ordinary changes stay in the ordinary dataset');
    }

    public function test_opened_really_exported(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive();
        $act = $this->rows($f['workforce/acts/records.csv'])[0];
        $this->assertSame(['MAT-EXP', '12963', 'BL-EXP'], [$act['Salarié (matricule)'], $act['Total (centimes)'], $act[__('companyExport.columns.reference')]]);
        // a decimal : its value, written as the engine stores the column (« 3 » SQLite, « 3.00 » MySQL decimal(…,2)) — both a valid « decimal »
        $this->assertMatchesRegularExpression('/^3(\.0+)?$/', $act[__('companyExport.columns.quantity')]);
        $this->assertSame('4321', $this->rows($f['workforce/acts/rates.csv'])[0][__('companyExport.columns.amount_cents')]);
        $plan = $this->rows($f['workforce/contracts/compensation_plans.csv'])[0];
        $this->assertSame(['MAT-EXP', '314159'], [$plan['Salarié (matricule)'], $plan['Salaire de base (centimes)']]);
        \Tests\Support\ExtractContract::assertSameJson('[{"code":"TR","label":"Titres-restaurant EXP","amount_cents":900,"is_cash":false}]', $plan['Avantages (JSON)']);
        $pay = $this->rows($f['workforce/contracts/amendment_pay_changes.csv']);
        $this->assertSame([['base_salary_cents', '300000', '271828']], array_map(fn ($r) => [$r[__('companyExport.columns.field')], $r['Avant'], $r['Après']], $pay));
        $s = $this->rows($f['workforce/departures/settlements.csv'])[0];
        \Tests\Support\ExtractContract::assertSameJson('{"other_element":{"value":5000,"reason":"Prime EXP","label":"Prime","at":"2026-03-10T10:00:00+00:00"}}', $s['Éléments saisis (JSON)'], 'never the author\'s internal id');
        $item = $this->rows($f['workforce/departures/settlement_items.csv'])[0];
        $this->assertSame('161803', $item['Brut (centimes)']);
        \Tests\Support\ExtractContract::assertSameJson('{"rule":"L3141-24","tenth_cents":161803}', $item[__('companyExport.columns.justification')]);
        \Tests\Support\ExtractContract::assertSameJson('[{"action":"validated","at":"2026-03-12"}]', $item[__('companyExport.columns.history')]);
        $doc = $this->rows($f['workforce/departures/exit_document_pay.csv'])[0];
        \Tests\Support\ExtractContract::assertSameJson('{"net_paid":{"value":141421,"reason":"Écart EXP","at":"2026-03-12","history":[]}}', $doc['Corrections (JSON)']);
        \Tests\Support\ExtractContract::assertSameJson('{"reference":"VIR-EXP","debited_on":"2026-03-31","at":"2026-03-31"}', $doc['Confirmation de paiement (JSON)']);

        $m = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'exit_settlement_items.justification', 'brand_new_key');
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'compensation_plans.benefits', '*.hidden_key');
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['UNCLASSIFIED', 'BENEFIT-HIDDEN', 'FP-EXP', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }

    private function member(string $key, array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => $key, 'name' => $key]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    /** ADR-966.12 — a company-wide HR reader without the pay right : the employees' files, never an amount (acts included) */
    public function test_company_wide_reader_without_pay_gets_no_amount(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive($this->member('reader', ['workforce.view', 'workforce.view_all']));
        $this->assertArrayHasKey('workforce/contracts/amendments.csv', $f);
        foreach (['workforce/acts/records.csv', 'workforce/contracts/compensation_plans.csv', 'workforce/departures/settlements.csv'] as $never) {
            $this->assertArrayNotHasKey($never, $f);
        }
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['314159', '12963', '161803'] as $never) {
            $this->assertStringNotContainsString($never, $all);
        }
    }

    /** ADR-966.12 — a permission held on a TEAM only never opens a company-wide dataset, the pay right included */
    public function test_team_perimeter_never_opens_the_company(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive($this->member('manager', ['workforce.view', 'workforce.compensation_read']));
        foreach (['workforce/contracts/amendments.csv', 'workforce/acts/records.csv', 'workforce/contracts/compensation_plans.csv'] as $never) {
            $this->assertArrayNotHasKey($never, $f);
        }
        \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'dataset_perimeter_denied', 'workforce_contract:compensation', 'confidential', 'perimeter_denied');
        $this->assertStringNotContainsString('314159', \Tests\Support\ArchiveText::of($f));
    }

    public function test_hr_with_pay_right_on_the_whole_company_gets_everything_opened(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive($this->member('hr', ['workforce.view', 'workforce.manage', 'workforce.compensation_read']));
        foreach (['workforce/acts/records.csv', 'workforce/contracts/compensation_plans.csv', 'workforce/departures/settlements.csv', 'workforce/contracts/amendments.csv'] as $file) {
            $this->assertArrayHasKey($file, $f);
        }
    }

    /** ADR-966.16 — anomaly found by the P1c-2 audit : signatures are read within the employee perimeter in the application */
    public function test_signatures_need_the_whole_company_perimeter(): void
    {
        $dataset = collect(\App\Core\DataExtract\DataExtractRegistry::datasets())->firstWhere('key', 'workforce_signature:signatures');
        $this->assertSame('perimeter_denied', \App\Core\DataExtract\ExposurePolicy::refusal($dataset, $this->company, $this->member('sign', ['workforce_signature.view', 'workforce.view'])));
        $this->assertNull(\App\Core\DataExtract\ExposurePolicy::refusal($dataset, $this->company, $this->member('signhr', ['workforce_signature.view', 'workforce.view', 'workforce.view_all'])));
    }
}
