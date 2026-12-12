<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermissionCatalog;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Workforce\Employees\Extract\EmployeeKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1c-4 (ADR-966.30) — the partial structures completed : departure data (key by key, never an actor's internal id), the
 * presence justifications (sensitive, closed by default, never the holder's own), the shared references the company
 * USES (never the catalogue), the full punches / day lines / shifts, the shipments, and an injective employee key.
 */
class DataExtractP1c4Test extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Employee $emile;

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
        [$this->company, $this->owner, $this->emile] = $this->seedCompany('Quatre', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: User, 2: Employee} */
    private function seedCompany(string $name, string $m): array
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $owner = User::factory()->create(['first_name' => "Olga $m", 'last_name' => 'Owner']);
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Salarié $m", 'employee_number' => "MAT-$m", 'status' => 'active', 'hire_date' => '2024-06-01',
            'metadata' => ['departure' => ['termination_date' => '2026-04-30', 'end_kind' => 'resignation', 'reason' => "Départ $m", 'notified_at' => '2026-03-01',
                'details' => ['notified_at' => '2026-03-01'], 'validations' => [['key' => 'letter_notified', 'done' => true]], 'status' => 'scheduled', 'scheduled_at' => '2026-03-02T09:00:00+00:00',
                'scheduled_by' => 987654, 'owner_successor_user_id' => 876543, 'unknown_key' => "SECRET-$m"],
                'departures_cancelled' => [['termination_date' => '2026-01-31', 'end_kind' => 'resignation', 'cancelled_at' => '2026-01-10', 'cancel_reason' => "Rétractation $m", 'cancelled_by' => 765432]]]]);
        $self = Employee::create(['company_id' => $c->id, 'user_id' => $owner->id, 'first_name' => 'Olga', 'last_name' => "Owner $m", 'employee_number' => "OWN-$m", 'status' => 'active', 'hire_date' => '2024-01-01']);
        foreach ([[$e, "JUST-$m", "presence/{$c->id}/1/justif-$m.pdf"], [$self, "SELF-$m", null]] as $i => [$who, $text, $path]) {
            if ($path) {
                Storage::disk('local')->put($path, "PIECE-$m");
            }
            DB::table('workforce_presence_incidents')->insert(['company_id' => $c->id, 'employee_id' => $who->id, 'local_date' => '2026-03-03', 'dedupe_key' => "d-$m-$i", 'type' => 'missing_clock_in',
                'status' => 'justified', 'detected_at' => now(), 'justification' => $text,
                'justification_document' => $path ? json_encode(['path' => $path, 'name' => "justif-$m.pdf", 'mime' => 'application/pdf', 'size' => 10]) : null] + $at);
        }
        $entry = DB::table('workforce_time_entries')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-02', 'clock_in' => '2026-03-02 08:00:00',
            'clock_out' => '2026-03-02 12:00:00', 'metadata' => json_encode(['presence_incident_id' => 1, 'reason' => "Oubli $m", 'recorded_by' => 555444])] + $at);
        DB::table('workforce_time_entry_breaks')->insert(['company_id' => $c->id, 'time_entry_id' => $entry, 'start_at' => '2026-03-02 10:00:00', 'end_at' => '2026-03-02 10:15:00'] + $at);
        DB::table('shipments')->insert(['company_id' => $c->id, 'created_by_user_id' => $owner->id, 'assigned_employee_id' => $e->id, 'reference' => "SHP-$m", 'status' => 'planned'] + $at);

        return [$c, $owner, $e];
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
        \Tests\Support\ExtractContract::assertConforms($out);

        return $out;
    }

    /** @return list<array<string, string>> rows keyed by the column KEY (headers translated in order) */
    private function rows(array $f, string $path, array $keys): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, ltrim($f[$path], "\xEF\xBB\xBF"));
        rewind($h);
        $head = fgetcsv($h, null, ';', '"', '');
        $this->assertSame(array_map(fn ($k) => __("companyExport.columns.$k"), array_slice($keys, 0, count($head))), array_slice($head, 0, count($keys)), "$path header");
        $out = [];
        while (($r = fgetcsv($h, null, ';', '"', '')) !== false) {
            $out[] = array_combine(array_slice($keys, 0, count($r)), array_slice($r, 0, count($keys)));
        }

        return $out;
    }

    private function column(array $f, string $path, string $key): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, ltrim($f[$path], "\xEF\xBB\xBF"));
        rewind($h);
        $i = array_search(__("companyExport.columns.$key"), fgetcsv($h, null, ';', '"', ''), true);
        $this->assertNotFalse($i, "$path has $key");
        $out = [];
        while (($r = fgetcsv($h, null, ';', '"', '')) !== false) {
            $out[] = $r[$i];
        }

        return $out;
    }

    public function test_departure_data_key_by_key_never_an_actor_id_nor_an_unclassified_key(): void
    {
        $f = $this->archive();
        $meta = array_values(array_filter(array_map(fn ($v) => json_decode($v, true), $this->column($f, 'workforce/employees.csv', 'metadata'))));
        $this->assertCount(1, $meta);
        $this->assertEquals(['termination_date' => '2026-04-30', 'end_kind' => 'resignation', 'reason' => 'Départ EXP', 'notified_at' => '2026-03-01', 'details' => ['notified_at' => '2026-03-01'],
            'status' => 'scheduled', 'scheduled_at' => '2026-03-02T09:00:00+00:00'], $meta[0]['departure'], 'content, not key order (MySQL JSON)');
        $this->assertEquals([['termination_date' => '2026-01-31', 'end_kind' => 'resignation', 'cancelled_at' => '2026-01-10', 'cancel_reason' => 'Rétractation EXP']], $meta[0]['departures_cancelled']);
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['987654', '876543', '765432', 'SECRET-EXP', 'letter_notified', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never : $never");
        }
        \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'unclassified_keys', 'workforce_employees.metadata', 'departure.unknown_key');
        // the stable technical key next to the visible number
        $this->assertSame([(string) $this->emile->id], array_values(array_intersect($this->column($f, 'workforce/employees.csv', 'employee_id'), [(string) $this->emile->id])));
    }

    public function test_presence_justifications_are_sensitive_closed_by_default_and_never_the_holders_own(): void
    {
        $f = $this->archive();
        $this->assertArrayNotHasKey('workforce/time/details/presence_justifications.csv', $f);
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['JUST-EXP', 'SELF-EXP', 'PIECE-EXP'] as $never) {
            $this->assertStringNotContainsString($never, $all, "closed : $never");
        }
        $this->assertSame('locked_by_policy', collect(json_decode($f['manifest.json'], true)['datasets'])->firstWhere('key', 'workforce:presence_justifications')['status'] ?? 'locked_by_policy');

        config(['data_extract.exposure' => ['workforce:presence_justifications' => ['decision' => 'owner, test']]]);
        $f = $this->archive();
        $rows = $this->rows($f, 'workforce/time/details/presence_justifications.csv', ['incident_id', 'employee', 'justification', 'document_name', 'document_mime', 'document_size', 'document_file', 'document_file_status']);
        $this->assertCount(1, $rows, 'the holder\'s own incident is never in his archive');
        $this->assertSame(['MAT-EXP', 'JUST-EXP', 'included'], [$rows[0]['employee'], $rows[0]['justification'], $rows[0]['document_file_status']]);
        $this->assertSame('PIECE-EXP', $f[$rows[0]['document_file']]);
        $this->assertStringNotContainsString('SELF-EXP', \Tests\Support\ArchiveText::of($f));
        $this->assertStringNotContainsString('TWIN', \Tests\Support\ArchiveText::of($f));
    }

    public function test_only_the_references_the_company_uses_never_the_catalogue(): void
    {
        $f = $this->archive();
        $this->assertSame(['FR'], $this->column($f, 'organisation/references/market.csv', 'key'));
        $this->assertSame(['pro'], $this->column($f, 'organisation/references/plans.csv', 'key'));
        $this->assertGreaterThan(1, DB::table('plans')->count(), 'the catalogue holds other plans, not exported');
        $this->assertStringNotContainsString('<svg', \Tests\Support\ArchiveText::of($f), 'no catalogue asset');
    }

    public function test_full_punches_breaks_and_shipments_without_an_internal_actor_id(): void
    {
        $f = $this->archive();
        $e = $this->rows($f, 'workforce/time/details/entries.csv', ['time_entry_id', 'employee', 'date', 'clock_in', 'clock_out', 'status', 'worked_minutes', 'break_minutes', 'source', 'metadata']);
        $this->assertCount(1, $e);
        $this->assertSame(['MAT-EXP', '2026-03-02'], [$e[0]['employee'], $e[0]['date']]);
        $this->assertEquals(['presence_incident_id' => 1, 'reason' => 'Oubli EXP'], json_decode($e[0]['metadata'], true), 'content, not key order (MySQL JSON)');
        $this->assertSame([$e[0]['time_entry_id']], $this->column($f, 'workforce/time/details/breaks.csv', 'time_entry_id'));
        $this->assertStringNotContainsString('555444', \Tests\Support\ArchiveText::of($f));
        $this->assertSame(['MAT-EXP'], $this->column($f, 'logistics/shipments.csv', 'assigned_employee'));
        $this->assertSame(['Olga EXP Owner'], $this->column($f, 'logistics/shipments.csv', 'created_by'));
    }

    public function test_the_employee_key_is_injective(): void
    {
        $this->assertSame(['MAT-1', '#12', '##12', '###12'], [EmployeeKey::of('MAT-1', 1), EmployeeKey::of(null, 12), EmployeeKey::of('#12', 7), EmployeeKey::of('##12', 8)]);
        $this->assertSame('#9', EmployeeKey::of('  ', 9));
        $hash = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Dièse', 'last_name' => 'Réel', 'employee_number' => '#'.($this->emile->id + 100), 'status' => 'active', 'hire_date' => '2025-01-01']);
        $keys = EmployeeKey::map($this->company->id);
        $this->assertSame('##'.($this->emile->id + 100), $keys[$hash->id]);
        $this->assertSame(count($keys), count(array_unique($keys->all())), 'one key per employee');
    }
}
