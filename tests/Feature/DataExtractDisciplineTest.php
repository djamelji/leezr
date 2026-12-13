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
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-7c (ADR-966.13) — discipline and professional incidents : SENSITIVE, closed by default ; once opened, really exported
 * (files shipped, prescription by fact, unknown keys declared) ; NEVER a record about the person receiving the archive,
 * with every relation of it, and the manifest identical whether or not such a record exists (no count, no id).
 */
class DataExtractDisciplineTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private const OPEN = ['core.documents:documents' => ['decision' => 'historical'], 'workforce_discipline:discipline' => ['decision' => 'owner, test'],
        'workforce_incidents:incidents' => ['decision' => 'owner, test']];

    private Company $company;

    private User $owner;

    private User $hr;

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
        [$this->company, $this->owner] = $this->seedCompany('Discipline', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
        // an HR reader of the discipline, who is himself the subject of a procedure
        $this->hr = $this->member('hr', ['workforce_discipline.view', 'workforce_incidents.view']);
        $self = Employee::create(['company_id' => $this->company->id, 'user_id' => $this->hr->id, 'first_name' => 'Hugo', 'last_name' => 'RH', 'employee_number' => 'MAT-SELF',
            'status' => 'active', 'hire_date' => '2020-01-01']);
        $this->seedRecords($this->company, $self->id, 'SELF', $this->owner->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: User} */
    private function seedCompany(string $name, string $m): array
    {
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $owner = User::factory()->create(['first_name' => "Olga $m", 'last_name' => 'Owner']);
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Salarié $m", 'employee_number' => "MAT-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $this->seedRecords($c, $e->id, $m, $owner->id);
        $at = ['created_at' => now(), 'updated_at' => now()];
        DB::table('workforce_discipline_rules')->insert(['company_id' => $c->id, 'natures' => json_encode(['lateness', 'absence']), 'threshold' => 3, 'window_days' => 90,
            'effective_from' => '2026-01-01', 'updated_by' => $owner->id] + $at);
        DB::table('workforce_discipline_settings')->insert(['company_id' => $c->id, 'scale' => json_encode([['code' => 'warning', 'label' => "Avertissement $m", 'enabled' => true]]),
            'four_eyes' => true] + $at);

        return [$c, $owner];
    }

    private function seedRecords(Company $c, int $employeeId, string $m, int $by): void
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $incident = DB::table('workforce_work_incidents')->insertGetId(['company_id' => $c->id, 'employee_id' => $employeeId, 'category' => 'customer', 'occurred_on' => '2026-02-02',
            'known_on' => '2026-02-03', 'title' => "Incident $m", 'description' => "Client mécontent $m", 'employee_summary' => "Version salarié $m",
            'witnesses' => json_encode(["Témoin $m"]), 'status' => 'established', 'declared_by_user_id' => $by] + $at);
        Storage::disk('local')->put("work-incidents/{$c->id}/photo-$m.jpg", "PHOTO-$m");
        DB::table('workforce_work_incident_documents')->insert(['company_id' => $c->id, 'incident_id' => $incident, 'side' => 'declarer', 'communicable' => true,
            'path' => "work-incidents/{$c->id}/photo-$m.jpg", 'name' => "photo-$m.jpg", 'size' => 10, 'uploaded_by_user_id' => $by] + $at);
        DB::table('workforce_work_incident_events')->insert(['company_id' => $c->id, 'incident_id' => $incident, 'event' => 'observation', 'actor_kind' => 'employee',
            'payload' => json_encode(['text' => "Observation $m", 'documents' => 0]), 'created_at' => now()]);
        $fact = DB::table('workforce_discipline_facts')->insertGetId(['company_id' => $c->id, 'employee_id' => $employeeId, 'source_type' => 'work_incident', 'source_id' => $incident,
            'nature' => 'customer', 'occurred_on' => '2026-02-02', 'known_on' => '2026-02-03', 'known_on_origin' => 'declared', 'state' => 'sanctioned'] + $at);
        DB::table('workforce_discipline_fact_events')->insert(['company_id' => $c->id, 'fact_id' => $fact, 'event' => 'recorded', 'actor_user_id' => $by,
            'payload' => json_encode(['nature' => 'customer', 'state' => 'eligible']), 'created_at' => now()]);
        $case = DB::table('workforce_discipline_cases')->insertGetId(['company_id' => $c->id, 'employee_id' => $employeeId, 'path' => 'interview', 'summary' => "Procédure $m",
            'interview_report' => "Compte rendu $m", 'status' => 'closed', 'opened_by' => $by] + $at);
        DB::table('workforce_discipline_case_events')->insert(['company_id' => $c->id, 'case_id' => $case, 'event' => 'opened', 'actor_id' => $by,
            'payload' => json_encode(['facts' => [$fact], 'path' => 'interview', 'planned_sanction' => 'warning', 'internal_note' => "UNCLASSIFIED-$m"]), 'created_at' => now()]);
        Storage::disk('local')->put("discipline/{$c->id}/lettre-$m.pdf", "LETTRE-$m");
        DB::table('workforce_discipline_case_documents')->insert(['company_id' => $c->id, 'case_id' => $case, 'kind' => 'external', 'path' => "discipline/{$c->id}/lettre-$m.pdf",
            'name' => "lettre-$m.pdf", 'sha256' => hash('sha256', "LETTRE-$m"), 'uploaded_by' => $by, 'created_at' => now()]);
        DB::table('workforce_discipline_sanctions')->insert(['company_id' => $c->id, 'employee_id' => $employeeId, 'case_id' => $case, 'code' => 'warning', 'label' => "Avertissement $m",
            'decision_text' => "Décision $m", 'pronounced_on' => '2026-03-01', 'pronounced_by' => $by, 'status' => 'pronounced',
            'regulatory' => json_encode(['prescription' => [$fact => ['status' => 'ok', 'deadline' => '2026-04-03', 'rule_version_id' => 7]], 'earliest' => '2026-02-20', 'latest' => '2026-03-20'])] + $at);
    }

    private function member(string $key, array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => $key, 'name' => $key]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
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

    /** @return list<string> the self-rule exclusions, as the recipient reads them */
    private function selfRule(array $f): array
    {
        return array_values(array_map(fn ($e) => $e['what'].' | '.$e['reason'], array_filter(json_decode($f['manifest.json'], true)['exclusions'],
            fn ($e) => in_array($e['code'] ?? '', ['discipline_self', 'incidents_self'], true))));
    }

    public function test_closed_by_default(): void
    {
        $f = $this->archive();
        $this->assertSame([], array_values(array_filter(array_keys($f), fn ($n) => str_starts_with($n, 'workforce/discipline/') || str_starts_with($n, 'workforce/incidents/'))));
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['Procédure EXP', 'Compte rendu EXP', 'Décision EXP', 'Client mécontent EXP', 'Témoin EXP', 'LETTRE-EXP', 'PHOTO-EXP'] as $never) {
            $this->assertStringNotContainsString($never, $all, "locked : $never");
        }
        $m = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'dataset_', 'workforce_discipline:discipline', 'sensitive');
        \Tests\Support\ExtractContract::assertExcluded($m, 'dataset_', 'workforce_incidents:incidents', 'sensitive');
    }

    public function test_opened_really_exported_with_files(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive();
        $cases = collect($this->rows($f['workforce/discipline/cases.csv']))->keyBy(__('companyExport.columns.summary'));
        $this->assertSame(['MAT-EXP', 'interview', 'Compte rendu EXP'], [$cases['Procédure EXP']['Salarié (matricule)'], $cases['Procédure EXP']['Voie de procédure'],
            $cases['Procédure EXP']["Compte rendu d'entretien"]]);
        $this->assertArrayHasKey('Procédure SELF', $cases->all(), 'the owner is not the subject : he receives it');
        $sanction = collect($this->rows($f['workforce/discipline/sanctions.csv']))->firstWhere('Texte de la décision', 'Décision EXP');
        // the content, not the key order (a MySQL JSON column normalises the order of the keys)
        $checks = json_decode($sanction['Contrôles réglementaires (JSON)'], true);
        $this->assertEquals(['earliest' => '2026-02-20', 'latest' => '2026-03-20'], array_intersect_key($checks, ['earliest' => 1, 'latest' => 1]));
        $this->assertEquals([['status' => 'ok', 'deadline' => '2026-04-03', 'rule_version_id' => 7]], array_map(fn ($p) => array_diff_key($p, ['fact_id' => 1]), $checks['prescription']), 'the prescription by fact, as a list');
        $this->assertIsInt($checks['prescription'][0]['fact_id']);
        $doc = collect($this->rows($f['workforce/discipline/case_documents.csv']))->firstWhere(__('companyExport.columns.name'), 'lettre-EXP.pdf');
        $this->assertSame('included', $doc['État du fichier']);
        $this->assertSame('LETTRE-EXP', $f[$doc[__('companyExport.columns.file')]]);
        $incident = collect($this->rows($f['workforce/incidents/incidents.csv']))->firstWhere(__('companyExport.columns.title'), 'Incident EXP');
        $this->assertSame(['Client mécontent EXP', 'Version salarié EXP', '["Témoin EXP"]'], [$incident[__('companyExport.columns.description')], $incident['Version du salarié'], $incident['Témoins (JSON)']]);
        $photo = collect($this->rows($f['workforce/incidents/documents.csv']))->firstWhere(__('companyExport.columns.name'), 'photo-EXP.jpg');
        $this->assertSame('PHOTO-EXP', $f[$photo[__('companyExport.columns.file')]]);
        $this->assertSame('["lateness","absence"]', $this->rows($f['workforce/discipline/rules.csv'])[0]['Natures (JSON)']);

        \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'unclassified_keys', 'discipline_case_events.payload', 'internal_note');
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['UNCLASSIFIED', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }

    public function test_never_about_the_recipient_and_nothing_reveals_it(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive($this->hr);
        $this->assertArrayHasKey('workforce/discipline/cases.csv', $f);
        $this->assertStringContainsString('Procédure EXP', $f['workforce/discipline/cases.csv'], 'the other files are delivered');
        $leaks = array_keys(array_filter($f, fn ($content, $name) => str_contains($content, 'SELF') && $name !== 'workforce/employees.csv', ARRAY_FILTER_USE_BOTH));
        $this->assertSame([], $leaks, 'nothing about the recipient (case, fact, events, documents, sanction, incident, witnesses) — his own employee record aside');
        $selfFact = DB::table('workforce_discipline_facts')->join('workforce_employees as e', 'e.id', '=', 'workforce_discipline_facts.employee_id')
            ->where('e.employee_number', 'MAT-SELF')->value('workforce_discipline_facts.id');
        $this->assertNotContains((string) $selfFact, array_column($this->rows($f['workforce/discipline/fact_events.csv']), 'Fait'));

        // the manifest reads the same as for a recipient with no record at all : no count, no id
        $this->assertSame($this->selfRule($this->archive()), $this->selfRule($f));
        $this->assertCount(2, $this->selfRule($f));
    }

    public function test_any_of_the_application_permissions_and_never_without(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive($this->member('registry', ['workforce_discipline.facts_review']));
        $this->assertArrayHasKey('workforce/discipline/facts.csv', $f, 'facts_review alone reads the registry in the application');
        $this->assertArrayNotHasKey('workforce/incidents/incidents.csv', $f);

        $f = $this->archive($this->member('none', ['workforce.view', 'workforce.manage']));
        $this->assertArrayNotHasKey('workforce/discipline/facts.csv', $f);
        \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'dataset_permission_denied', 'workforce_discipline:discipline', 'sensitive', 'permission_denied');
    }

    /** ADR-966.13 (review B) — an employee linked to the recipient AFTER the build : the archive holds his file, it is refused */
    public function test_a_change_of_what_is_withheld_after_the_build_refuses_the_download(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $as = function () {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($this->owner, 'web')->withHeaders(['X-Company-Id' => $this->company->id, 'X-Locale' => 'fr']);
        };
        $id = $as()->postJson('/api/company/data-exports', ['password' => 'password'])->assertStatus(202)->json('export.id');
        $this->assertArrayHasKey('workforce_discipline:discipline', CompanyDataExport::findOrFail($id)->manifest['self_scopes']);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/$id/download")->assertOk();

        $subject = Employee::withoutGlobalScopes()->where('company_id', $this->company->id)->where('employee_number', 'MAT-EXP')->firstOrFail();
        $subject->forceFill(['user_id' => $this->owner->id])->save(); // the archive holds this file : it is now about the recipient
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/$id/download")->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');

        $subject->forceFill(['user_id' => null])->save();
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/$id/download")->assertOk();
    }
}
