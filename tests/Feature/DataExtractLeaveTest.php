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
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-1 (ADR-966) — leave data really in the company archive : several representative values of every covered table,
 * JSON and relations included ; balances RESTITUTED from the ledger (a corrupted cache changes nothing) ; sensitive columns
 * (reason, stoppage, metadata of requests) absent and declared ; never a twin company's rows ; exported even when the
 * leave module is switched off.
 */
class DataExtractLeaveTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase;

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
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr'); // headers of the French archive
        $this->company = $this->seedCompany('Congés Export', 'EXP', 'Arrêt maladie confidentiel');
        $this->seedCompany('Jumelle', 'TWIN', 'Motif jumelle');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCompany(string $name, string $marker, string $secretReason): Company
    {
        $c = Company::create(['name' => $name, 'slug' => strtolower($marker), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->activateCompanyModules($c);
        $this->owner ??= User::factory()->create(['first_name' => 'Rhéa', 'last_name' => 'Valideuse']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => 'Congé', 'employee_number' => "E-$marker", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $cp = DB::table('workforce_leave_types')->insertGetId(['company_id' => $c->id, 'code' => "CP-$marker", 'name' => "Congés payés $marker", 'category' => 'paid_leave',
            'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 2500, 'counting_unit' => 'working_days', 'durations' => json_encode(['min' => 'half_day']),
            'metadata' => json_encode(['legal_basis' => "loi-$marker"]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LeaveLedger::credit($c->id, $e->id, $cp, 208, 'accrual', '2026-01', "c-$marker-1", idempotencyKey: "accrual:{$e->id}:$cp:2026-01", description: "Acquisition $marker", metadata: ['origin' => "seed-$marker"]);
        LeaveLedger::credit($c->id, $e->id, $cp, 208, 'accrual', '2026-02', "c-$marker-2", idempotencyKey: "accrual:{$e->id}:$cp:2026-02",
            metadata: ['paid_leave' => ['basis' => 'ouvrables', 'reduced_days' => 3], 'future_diagnosis' => "secret-$marker"]); // an unknown key : dropped and declared
        $req = DB::table('workforce_leave_requests')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $cp, 'date_from' => '2026-03-02', 'date_to' => '2026-03-03',
            'days_count_hundredths' => 200, 'status' => 'approved', 'reviewer_id' => $this->owner->id, 'review_note' => "Bon repos $marker", 'reviewed_at' => '2026-02-20 09:00:00',
            'reason' => $secretReason, 'stoppage' => json_encode(['kind' => 'sick', 'note' => "stoppage-$marker"]), 'metadata' => json_encode(['justification' => "justif-$marker"]),
            'created_at' => now(), 'updated_at' => now()]);
        LeaveLedger::debit($c->id, $e->id, $cp, 200, 'consumption', '2026-03', "c-$marker-3", referenceType: 'leave_request', referenceId: $req, actorType: 'user', actorId: $this->owner->id);
        DB::table('leave_accrual_regularisations')->insert(['company_id' => $c->id, 'period_key' => '2025-12', 'status' => 'acknowledged', 'reason' => "Mois déjà réglé en paie $marker",
            'employees_credited' => 0, 'excluded_employee_ids' => json_encode([$e->id]), 'decided_by' => $this->owner->id, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // the cache is NOT the source : corrupt it, the archive must not follow it
        DB::table('workforce_leave_balances')->where('company_id', $c->id)->update(['cached_available' => 99999, 'cached_accrued' => 99999]);

        return $c;
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        if (! $this->owner->isOwnerOf($this->company)) { // the recipient is the owner (ADR-966.10)
            $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        }
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id]);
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

    /** @return list<array<string, string>> rows keyed by the (French) header */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_leave_data_is_really_exported(): void
    {
        $files = $this->archive();
        foreach (['types', 'ledger', 'balances', 'regularisations', 'requests'] as $f) {
            $this->assertArrayHasKey("workforce/leave/$f.csv", $files);
        }
        $types = $this->rows($files['workforce/leave/types.csv']);
        $this->assertSame([['CP-EXP', 'Congés payés EXP', '25.00', 'working_days', 'yes']], array_map(fn ($r) => [$r['Code'], $r['Libellé'], $r['Droit annuel'], $r['Unité de décompte'], $r['Actif']], $types));
        $this->assertStringContainsString('loi-EXP', $types[0]['Métadonnées (JSON)'], 'JSON kept with its row');
        $this->assertStringContainsString('half_day', $types[0]['Durées (JSON)']);

        $ledger = $this->rows($files['workforce/leave/ledger.csv']);
        $this->assertSame([['accrual', '2026-01', '2.08', '0.00'], ['accrual', '2026-02', '2.08', '0.00'], ['consumption', '2026-03', '0.00', '2.00']],
            array_map(fn ($r) => [$r["Type d'écriture"], $r['Période'], $r['Crédit'], $r['Débit']], $ledger));
        $this->assertSame('E-EXP', $ledger[0]['Matricule']);
        $this->assertSame('CP-EXP', $ledger[0]["Type d'absence"]);
        $this->assertSame('Acquisition EXP', $ledger[0]['Description']);
        $this->assertStringContainsString('seed-EXP', $ledger[0]['Métadonnées (JSON)']);
        $requests = $this->rows($files['workforce/leave/requests.csv']);
        $this->assertSame(['leave_request', $requests[0]['Demande'], 'Rhéa Valideuse'], [$ledger[2]['Origine'], $ledger[2]['Origine (id)'], $ledger[2]['Auteur']], 'the ledger points to the exported request');

        $balance = $this->rows($files['workforce/leave/balances.csv'])[0];
        $this->assertSame(['E-EXP', 'CP-EXP', '4.16', '2.00', '2.16'], [$balance['Matricule'], $balance["Type d'absence"], $balance['Acquis'], $balance['Pris'], $balance['Disponible']],
            'restituted from the ledger, never from the (corrupted) cache');

        $this->assertSame(['2026-03-02', '2026-03-03', '2.00', 'approved', 'Rhéa Valideuse', 'Bon repos EXP'],
            [$requests[0]['Du'], $requests[0]['Au'], $requests[0]['Jours'], $requests[0]['Statut'], $requests[0]['Valideur'], $requests[0]['Note du valideur']]);
        $reg = $this->rows($files['workforce/leave/regularisations.csv'])[0];
        $this->assertSame(['2025-12', 'acknowledged', 'Mois déjà réglé en paie EXP', 'E-EXP', 'Rhéa Valideuse'],
            [$reg['Période'], $reg['Statut'], $reg['Motif'], $reg['Personnes exclues (matricules)'], $reg['Décidé par']]);
    }

    public function test_sensitive_columns_are_absent_and_declared_and_nothing_of_the_twin_leaks(): void
    {
        $files = $this->archive();
        $all = \Tests\Support\ArchiveText::of($files);
        foreach (['Arrêt maladie confidentiel', 'stoppage-EXP', 'justif-EXP', 'accrual:', '99999', 'TWIN', 'Motif jumelle', 'loi-TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
        $m = json_decode($files['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'absence_details_elsewhere', 'workforce_leave:absence_files'); // the provisional exclusion is declared in the manifest
        \Tests\Support\ExtractContract::assertExcluded($m, 'leave_metadata_unclassified', 'future_diagnosis'); // an unknown JSON key is dropped AND declared
        $this->assertStringNotContainsString('secret-EXP', $all);
        $this->assertStringContainsString('reduced_days', $files['workforce/leave/ledger.csv'], 'classified keys kept');
    }

    public function test_exported_even_when_the_leave_module_is_switched_off(): void
    {
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'workforce_leave')->delete();
        DB::table('company_modules')->where('company_id', $this->company->id)->where('module_key', 'workforce_leave')->update(['is_enabled_for_company' => false]);
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($this->company->fresh(), 'workforce_leave'));
        $this->assertCount(3, $this->rows($this->archive()['workforce/leave/ledger.csv']), 'history stays recoverable');
    }
}
