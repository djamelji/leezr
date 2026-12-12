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
 * ADR-873 (Workforce 6.0 phase 7) — expense reports through the inbox (human decision, perimeter, never one's own, 409,
 * payroll file), announcements with technical read receipts (never « certified »), escalation once per stage,
 * HR reporting from real data reserved to the « see all » authority, tenant isolation.
 */
class Adr873ExtensionsTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;
    use \Tests\Support\EnsuresDefaultMarket;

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

    public function test_expense_reports_are_decided_by_a_person_through_the_inbox(): void
    {
        $this->as($this->leaU)->postJson('/api/workforce/me/expenses', ['spent_on' => '2026-10-01', 'category' => 'meal', 'amount' => 12, 'description' => 'x'])->assertStatus(422); // future
        $this->as($this->leaU)->postJson('/api/workforce/me/expenses', ['spent_on' => '2026-09-25', 'category' => 'meal', 'amount' => -3, 'description' => 'x'])->assertStatus(422);
        $x = $this->as($this->leaU)->postJson('/api/workforce/me/expenses', ['spent_on' => '2026-09-25', 'category' => 'meal', 'amount' => 18.4, 'description' => 'Repas client'])->assertCreated()->json('expense');
        $this->assertSame([18.4, 'submitted'], [$x['amount'], $x['status']]);

        $this->as($this->leaU)->postJson("/api/workforce/expenses/{$x['id']}/decide", ['approve' => true, 'expected_version' => 0])->assertForbidden();
        $item = collect($this->as($this->owner)->getJson('/api/workforce/requests')->json('items'))->firstWhere('type', 'expense');
        $this->assertSame($x['id'], $item['id']);
        // ADR-887 — the reject action names the field that carries its reason
        $this->assertSame(['reason', false], [$item['actions'][1]['reason_field'], $item['actions'][1]['reason_required']]);
        $this->as($this->owner)->postJson('/api'.$item['actions'][0]['url'], $item['actions'][0]['body'] + ['expected_version' => $item['version']])->assertOk()->assertJsonPath('expense.status', 'approved');
        $this->as($this->owner)->postJson('/api'.$item['actions'][0]['url'], $item['actions'][0]['body'] + ['expected_version' => $item['version']])->assertStatus(409);
        $this->assertSame(1, \App\Core\Live\DomainEvent::where('type', 'expense.approved')->count());

        // payroll variables carry the approved expense (Leezr master)
        $conn = $this->as($this->owner)->postJson('/api/integrations/connections', ['provider_key' => 'generic_payroll', 'label' => 'Paie'])->json('connection.id');
        \App\Modules\Integrations\Models\IntegrationExternalId::create(['company_id' => $this->c->id, 'integration_connection_id' => $conn, 'resource_type' => 'employee', 'resource_id' => $this->lea->id, 'external_id' => 'L-1']);
        $csv = $this->as($this->owner)->post("/api/integrations/connections/{$conn}/payroll-export", ['period' => '2026-09'])->getContent();
        $this->assertStringContainsString('L-1;2026-09;0,00;0,00;0;;18,40', $csv); // ADR-898 : the template's decimal separator, as the hours

        // another company never reaches it
        $b = $this->company('b');
        $intruder = User::factory()->create();
        $b->memberships()->create(['user_id' => $intruder->id, 'role' => 'owner']);
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $b->id])->postJson("/api/workforce/expenses/{$x['id']}/decide", ['approve' => false, 'expected_version' => 1])->assertNotFound();
    }

    public function test_announcements_give_technical_receipts_never_certified(): void
    {
        $this->as($this->leaU)->postJson('/api/workforce/announcements', ['title' => 'x', 'body' => 'y', 'audience' => 'all'])->assertForbidden();
        $a = $this->as($this->owner)->postJson('/api/workforce/announcements', ['title' => 'Inventaire', 'body' => 'Samedi 8 h', 'audience' => 'all', 'ack_required' => true])->assertCreated()->json('announcement');
        $mine = $this->as($this->leaU)->getJson('/api/workforce/me/announcements')->assertOk()->json('announcements');
        $this->assertSame('Inventaire', $mine[0]['title']);
        $this->assertSame('technical', $this->as($this->leaU)->postJson("/api/workforce/me/announcements/{$a['id']}/ack")->assertOk()->json('receipt.kind'));
        $this->as($this->leaU)->postJson("/api/workforce/me/announcements/{$a['id']}/ack")->assertOk(); // idempotent
        $row = collect($this->as($this->owner)->getJson('/api/workforce/announcements')->json('announcements'))->firstWhere('id', $a['id']);
        $this->assertSame([1, 1], [$row['acknowledged'], $row['targeted']]);
        $this->assertSame(1, \App\Core\Notifications\NotificationEvent::where('recipient_id', $this->leaU->id)->where('topic_key', 'workforce.announcement')->count());
        $json = json_encode([$mine, $row]);
        $this->assertStringNotContainsStringIgnoringCase('certif', $json);
    }

    public function test_escalation_happens_once_per_stage(): void
    {
        Expense::create(['company_id' => $this->c->id, 'employee_id' => $this->lea->id, 'spent_on' => '2026-09-20', 'category' => 'meal', 'amount_cents' => 1000, 'currency' => 'EUR', 'description' => 'x', 'status' => 'submitted', 'lock_version' => 0]);
        Carbon::setTestNow('2026-09-30 12:00:00');
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->assertSame(['reminded'], \Illuminate\Support\Facades\DB::table('workforce_request_escalations')->pluck('stage')->all());
        $this->assertSame(1, \App\Core\Notifications\NotificationEvent::where('recipient_id', $this->owner->id)->where('topic_key', 'workforce.request_reminded')->count());
        Carbon::setTestNow('2026-10-03 12:00:00');
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->assertSame(['escalated', 'reminded'], \Illuminate\Support\Facades\DB::table('workforce_request_escalations')->orderBy('stage')->pluck('stage')->all());
        $this->assertSame(0, \App\Core\Notifications\NotificationEvent::where('recipient_id', $this->leaU->id)->where('topic_key', 'like', 'workforce.request_%')->count(), 'never notifies the requester');
    }

    // Cadrage F P0 — a company whose module of the request is inactive is neither reminded nor escalated (nothing deleted) ;
    // filtered in the query, so its pending requests never fill the 200-row window of the active companies
    public function test_escalation_skips_a_company_whose_module_is_inactive(): void
    {
        Expense::create(['company_id' => $this->c->id, 'employee_id' => $this->lea->id, 'spent_on' => '2026-09-20', 'category' => 'meal', 'amount_cents' => 1000, 'currency' => 'EUR', 'description' => 'x', 'status' => 'submitted', 'lock_version' => 0]);
        Carbon::setTestNow('2026-09-30 12:00:00');
        $reasons = \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->c->id)->where('module_key', 'workforce')->get();
        \App\Core\Modules\CompanyModuleActivationReason::whereIn('id', $reasons->pluck('id'))->delete();
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('workforce_request_escalations')->count(), 'inactive module : no reminder');
        $this->assertSame(1, Expense::where('status', 'submitted')->count(), 'nothing deleted');

        $reasons->each(fn ($r) => \App\Core\Modules\CompanyModuleActivationReason::create($r->only(['company_id', 'module_key', 'reason', 'source_module_key'])));
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('workforce_request_escalations')->count(), 'ADR-965.1 : the delay restarts from the resumption, no backlog replayed');
        Carbon::setTestNow('2026-10-03 13:00:00'); // > reminder delay after the resumption
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->artisan('workforce:escalate-requests')->assertSuccessful();
        $this->assertSame(['reminded'], \Illuminate\Support\Facades\DB::table('workforce_request_escalations')->pluck('stage')->all(), 'then the normal cycle, once');
    }

    public function test_reporting_is_real_and_collective_only(): void
    {
        $tp = \App\Core\Workforce\TimesheetPeriod::create(['company_id' => $this->c->id, 'employee_id' => $this->lea->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-07', 'status' => 'approved', 'total_worked_minutes' => 600]);
        // ADR-898 — reporting reads the canonical DAY lines of the timesheet (a generated timesheet always has them)
        \App\Core\Workforce\TimesheetLine::create(['company_id' => $this->c->id, 'timesheet_period_id' => $tp->id, 'employee_id' => $this->lea->id, 'date' => '2026-09-02', 'worked_minutes' => 600,
            'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'planned_minutes' => 420, 'leave_minutes' => 0, 'is_leave_day' => false, 'is_rest_day' => false, 'anomalies' => [], 'source_snapshot' => []]);
        $r = $this->as($this->owner)->getJson('/api/workforce/reporting')->assertOk()->json();
        $this->assertSame(1, $r['headcount']['active']);
        $this->assertSame(1, $r['hires']['2026-03']);
        $this->assertEquals(10, $r['worked_hours']['2026-09']);
        $csv = $this->as($this->owner)->get('/api/workforce/reporting?format=csv')->assertOk()->getContent();
        $this->assertStringStartsWith('indicateur;', $csv);
        $viewer = $this->member($this->c, ['workforce.view']);
        $this->as($viewer)->getJson('/api/workforce/reporting')->assertForbidden();
    }
}
