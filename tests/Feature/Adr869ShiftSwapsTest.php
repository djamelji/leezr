<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Live\DomainEvent;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftSwap;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-869 (Workforce 6.0 phase 3) — employee shift give-away / exchange: propose → colleague answers → manager
 * decides → applied through the replacement engine; stale shifts never applied; perimeter; tenancy; live events.
 */
class Adr869ShiftSwapsTest extends TestCase
{
    use \Tests\Support\SeedsMarketWorkforceRules;

    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;
    private User $owner;
    private User $luisU;
    private User $anaU;
    private Employee $luis;
    private Employee $ana;
    private Employee $omar;
    private Shift $luisShift;
    private Shift $anaShift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        $this->seedMarketWorkforceRules(); // C2.2.1 — a configured Market (values to review) : no critical unknown at publication
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->seed(\Database\Seeders\NotificationTopicSeeder::class);
        Notification::fake();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->c = $this->company('a');
        $this->owner = $this->member($this->c, 'owner');
        $this->luisU = $this->member($this->c, 'user', []);
        $this->anaU = $this->member($this->c, 'user', []);
        $this->actingAs($this->owner);
        $this->luis = $this->employee('Luis', $this->luisU);
        $this->ana = $this->employee('Ana', $this->anaU);
        $this->omar = $this->employee('Omar', null);
        $this->luisShift = $this->published($this->luis, '2026-06-18', '14:00', '22:00');
        $this->anaShift = $this->published($this->ana, '2026-06-16', '06:00', '14:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $tag): Company
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'sw-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']); // C2.2.1 : a configured Market
        $this->activateCompanyModules($c);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function member(Company $c, string $base, ?array $perms = null): User
    {
        $roleId = null;
        if ($base !== 'owner') {
            $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
            $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms ?? [])->pluck('id')->all());
            $roleId = $role->id;
        }
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => $base, 'company_role_id' => $roleId]);

        return $u;
    }

    private function employee(string $name, ?User $u): Employee
    {
        $e = Employee::create(['company_id' => $this->c->id, 'user_id' => $u?->id, 'first_name' => $name, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $contract = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0);
        app(ActivateContractUseCase::class)->execute($contract);

        return $e;
    }

    private function published(Employee $e, string $day, string $from, string $to): Shift
    {
        $s = app(CreateShiftUseCase::class)->execute(companyId: $this->c->id, employeeId: $e->id, date: $day, startAt: "$day $from:00", endAt: "$day $to:00", timezone: 'Europe/Paris');
        app(PublishShiftsUseCase::class)->execute($this->c->id, [$s->id]);

        return $s->fresh();
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id]);
    }

    public function test_a_give_away_goes_from_proposal_to_applied_through_the_replacement_engine(): void
    {
        $cands = collect($this->as($this->luisU)->getJson("/api/workforce/me/shifts/{$this->luisShift->id}/swap-candidates")->assertOk()->json('candidates'))->pluck('id')->all();
        $this->assertContains($this->ana->id, $cands);
        $this->assertContains($this->omar->id, $cands);

        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id, 'message' => 'Rendez-vous médical'])->assertCreated()->json('swap');
        $this->assertSame('proposed', $swap['status']);
        $this->assertSame('requester', $swap['role']);

        $swap = $this->as($this->anaU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version']])->assertOk()->json('swap');
        $this->assertSame('accepted', $swap['status']);

        $pending = $this->as($this->owner)->getJson('/api/workforce/planning/shift-swaps')->assertOk()->json('swaps');
        $this->assertSame([$swap['id']], array_column($pending, 'id'));

        $swap = $this->as($this->owner)->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => $swap['version']])->assertOk()->json('swap');
        $this->assertSame('applied', $swap['status']);

        $replacement = Shift::withoutGlobalScopes()->where('replaces_shift_id', $this->luisShift->id)->first();
        $this->assertNotNull($replacement, 'replacement created by the existing engine');
        $this->assertSame($this->ana->id, $replacement->employee_id);
        $this->assertSame('published', $replacement->status);
        $this->assertSame($this->luis->id, $this->luisShift->fresh()->employee_id, 'the original published shift is never edited');
        $luisDays = array_column($this->as($this->luisU)->getJson('/api/workforce/me/shifts')->assertOk()->json('shifts'), 'id');
        $this->assertNotContains($this->luisShift->id, $luisDays, 'a given-away shift leaves the giver\'s own planning');
        $this->assertContains($replacement->id, array_column($this->as($this->anaU)->getJson('/api/workforce/me/shifts')->json('shifts'), 'id'));

        $topics = fn (User $u) => \App\Core\Notifications\NotificationEvent::where('recipient_id', $u->id)->where('topic_key', 'like', 'workforce.shift_swap%')->pluck('topic_key')->all();
        $this->assertSame(['workforce.shift_swap_request', 'workforce.shift_swap_decided'], $topics($this->anaU), 'the colleague: the request, then the outcome');
        $this->assertSame(['workforce.shift_swap_decided'], $topics($this->luisU));
        $this->assertSame(['workforce.shift_swap_to_approve'], $topics($this->owner), 'the manager is asked once, after the colleague agreed');

        $types = DomainEvent::where('company_id', $this->c->id)->where('type', 'like', 'shift_swap.%')->orderBy('seq')->pluck('type')->all();
        $this->assertSame(['shift_swap.proposed', 'shift_swap.accepted', 'shift_swap.applied'], $types);
        $aud = DomainEvent::where('type', 'shift_swap.proposed')->first()->audience['users'];
        $this->assertContains($this->luisU->id, $aud);
        $this->assertContains($this->anaU->id, $aud);
    }

    public function test_an_exchange_creates_two_crossed_replacements(): void
    {
        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'swap', 'target_employee_id' => $this->ana->id, 'target_shift_id' => $this->anaShift->id])->assertCreated()->json('swap');
        $swap = $this->as($this->anaU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version']])->json('swap');
        $this->as($this->owner)->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => $swap['version']])->assertOk()->assertJsonPath('swap.status', 'applied');
        $this->assertSame($this->ana->id, Shift::withoutGlobalScopes()->where('replaces_shift_id', $this->luisShift->id)->value('employee_id'));
        $this->assertSame($this->luis->id, Shift::withoutGlobalScopes()->where('replaces_shift_id', $this->anaShift->id)->value('employee_id'));
    }

    public function test_a_shift_changed_meanwhile_is_never_applied(): void
    {
        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id])->json('swap');
        $swap = $this->as($this->anaU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version']])->json('swap');
        $this->luisShift->fresh()->forceFill(['notes' => 'changed by a manager'])->save(); // version moves on
        $this->as($this->owner)->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => $swap['version']])
            ->assertOk()->assertJsonPath('swap.status', 'needs_review');
        $this->assertFalse(Shift::withoutGlobalScopes()->where('replaces_shift_id', $this->luisShift->id)->exists());
    }

    public function test_rules_and_rights(): void
    {
        // only own future published shifts
        $this->as($this->anaU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->omar->id])->assertStatus(422);
        // the colleague must be free (Ana works the same window? no — make Omar busy)
        $this->published($this->omar, '2026-06-18', '15:00', '20:00');
        $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->omar->id])->assertStatus(422);
        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id])->assertCreated()->json('swap');
        // one open request per shift
        $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id])->assertStatus(422);
        // only the colleague answers; stale version → 409
        $this->as($this->luisU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version']])->assertStatus(422);
        $this->as($this->anaU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version'] + 3])->assertStatus(409);
        // a manager cannot decide before the colleague accepted; a non-planner cannot decide at all
        $this->as($this->owner)->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => $swap['version']])->assertStatus(422);
        $this->as($this->anaU)->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => $swap['version']])->assertForbidden();
        // the requester can cancel
        $this->as($this->luisU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/cancel", ['expected_version' => $swap['version']])->assertOk()->assertJsonPath('swap.status', 'cancelled');
    }

    public function test_another_company_cannot_reach_a_swap(): void
    {
        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id])->json('swap');
        $b = $this->company('b');
        $intruder = $this->member($b, 'owner');
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $b->id])->postJson("/api/workforce/planning/shift-swaps/{$swap['id']}/decide", ['approve' => true, 'expected_version' => 0])->assertNotFound();
        $this->assertSame([], $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $b->id])->getJson('/api/workforce/planning/shift-swaps')->json('swaps'));
    }

    public function test_the_requests_inbox_shows_what_each_person_may_decide(): void
    {
        $swap = $this->as($this->luisU)->postJson('/api/workforce/me/shift-swaps', ['shift_id' => $this->luisShift->id, 'type' => 'give', 'target_employee_id' => $this->ana->id])->json('swap');
        $this->assertSame([], $this->as($this->owner)->getJson('/api/workforce/requests')->assertOk()->json('items'), 'not decidable before the colleague accepted');
        $this->as($this->anaU)->postJson("/api/workforce/me/shift-swaps/{$swap['id']}/respond", ['accept' => true, 'expected_version' => $swap['version']]);

        $inbox = $this->as($this->owner)->getJson('/api/workforce/requests')->assertOk()->json();
        $this->assertSame(['shift_swap'], array_column($inbox['items'], 'type'));
        $this->assertSame(1, $inbox['counts']['shift_swap']);
        $this->assertSame("/workforce/planning/shift-swaps/{$swap['id']}/decide", $inbox['items'][0]['actions'][0]['url'], 'the action is the module\'s own endpoint');

        $this->assertSame([], $this->as($this->luisU)->getJson('/api/workforce/requests')->assertOk()->json('items'), 'no decision right, nothing to decide');
    }

    public function test_a_colleague_on_approved_leave_is_never_proposed(): void
    {
        $type = \Illuminate\Support\Facades\DB::table('workforce_leave_types')->insertGetId(['company_id' => $this->c->id, 'code' => 'cp', 'name' => 'CP', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('workforce_leave_requests')->insert(['company_id' => $this->c->id, 'employee_id' => $this->omar->id, 'leave_type_id' => $type,
            'date_from' => '2026-06-17', 'date_to' => '2026-06-19', 'days_count_hundredths' => 300, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $cands = collect($this->as($this->luisU)->getJson("/api/workforce/me/shifts/{$this->luisShift->id}/swap-candidates")->assertOk()->json('candidates'))->pluck('id')->all();
        $this->assertContains($this->ana->id, $cands);
        $this->assertNotContains($this->omar->id, $cands, 'on approved leave that day');
    }

    public function test_a_concurrent_move_returns_the_current_state_for_the_conflict_resolver(): void
    {
        $draft = app(CreateShiftUseCase::class)->execute(companyId: $this->c->id, employeeId: $this->omar->id, date: '2026-06-20', startAt: '2026-06-20 08:00:00', endAt: '2026-06-20 12:00:00', timezone: 'Europe/Paris');
        $readAt = $draft->fresh()->updated_at->toIso8601String();
        Carbon::setTestNow('2026-06-15 10:05:00');
        $this->as($this->owner)->putJson("/api/workforce/planning/shifts/{$draft->id}", ['start_at' => '2026-06-20 09:00:00', 'end_at' => '2026-06-20 13:00:00', 'expected_updated_at' => $readAt])->assertOk();
        $r = $this->as($this->owner)->putJson("/api/workforce/planning/shifts/{$draft->id}", ['start_at' => '2026-06-20 10:00:00', 'end_at' => '2026-06-20 14:00:00', 'expected_updated_at' => $readAt])->assertStatus(409);
        $this->assertStringStartsWith('2026-06-20T09:00', $r->json('current.start_at'), 'the other person\'s version is returned, not overwritten');
        $this->assertSame('2026-06-20 09:00:00', $draft->fresh()->start_at->toDateTimeString());
    }

    public function test_the_cockpit_widget_is_registered_for_approvers_only(): void
    {
        $w = \App\Modules\Dashboard\DashboardWidgetRegistry::find('workforce.requests');
        $this->assertNotNull($w);
        $this->assertSame(['workforce.leave_approve'], $w->permissions());
        $this->assertSame('client', $w->resolution());
    }
}
