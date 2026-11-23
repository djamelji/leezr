<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Live\DomainEvent;
use App\Core\Live\LiveDispatcher;
use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-868 (Workforce 6.0 phase 2) — the living core: transactional outbox with a per-company sequence, idempotent
 * consumers, server-side audience (data perimeter), resync path identical to the realtime path, channel
 * authorisation, optimistic versions (409, nothing overwritten), tenant isolation.
 */
class Adr868LivingCoreTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $a;
    private User $owner;
    private User $managerKarimOnly;
    private User $karimUser;
    private Employee $karim;
    private Employee $lea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Notification::fake();
        config(['broadcasting.default' => 'null']);
        $this->a = $this->company('a');
        $this->owner = $this->member($this->a, 'owner');

        $this->karimUser = $this->member($this->a, 'user');
        $mgr = $this->member($this->a, 'user', ['workforce.view', 'workforce.planning_view']); // planning events follow the planning domain rule
        $mgrEmp = $this->employee($this->a, ['user_id' => $mgr->id, 'first_name' => 'Nadia']);
        $this->karim = $this->employee($this->a, ['user_id' => $this->karimUser->id, 'first_name' => 'Karim', 'manager_id' => $mgrEmp->id]);
        $this->lea = $this->employee($this->a, ['first_name' => 'Lea']); // not in the manager's perimeter
        $this->managerKarimOnly = $mgr;
    }

    private function company(string $tag): Company
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'live-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function member(Company $c, string $base, array $perms = []): User
    {
        $roleId = null;
        if ($base !== 'owner') { // a non-owner member always has a role (an account without one is refused, existing rule)
            $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
            $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
            $roleId = $role->id;
        }
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => $base, 'company_role_id' => $roleId]);

        return $u;
    }

    private function employee(Company $c, array $attrs): Employee
    {
        return Employee::create(array_merge(['company_id' => $c->id, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01'], $attrs));
    }

    private function shift(Employee $e, string $status = 'draft'): Shift
    {
        return Shift::create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'date' => '2026-12-07', 'start_at' => '2026-12-07 07:00:00', 'end_at' => '2026-12-07 14:00:00', 'status' => $status, 'timezone' => 'Europe/Paris']);
    }

    private function events(User $u, Company $c, int $since = 0): array
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/live/events?since='.$since)->assertOk()->json();
    }

    public function test_events_are_recorded_in_order_with_a_per_company_sequence_and_dispatched_once(): void
    {
        $this->shift($this->karim);
        $this->shift($this->lea);
        $events = DomainEvent::where('company_id', $this->a->id)->orderBy('seq')->get();
        $this->assertSame(['shift.created', 'shift.created'], $events->pluck('type')->all());
        $this->assertSame([1, 2], $events->pluck('seq')->all());
        $this->assertTrue($events->every(fn ($e) => $e->dispatched_at !== null), 'dispatched after commit');
        $this->assertSame(2, DB::table('event_consumptions')->where('consumer', 'broadcast')->count());

        // replaying the dispatcher never consumes twice
        foreach ($events as $e) {
            $e->forceFill(['dispatched_at' => null])->save();
        }
        app(LiveDispatcher::class)->dispatchCompany($this->a->id);
        $this->assertSame(2, DB::table('event_consumptions')->where('consumer', 'broadcast')->count());
    }

    public function test_no_event_exists_for_a_rolled_back_change(): void
    {
        try {
            DB::transaction(function () {
                $this->shift($this->karim);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, DomainEvent::count());
        $this->assertSame(0, Shift::withoutGlobalScopes()->count());
    }

    public function test_the_audience_follows_the_data_perimeter(): void
    {
        $this->shift($this->karim);           // seq 1 — in the manager's perimeter
        $this->shift($this->lea);             // seq 2 — outside it
        $this->shift($this->karim, 'published'); // seq 3 — published: Karim himself is told

        $mgr = collect($this->events($this->managerKarimOnly, $this->a)['events'])->pluck('seq')->all();
        $this->assertSame([1, 3], $mgr, 'never an event about an employee outside the perimeter');

        $own = collect($this->events($this->karimUser, $this->a)['events'])->pluck('seq')->all();
        $this->assertSame([3], $own, 'the employee only learns about his published shifts');

        $all = collect($this->events($this->owner, $this->a)['events'])->pluck('seq')->all();
        $this->assertSame([1, 2, 3], $all);

        $wire = $this->events($this->owner, $this->a)['events'][0];
        $this->assertSame(['id', 'seq', 'type', 'resource', 'version', 'origin', 'payload', 'at'], array_keys($wire));
        $this->assertArrayNotHasKey('first_name', $wire['payload'], 'no personal data in events');
    }

    public function test_resync_uses_a_cursor_and_reports_an_unrecoverable_gap(): void
    {
        foreach (range(1, 3) as $_) {
            $this->shift($this->karim);
        }
        $r = $this->events($this->owner, $this->a, 1);
        $this->assertSame([2, 3], collect($r['events'])->pluck('seq')->all());
        $this->assertSame(3, $r['cursor']);
        $this->assertFalse($r['resync_required']);

        // events older than the retention window were pruned → the client must reload its views
        DomainEvent::where('seq', '<=', 2)->delete();
        $this->assertTrue($this->events($this->owner, $this->a, 0 + 0)['resync_required'] === false); // from 0: just everything left
        $this->assertTrue($this->events($this->owner, $this->a, 1)['resync_required']);
    }

    public function test_another_company_never_receives_anything(): void
    {
        $this->shift($this->karim);
        $b = $this->company('b');
        $intruder = $this->member($b, 'owner');
        $this->assertSame([], $this->events($intruder, $b)['events']);
        $this->assertSame(0, $this->events($intruder, $b)['head']);
        // and cannot read company A's stream with its own header
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/live/events')->assertForbidden();
    }

    public function test_channel_subscriptions_are_authorised_from_real_rights(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => '1']);
        app()->forgetInstance(\Illuminate\Broadcasting\BroadcastManager::class);
        \Illuminate\Support\Facades\Broadcast::clearResolvedInstances();
        require base_path('routes/channels.php');
        $b = $this->company('b');
        $auth = fn (User $u, string $channel) => $this->actingAs($u)->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

        $auth($this->karimUser, "private-user.{$this->karimUser->id}")->assertOk();
        $auth($this->karimUser, "private-user.{$this->owner->id}")->assertForbidden();
        $auth($this->karimUser, "private-company.{$this->a->id}")->assertOk();
        $auth($this->karimUser, "private-company.{$b->id}")->assertForbidden();
        $auth($this->karimUser, "private-company.{$this->a->id}.p.workforce_view")->assertForbidden();
        $auth($this->managerKarimOnly, "private-company.{$this->a->id}.p.workforce_view")->assertOk();
        $auth($this->managerKarimOnly, "presence-company.{$this->a->id}.view.planning-2026-12-07")->assertOk()->assertJsonStructure(['auth', 'channel_data']);
        $auth($this->karimUser, "presence-company.{$this->a->id}.view.planning-2026-12-07")->assertForbidden();
    }

    public function test_a_write_from_a_stale_version_is_refused_and_nothing_is_overwritten(): void
    {
        $shift = $this->shift($this->karim);
        $v = $shift->fresh()->lock_version;
        $api = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->a->id]);

        $api->putJson("/api/workforce/planning/shifts/{$shift->id}", ['start_at' => '2026-12-07 08:00:00', 'expected_version' => $v])->assertOk();
        $this->assertSame($v + 1, $shift->fresh()->lock_version);

        $r = $api->putJson("/api/workforce/planning/shifts/{$shift->id}", ['start_at' => '2026-12-07 06:00:00', 'expected_version' => $v])->assertStatus(409);
        $this->assertTrue($r->json('conflict'));
        $this->assertSame($v + 1, $r->json('current_version'));
        $this->assertSame('08:00', $shift->fresh()->start_at->format('H:i'), 'the concurrent write was not overwritten');

        // independent writes on another shift never block each other
        $other = $this->shift($this->lea);
        $api->putJson("/api/workforce/planning/shifts/{$other->id}", ['start_at' => '2026-12-07 09:00:00', 'expected_version' => $other->fresh()->lock_version])->assertOk();
    }

    public function test_the_origin_is_traced(): void
    {
        $this->actingAs($this->owner);
        $this->shift($this->karim);
        LiveEvents::as('connection:12', fn () => $this->shift($this->lea));
        $this->assertSame(['user:'.$this->owner->id, 'connection:12'], DomainEvent::orderBy('seq')->pluck('origin')->all());
    }
}
