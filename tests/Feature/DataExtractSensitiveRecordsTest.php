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
 * P1b-7d (ADR-966.14) — the absence file (health), the withholding-tax profiles and the punch positions : SENSITIVE,
 * closed by default ; once opened, really exported for a holder having the application's right on the whole company ;
 * the export of coordinates is logged like their consultation.
 */
class DataExtractSensitiveRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN = ['core.documents:documents' => ['decision' => 'historical'], 'workforce_leave:absence_files' => ['decision' => 'owner, test'],
        'workforce_payroll:tax_profiles' => ['decision' => 'owner, test'], 'workforce:time_positions' => ['decision' => 'owner, test']];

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
        [$this->company, $this->owner] = $this->seedCompany('Sensible', 'EXP');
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
        $type = DB::table('workforce_leave_types')->insertGetId(['company_id' => $c->id, 'code' => "AM-$m", 'name' => "Maladie $m", 'category' => 'sickness', 'accrual_mode' => 'none',
            'counting_unit' => 'calendar_days', 'enabled' => true] + $at);
        $leave = DB::table('workforce_leave_requests')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type, 'date_from' => '2026-02-02',
            'date_to' => '2026-02-06', 'days_count_hundredths' => 500, 'status' => 'approved', 'reason' => "Grippe $m",
            'stoppage' => json_encode(['return_date' => '2026-02-07', 'circumstances' => "Circonstances $m", 'formalities' => ['salary_certificate' => ['status' => 'done', 'done_on' => '2026-02-03', 'reference' => "ATT-$m"]], 'diagnosis' => "DIAG-$m"]),
            'metadata' => json_encode(['absence_state' => 'justified', 'justification' => 'required'])] + $at);
        Storage::disk('local')->put("absences/{$c->id}/{$leave}/arret-$m.pdf", "ARRET-$m");
        DB::table('workforce_absence_documents')->insert(['company_id' => $c->id, 'leave_request_id' => $leave, 'employee_id' => $e->id, 'kind' => 'sick_note',
            'path' => "absences/{$c->id}/{$leave}/arret-$m.pdf", 'name' => "arret-$m.pdf", 'mime' => 'application/pdf', 'size' => 9, 'review_status' => 'accepted',
            'uploaded_by' => $owner->id, 'comment' => "Commentaire $m"] + $at);
        DB::table('workforce_absence_events')->insert(['company_id' => $c->id, 'leave_request_id' => $leave, 'event' => 'stoppage_updated', 'actor_id' => $owner->id, 'actor_kind' => 'hr',
            'payload' => json_encode(['keys' => ['return_date']]), 'visible_to_employee' => false, 'created_at' => now()]);
        DB::table('workforce_employee_tax_profiles')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'tax_rate_bps' => 1234, 'tax_rate_source' => 'dgfip',
            'effective_from' => '2026-01-01', 'metadata' => json_encode(['dgfip_ref' => "DGFIP-$m"])] + $at);
        $entry = DB::table('workforce_time_entries')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-02', 'clock_in' => '2026-03-02 08:00:00'] + $at);
        DB::table('workforce_time_entry_positions')->insert(['company_id' => $c->id, 'time_entry_id' => $entry, 'event' => 'clock_in', 'latitude' => 48.8566123, 'longitude' => 2.3522456,
            'accuracy_m' => 12, 'zone_status' => 'in_zone', 'received_at' => now(), 'purge_after' => '2026-06-02'] + $at);

        return [$c, $owner];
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

    public function test_closed_by_default(): void
    {
        $f = $this->archive();
        foreach (['workforce/leave/absence_details.csv', 'workforce/leave/absence_documents.csv', 'workforce/payroll/tax_profiles.csv', 'workforce/time/positions.csv'] as $never) {
            $this->assertArrayNotHasKey($never, $f);
        }
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['Grippe EXP', 'Circonstances EXP', 'ARRET-EXP', 'Commentaire EXP', '1234', '48.856', '2.352'] as $never) {
            $this->assertStringNotContainsString($never, $all, "locked : $never");
        }
        $this->assertFalse(\App\Core\Audit\CompanyAuditLog::where('action', 'workforce.time_position.exported')->exists(), 'nothing exported, nothing logged');
    }

    public function test_opened_really_exported_and_the_coordinates_export_logged(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive();
        $d = $this->rows($f['workforce/leave/absence_details.csv'])[0];
        $this->assertSame(['MAT-EXP', 'Grippe EXP'], [$d['Salarié (matricule)'], $d[__('companyExport.columns.reason')]]);
        $this->assertEquals(['return_date' => '2026-02-07', 'circumstances' => 'Circonstances EXP', 'formalities' => ['salary_certificate' => ['status' => 'done', 'done_on' => '2026-02-03', 'reference' => 'ATT-EXP']]],
            json_decode($d['Arrêt de travail (JSON)'], true), 'content, not key order (MySQL JSON)');
        $doc = $this->rows($f['workforce/leave/absence_documents.csv'])[0];
        $this->assertSame(['accepted', 'Commentaire EXP', 'included'], [$doc["État de l'examen"], $doc['Commentaire'], $doc['État du fichier']]);
        $this->assertSame('ARRET-EXP', $f[$doc[__('companyExport.columns.file')]]);
        $this->assertSame('no', $this->rows($f['workforce/leave/absence_events.csv'])[0]['Visible du salarié']);
        $this->assertSame(['1234', 'dgfip'], array_values(array_intersect_key($this->rows($f['workforce/payroll/tax_profiles.csv'])[0], array_flip(['Taux PAS (points de base)', 'Source du taux']))));
        $pos = $this->rows($f['workforce/time/positions.csv'])[0];
        $this->assertSame(['MAT-EXP', 'in_zone', '12'], [$pos['Salarié (matricule)'], $pos['Verdict de zone'], $pos['Précision (m)']]);
        $this->assertStringStartsWith('48.856', $pos[__('companyExport.columns.latitude')]);

        $m = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'leave_requests.stoppage', 'diagnosis');
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'tax_profiles.metadata', 'dgfip_ref');
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['DIAG-', 'DGFIP-', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
        $log = \App\Core\Audit\CompanyAuditLog::where('action', 'workforce.time_position.exported')->firstOrFail();
        $this->assertSame([$this->company->id, 1, $this->owner->id], [(int) $log->company_id, $log->metadata['positions'], $log->metadata['recipient_user_id']]);
    }

    public function test_each_right_and_its_perimeter_as_in_the_application(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        // leave manager of a team only : no absence file of the company
        $f = $this->archive($this->member('team', ['workforce.leave_manage', 'workforce.time_geo_view']));
        $this->assertArrayNotHasKey('workforce/leave/absence_documents.csv', $f);
        $this->assertArrayNotHasKey('workforce/time/positions.csv', $f, 'geo right without the company-wide time perimeter');
        // company-wide leave HR, no pay right, no geo right
        $f = $this->archive($this->member('hr', ['workforce.leave_manage', 'workforce.leave_view_all']));
        $this->assertArrayHasKey('workforce/leave/absence_documents.csv', $f);
        $this->assertArrayNotHasKey('workforce/payroll/tax_profiles.csv', $f);
        $this->assertArrayNotHasKey('workforce/time/positions.csv', $f);
        // company-wide time with the geo right
        $f = $this->archive($this->member('geo', ['workforce.time_geo_view', 'workforce.time_manage']));
        $this->assertArrayHasKey('workforce/time/positions.csv', $f);
        $this->assertArrayNotHasKey('workforce/leave/absence_details.csv', $f);
    }

    /** P1b-7e (ADR-966.15) — individual messaging never enters the company archive, whatever the policy opened */
    public function test_individual_notifications_never_in_the_company_archive(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        DB::table('notification_events')->insert(['event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'recipient_type' => 'user', 'recipient_id' => $this->owner->id,
            'company_id' => $this->company->id, 'topic_key' => 'workforce.leave', 'title' => 'NOTIF-TITLE-EXP', 'body' => 'NOTIF-BODY-EXP', 'created_at' => now()]);
        $all = \Tests\Support\ArchiveText::of($this->archive());
        $this->assertStringNotContainsString('NOTIF-', $all);
    }
}
