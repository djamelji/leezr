<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-898 (Lot 7) — expense receipts through the antivirus pipeline (unavailable without an engine, clean only, refused
 * otherwise, perimeter), announcements targeted at a department / position of the company only, HR reporting from the
 * canonical day lines (split across months, overtime, late arrivals, days present).
 */
class Adr898Lot7Test extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;
    private User $owner;
    private User $leaU;
    private Employee $lea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->seed(\Database\Seeders\NotificationTopicSeeder::class);
        Notification::fake();
        Carbon::setTestNow('2026-09-28 10:00:00');
        $this->c = $this->company('a');
        $this->owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->leaU = $this->member($this->c, []);
        $this->actingAs($this->owner);
        $this->lea = $this->employee($this->c, 'Léa', $this->leaU);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $tag): Company
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'ext-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function member(Company $c, array $perms): User
    {
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function employee(Company $c, string $name, ?User $u): Employee
    {
        $e = Employee::create(['company_id' => $c->id, 'user_id' => $u?->id, 'first_name' => $name, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-03-01']);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-03-01', weeklyHours: 35.0));

        return $e;
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id]);
    }


    private function expense(): array
    {
        return $this->as($this->leaU)->postJson('/api/workforce/me/expenses', ['spent_on' => '2026-09-25', 'category' => 'meal', 'amount' => 18.4, 'description' => 'Repas'])->assertCreated()->json('expense');
    }

    public function test_receipts_are_unavailable_without_an_antivirus_engine(): void
    {
        config(['documents.scanner.driver' => 'none']);
        $x = $this->expense();
        $this->assertFalse($x['receipts_available']);
        $this->as($this->leaU)->post("/api/workforce/me/expenses/{$x['id']}/receipt", ['file' => \Illuminate\Http\UploadedFile::fake()->create('t.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', __('expenses.receipt_unavailable'));
        $this->assertNull(\App\Core\Workforce\Expense::find($x['id'])->receipt_path);
    }

    public function test_a_clean_receipt_is_kept_an_infected_one_refused_and_the_perimeter_holds(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        $x = $this->expense();
        $this->assertTrue($x['receipts_available']);

        // the simulated engine flags the EICAR test string : refused, deleted, nothing kept
        $eicar = \Illuminate\Http\UploadedFile::fake()->createWithContent('virus.pdf', 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*');
        $this->as($this->leaU)->post("/api/workforce/me/expenses/{$x['id']}/receipt", ['file' => $eicar], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame('refused', \App\Core\Workforce\Expense::find($x['id'])->receipt_status);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('quarantine')->allFiles());

        $ok = \Illuminate\Http\UploadedFile::fake()->create('ticket.pdf', 40, 'application/pdf');
        $this->as($this->leaU)->post("/api/workforce/me/expenses/{$x['id']}/receipt", ['file' => $ok], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('receipt.status', 'clean');
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('quarantine')->allFiles());
        $this->as($this->leaU)->get("/api/workforce/me/expenses/{$x['id']}/receipt")->assertOk();

        // the approver sees « receipt attached » and opens it ; a colleague without the right can not
        $item = collect($this->as($this->owner)->getJson('/api/workforce/requests')->json('items'))->firstWhere('type', 'expense');
        $this->assertTrue($item['summary']['receipt']);
        $this->as($this->owner)->get('/api'.$item['attachment'])->assertOk();
        $other = $this->member($this->c, []);
        $this->employee($this->c, 'Paul', $other);
        $this->as($other)->get("/api/workforce/expenses/{$x['id']}/receipt")->assertForbidden();
        $this->as($other)->get("/api/workforce/me/expenses/{$x['id']}/receipt")->assertNotFound();
        // a decided expense no longer accepts a receipt
        $this->as($this->owner)->postJson("/api/workforce/expenses/{$x['id']}/decide", ['approve' => true, 'expected_version' => $item['version']])->assertOk();
        $this->as($this->leaU)->post("/api/workforce/me/expenses/{$x['id']}/receipt", ['file' => \Illuminate\Http\UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        // only accepted formats
        $y = $this->expense();
        $this->as($this->leaU)->post("/api/workforce/me/expenses/{$y['id']}/receipt", ['file' => \Illuminate\Http\UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_announcements_target_a_department_or_position_of_the_company_only(): void
    {
        $dept = \App\Core\Workforce\Department::create(['company_id' => $this->c->id, 'name' => 'Quai']);
        $this->lea->update(['department_id' => $dept->id]);
        $paul = $this->employee($this->c, 'Paul', $this->member($this->c, []));
        $foreign = \App\Core\Workforce\Department::create(['company_id' => $this->company('b')->id, 'name' => 'Ailleurs']);

        $body = ['title' => 'Inventaire', 'body' => 'Samedi', 'audience' => 'department'];
        $this->as($this->owner)->postJson('/api/workforce/announcements', $body)->assertStatus(422);                                      // target required
        $this->as($this->owner)->postJson('/api/workforce/announcements', $body + ['audience_id' => $foreign->id])->assertStatus(422);   // other company
        $id = $this->as($this->owner)->postJson('/api/workforce/announcements', $body + ['audience_id' => $dept->id])->assertCreated()->json('announcement.id');
        $row = collect($this->as($this->owner)->getJson('/api/workforce/announcements')->json('announcements'))->firstWhere('id', $id);
        $this->assertSame(1, $row['targeted']);   // Léa only, not Paul
        $this->assertNotNull($paul);
    }

    public function test_reporting_reads_day_lines_split_across_months_with_overtime_and_late_arrivals(): void
    {
        $p = \App\Core\Workforce\TimesheetPeriod::create(['company_id' => $this->c->id, 'employee_id' => $this->lea->id, 'period_start' => '2026-08-31', 'period_end' => '2026-09-06', 'status' => \App\Core\Workforce\TimesheetPeriod::STATUS_APPROVED, 'total_worked_minutes' => 960]);
        $line = fn ($date, $worked, $ot, $anoms = []) => \App\Core\Workforce\TimesheetLine::create(['company_id' => $this->c->id, 'timesheet_period_id' => $p->id, 'employee_id' => $this->lea->id, 'date' => $date,
            'worked_minutes' => $worked, 'break_minutes' => 0, 'daily_overtime_minutes' => $ot, 'planned_minutes' => 420, 'leave_minutes' => 0, 'is_leave_day' => false, 'is_rest_day' => false, 'anomalies' => $anoms, 'source_snapshot' => []]);
        $line('2026-08-31', 480, 60, [['type' => 'late_arrival', 'severity' => 'info', 'details' => ['delay_minutes' => 20]]]);
        $line('2026-09-01', 480, 0);
        $r = $this->as($this->owner)->getJson('/api/workforce/reporting?months=3')->assertOk()->json();
        $this->assertSame(8.0, (float) $r['worked_hours']['2026-08']);   // the week is split on its real days
        $this->assertSame(8.0, (float) $r['worked_hours']['2026-09']);
        $this->assertSame(1.0, (float) $r['overtime_hours']['2026-08']);
        $this->assertSame(0, $r['late_arrivals']['2026-08'], 'ADR-962.77 — the timesheet snapshot is no longer a second « late » count');
        $this->assertSame(1, $r['presence_days']['2026-09']);
        $this->assertStringContainsString('heures_supplementaires_identifiees', $this->as($this->owner)->get('/api/workforce/reporting?format=csv&months=3')->getContent());

        // ADR-962.77 — ONE late line, from the incidents, with its detail ; a forgotten punch / a vanished fact is no late arrival
        $inc = fn (string $key, string $status, ?string $q, int $min, bool $active = true) => \Illuminate\Support\Facades\DB::table('workforce_presence_incidents')->insert([
            'company_id' => $this->c->id, 'employee_id' => $this->lea->id, 'local_date' => '2026-08-31', 'dedupe_key' => $key, 'type' => 'late_arrival',
            'status' => $status, 'qualification' => $q, 'minutes' => $min, 'fact_active' => $active, 'detected_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $inc('a', 'confirmed', 'justified', 20);
        $inc('b', 'confirmed', 'unjustified', 10);
        $inc('c', 'detected', null, 5);
        $inc('d', 'regularised', 'forgotten_punch', 40);
        $inc('e', 'dismissed', null, 30, false);
        $r = $this->as($this->owner)->getJson('/api/workforce/reporting?months=3')->assertOk()->json();
        $this->assertSame(3, $r['late_arrivals']['2026-08']);
        $this->assertSame([1, 1, 1, 0, 35], array_map(fn ($k) => $r['late_detail'][$k]['2026-08'], ['justified', 'unjustified', 'pending', 'no_follow_up', 'minutes']));
        $this->assertArrayNotHasKey('late_arrivals', $r['presence_incidents']);
        foreach ($r['period']['months'] as $m) { // invariant : mutually exclusive categories, the total is their sum
            $this->assertSame($r['late_arrivals'][$m], array_sum(array_map(fn ($k) => $r['late_detail'][$k][$m], ['justified', 'unjustified', 'pending', 'no_follow_up'])));
        }
        $csv = $this->as($this->owner)->get('/api/workforce/reporting?format=csv&months=3')->getContent();
        $this->assertStringContainsString('retards_non_justifies', $csv);
        $this->assertStringNotContainsString('retards_constates', $csv);
        $rows = collect(explode("\n", trim($csv)))->map(fn ($l) => str_getcsv($l, str_contains($l, ';') ? ';' : ','))->keyBy(0);
        foreach (array_keys($rows['indicateur'] ?? []) as $c) { // the CSV keeps the same invariant
            if ($c === 0) { continue; }
            $this->assertEquals((int) $rows['retards'][$c], array_sum(array_map(fn ($k) => (int) $rows[$k][$c], ['retards_justifies', 'retards_non_justifies', 'retards_en_attente', 'retards_sans_suite'])));
        }
    }
}
