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
 * P1b-5a (ADR-966) — planning configuration and detail, and time beyond the yearly files : really in the archive, joinable
 * by id, people named ; never the QR secret of a location, the free-text justification or the document of a presence
 * incident (may reveal health : pending policy, counted in the manifest), an unclassified JSON key, nor a twin's row.
 */
class DataExtractPlanningTimeTest extends TestCase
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
        $this->company = $this->seedCompany('Planifiée', 'EXP');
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
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Paul', 'last_name' => "Plan $m", 'employee_number' => "E-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $e2 = Employee::create(['company_id' => $c->id, 'first_name' => 'Léa', 'last_name' => "Plan $m", 'employee_number' => "F-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $loc = DB::table('workforce_work_locations')->insertGetId(['company_id' => $c->id, 'name' => "Entrepôt $m", 'client_name' => "Client $m", 'qr_secret' => "QR-SECRET-$m"] + $at);
        $cat = DB::table('workforce_coverage_categories')->insertGetId(['company_id' => $c->id, 'code' => "quai-$m", 'name' => "Quai $m",
            'metadata' => json_encode(['provenance' => ['source' => 'company'], 'future_key' => "fk-$m"])] + $at);
        DB::table('workforce_coverage_requirements')->insert(['company_id' => $c->id, 'label' => "Besoin quai $m", 'coverage_category_id' => $cat, 'work_location_id' => $loc, 'headcount' => 3] + $at);
        $tpl = DB::table('workforce_schedule_templates')->insertGetId(['company_id' => $c->id, 'name' => "Matin $m", 'start_time' => '06:00', 'end_time' => '14:00', 'work_location_id' => $loc] + $at);
        $week = DB::table('workforce_week_templates')->insertGetId(['company_id' => $c->id, 'name' => "Semaine $m"] + $at);
        DB::table('workforce_week_template_lines')->insert(['company_id' => $c->id, 'week_template_id' => $week, 'day_index' => 1, 'schedule_template_id' => $tpl, 'employee_id' => $e->id] + $at);
        DB::table('workforce_activity_presets')->insert(['company_id' => $c->id, 'name' => "Chargement $m"] + $at);
        $shift = DB::table('workforce_shifts')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-10', 'start_at' => '2026-03-10 06:00:00',
            'end_at' => '2026-03-10 14:00:00', 'timezone' => 'Europe/Paris'] + $at);
        DB::table('workforce_scheduled_activities')->insert(['company_id' => $c->id, 'shift_id' => $shift, 'employee_id' => $e->id, 'label' => "Inventaire $m",
            'start_at' => '2026-03-10 06:00:00', 'end_at' => '2026-03-10 08:00:00'] + $at);
        DB::table('workforce_shift_swaps')->insert(['company_id' => $c->id, 'type' => 'swap', 'shift_id' => $shift, 'shift_version' => 1, 'requester_employee_id' => $e->id,
            'target_employee_id' => $e2->id, 'message' => "Échange $m", 'decided_by' => $hr->id] + $at);
        $period = DB::table('workforce_timesheet_periods')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'period_start' => '2026-03-09', 'period_end' => '2026-03-15',
            'total_worked_minutes' => 2100, 'approved_by' => $hr->id, 'approval_note' => "OK $m",
            'policy_snapshot' => json_encode(['company_id' => 987654, 'domain' => 'workforce', 'policies' => ['weekly_hours_max' => ['amount' => 48]]])] + $at);
        $policy = DB::table('workforce_time_policies')->insertGetId(['company_id' => $c->id, 'name' => "Forfait $m"] + $at);
        DB::table('workforce_time_policy_assignments')->insert(['company_id' => $c->id, 'scope' => 'company', 'policy_id' => $policy, 'effective_from' => '2026-01-01', 'reason' => "Accord $m"] + $at);
        DB::table('workforce_day_declarations')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-11', 'kind' => 'worked', 'note' => "Journée $m"] + $at);
        DB::table('workforce_time_regularizations')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'local_date' => '2026-03-10', 'kind' => 'add', 'minutes' => 30,
            'reason' => "Oubli badge $m", 'booked_on' => '2026-03-15', 'timesheet_period_id' => $period] + $at);
        DB::table('workforce_workload_reviews')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'review_date' => '2026-03-01', 'workload' => 'normal', 'rest_respected' => true,
            'balance_ok' => true, 'notes' => "Charge tenable $m", 'reviewer_id' => $hr->id] + $at);
        $inc = DB::table('workforce_presence_incidents')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'shift_id' => $shift, 'local_date' => '2026-03-10',
            'dedupe_key' => "dk-$m", 'type' => 'late', 'status' => 'justified', 'minutes' => 25, 'detected_at' => now(), 'justification_kind' => 'other',
            'justification' => "MALADIE-SECRET-$m", 'justification_document' => json_encode(['path' => "justif/SECRET-DOC-$m.pdf"]), 'decision_reason' => "Retard accepté $m"] + $at);
        DB::table('workforce_presence_incident_events')->insert(['company_id' => $c->id, 'incident_id' => $inc, 'event' => 'justified', 'actor_kind' => 'employee',
            'payload' => json_encode(['kind' => 'other', 'document' => true, 'secret_future' => "PAYLOAD-NEW-$m"]), 'created_at' => now()]);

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

    public function test_planning_and_time_details_are_really_exported(): void
    {
        $f = $this->archive();
        $loc = $this->rows($f['workforce/planning/work_locations.csv'])[0];
        $this->assertSame(['Entrepôt EXP', 'Client EXP'], [$loc['Libellé'], $loc['Client']]);
        $need = $this->rows($f['workforce/planning/coverage_requirements.csv'])[0];
        $cat = $this->rows($f['workforce/planning/coverage_categories.csv'])[0];
        $this->assertSame([$cat['Catégorie'], $loc['Lieu'], '3'], [$need['Catégorie'], $need['Lieu'], $need['Effectif']], 'files join by id');
        $this->assertSame('{"provenance":{"source":"company"}}', $cat['Métadonnées (JSON)']);
        $this->assertSame('Matin EXP', $this->rows($f['workforce/planning/shift_templates.csv'])[0]['Libellé']);
        $this->assertSame('E-EXP', $this->rows($f['workforce/planning/week_template_lines.csv'])[0]['Salarié (matricule)']);
        $this->assertSame('Inventaire EXP', $this->rows($f['workforce/planning/activities.csv'])[0]['Libellé']);
        $swap = $this->rows($f['workforce/planning/swaps.csv'])[0];
        $this->assertSame(['E-EXP', 'F-EXP', 'Rita EXP RH'], [$swap['Demandeur'], $swap['Cible'], $swap['Décidé par']]);

        $period = $this->rows($f['workforce/time/details/periods.csv'])[0];
        $this->assertSame(['2100', 'Rita EXP RH', 'OK EXP'], [$period['Travaillé (min)'], $period['Approuvé par'], $period["Note d'approbation"]]);
        $this->assertSame('{"domain":"workforce","policies":{"weekly_hours_max":{"amount":48}}}', $period['Règles appliquées (JSON)']);
        $this->assertSame('Accord EXP', $this->rows($f['workforce/time/details/policy_assignments.csv'])[0]['Motif']);
        $this->assertSame('Journée EXP', $this->rows($f['workforce/time/details/day_declarations.csv'])[0]['Note']);
        $this->assertSame('Oubli badge EXP', $this->rows($f['workforce/time/details/regularisations.csv'])[0]['Motif']);
        $this->assertSame('Charge tenable EXP', $this->rows($f['workforce/time/details/workload_reviews.csv'])[0]['Notes']);
        $incident = $this->rows($f['workforce/time/details/incidents.csv'])[0];
        $this->assertSame(['late', '25', 'other', 'Retard accepté EXP'], [$incident['Type'], $incident['Minutes'], $incident['Nature de la justification'], $incident['Motif de décision']]);
        $this->assertSame('{"kind":"other","document":true}', $this->rows($f['workforce/time/details/incident_events.csv'])[0]['Détail (JSON)']);

        $m = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'presence_justifications', '1 ');
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'workforce_coverage_categories.metadata', 'future_key');
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'workforce_presence_incident_events.payload', 'secret_future');
    }

    public function test_never_a_qr_secret_a_justification_an_unclassified_key_or_the_twin(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['QR-SECRET', 'MALADIE-SECRET', 'SECRET-DOC', 'PAYLOAD-NEW', 'fk-EXP', '987654', 'dk-EXP', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
