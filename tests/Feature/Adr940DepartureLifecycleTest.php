<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentSituation;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Departures\DepartureService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-940 (ADR-937 P1-B) — dated departure : scheduled (still in post, counted), corrected / cancelled before effect with a
 * trace, applied the day after the end date (status, contract, account policy) idempotently and without the scheduler ;
 * planning closed after the date, open items kept ; rehire on the same file with its history.
 */
class Adr940DepartureLifecycleTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Employee $e;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->presenceCompany();
        $this->worker = User::factory()->create();
        $staff = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'staff940', 'name' => 'Staff', 'is_system' => false, 'is_administrative' => false]);
        Membership::create(['user_id' => $this->worker->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $staff->id]);
        $this->e = $this->presenceEmployee('Dora', null, true, $this->worker);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(string $method, string $uri, array $body = [], ?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->json($method, '/api/'.$uri, $body);
    }

    private function schedule(array $extra = [])
    {
        return $this->api('POST', "workforce/employees/{$this->e->id}/departure", $extra + ['termination_date' => '2026-12-31', 'end_kind' => 'other', 'reason' => 'Départ volontaire']);
    }

    private function membership(): Membership
    {
        return Membership::where('company_id', $this->co->id)->where('user_id', $this->worker->id)->first();
    }

    public function test_a_future_departure_keeps_the_person_in_post_until_the_date(): void
    {
        $this->presenceShift($this->e, '2027-01-05', '09:00', '12:00');
        $r = $this->schedule()->assertOk()->json();
        $this->assertSame('departing', $r['situation']['situation']);
        $this->assertSame(1, $r['impacts']['shifts_after']['count'], 'existing shift after the date reported, never removed');
        $e = $this->e->fresh();
        $this->assertSame('active', $e->status);
        $this->assertSame('active', $e->currentContract->status);
        $this->assertFalse($this->membership()->isSuspended());
        $this->assertTrue(EmploymentSituation::countsInWorkforce('departing'));
        // planning : before the date allowed, after refused (every path : the model guards it)
        $this->presenceShift($this->e, '2026-12-30', '09:00', '12:00');
        $this->expectException(\DomainException::class);
        $this->presenceShift($this->e, '2027-01-04', '09:00', '12:00');
    }

    public function test_a_departure_is_corrected_or_cancelled_before_it_takes_effect_with_a_trace(): void
    {
        $this->schedule()->assertOk();
        $this->schedule()->assertStatus(422); // already planned
        $this->api('PUT', "workforce/employees/{$this->e->id}/departure", ['termination_date' => '2027-01-15'])->assertOk()->assertJsonPath('situation.date', '2027-01-15');
        $this->api('DELETE', "workforce/employees/{$this->e->id}/departure", [])->assertStatus(422); // reason required
        $this->api('DELETE', "workforce/employees/{$this->e->id}/departure", ['reason' => 'Le salarié reste'])->assertOk()->assertJsonPath('situation.situation', 'active');
        $e = $this->e->fresh();
        $this->assertNull($e->termination_date);
        $this->assertSame('2027-01-15', $e->metadata['departures_cancelled'][0]['termination_date']);
        $this->assertSame(['employee.departure_scheduled', 'employee.departure_corrected', 'employee.departure_cancelled'],
            DB::table('company_audit_logs')->where('target_id', (string) $this->e->id)->where('action', 'like', 'employee.departure_%')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_departure_takes_effect_the_day_after_without_the_scheduler_and_idempotently(): void
    {
        LeaveRequest::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $this->e->id, 'leave_type_id' => \App\Core\Workforce\LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'cp'], ['name' => 'CP'])->id,
            'date_from' => '2026-12-28', 'date_to' => '2027-01-08', 'days_count_hundredths' => 500, 'status' => 'pending']);
        $this->schedule()->assertOk();
        Carbon::setTestNow('2026-12-31 18:00:00'); // last day : still in post
        $this->api('GET', 'company/people?view=departures')->assertOk()->assertJsonPath('data.0.situation', 'departing');
        $this->assertSame('active', $this->e->fresh()->status);
        Carbon::setTestNow('2027-01-01 08:00:00');
        $former = $this->api('GET', 'company/people?view=former')->assertOk()->json('data'); // reading the people applies due departures
        $this->assertSame(['former'], array_column($former, 'situation'));
        $e = $this->e->fresh();
        $this->assertSame('terminated', $e->status);
        $this->assertSame('terminated', EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->value('status'));
        $this->assertTrue($this->membership()->isSuspended(), 'default policy : access closed at the exit date');
        $this->assertSame('departure:'.$e->id, $this->membership()->suspension_reason);
        $this->assertSame('pending', LeaveRequest::withoutGlobalScopes()->where('employee_id', $e->id)->value('status'), 'open leave kept for regularisation');
        $logs = DB::table('company_audit_logs')->count();
        $this->assertSame(['applied' => 0, 'access_closed' => 0], app(DepartureService::class)->applyDue($this->co->id), 'idempotent');
        $this->assertSame($logs, DB::table('company_audit_logs')->count());
    }

    /** ADR-945 — the former employee's file : history, no onboarding, no invitation, the rehire offered ; nothing removed */
    public function test_a_former_employee_file_shows_history_not_onboarding(): void
    {
        $this->schedule()->assertOk();
        Carbon::setTestNow('2027-01-01 08:00:00');
        app(DepartureService::class)->applyDue($this->co->id);
        $f = $this->api('GET', 'company/people/employee-'.$this->e->id)->assertOk()->json();
        $f = $f['person'] ?? $f;
        $this->assertSame('former', $f['situation']['situation']);
        $this->assertNull($f['employment']['onboarding'], 'no onboarding checklist on a former employee');
        $this->assertSame([], $f['employment']['alerts'], 'no « no active contract » warning');
        $this->assertSame([false, false, true], [$f['can']['invite'], $f['can']['link_account'], $f['can']['rehire']]);
        $this->assertSame(1, EmploymentContract::withoutGlobalScopes()->where('employee_id', $this->e->id)->count(), 'the contract is kept');
        // time recorded after the exit date is shown for regularisation, never removed
        \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $this->e->id, 'date' => '2027-01-01', 'clock_in' => '2027-01-01 08:00:00', 'clock_out' => '2027-01-01 09:00:00', 'status' => 'completed']);
        $this->assertSame(1, app(DepartureService::class)->impacts($this->e->fresh())['time_after']);
    }

    public function test_an_explicit_access_policy_keeps_the_account_until_its_date(): void
    {
        $this->schedule(['access_policy' => 'keep_until', 'access_until' => '2027-01-15'])->assertOk();
        Carbon::setTestNow('2027-01-02');
        app(DepartureService::class)->applyDue($this->co->id);
        $this->assertSame('terminated', $this->e->fresh()->status);
        $this->assertFalse($this->membership()->isSuspended(), 'kept to collect documents');
        Carbon::setTestNow('2027-01-16');
        $this->assertSame(['applied' => 0, 'access_closed' => 1], app(DepartureService::class)->applyDue($this->co->id));
        $this->assertTrue($this->membership()->isSuspended());
    }

    /** ADR-944 — an end date never scheduled through the departure flow (legacy data, an import) is never applied on a read */
    public function test_a_legacy_end_date_without_a_scheduled_departure_is_never_applied(): void
    {
        $this->e->forceFill(['termination_date' => '2026-11-30', 'metadata' => []])->save();
        $this->assertSame(['applied' => 0, 'access_closed' => 0], app(\App\Modules\Workforce\Departures\DepartureService::class)->applyDue((int) $this->co->id));
        $this->assertSame('active', $this->e->fresh()->status);
    }

    public function test_absence_or_suspension_is_never_an_exit(): void
    {
        $this->e->update(['status' => 'on_leave']);
        $this->assertSame('absent', EmploymentSituation::of($this->e->fresh())['situation']);
        $this->schedule()->assertOk()->assertJsonPath('situation.situation', 'departing');
        $this->e->update(['status' => 'suspended']);
        $this->assertSame('departing', EmploymentSituation::of($this->e->fresh())['situation']);
    }

    public function test_access_ends_server_side_at_the_date_without_any_read_or_scheduler(): void
    {
        $this->schedule()->assertOk();
        Carbon::setTestNow('2027-01-02'); // nobody opened the list, no scheduler : the first request of the person is refused
        $this->assertSame('active', $this->e->fresh()->status);
        $this->api('GET', 'nav', [], $this->worker)->assertForbidden()->assertJsonPath('reason', 'departure');
        $this->assertTrue($this->membership()->isSuspended(), 'the request finalised the departure once');
        $this->assertSame('terminated', $this->e->fresh()->status);
        $this->api('GET', 'nav', [], $this->worker)->assertForbidden();
    }

    public function test_access_kept_after_the_exit_is_personal_and_read_only_never_the_former_rights(): void
    {
        // give the worker real operational rights before leaving
        $role = CompanyRole::where('company_id', $this->co->id)->where('key', 'staff940')->first();
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'members.view'])->pluck('id')->all());
        $this->api('GET', 'company/people', [], $this->worker)->assertOk();
        $this->schedule(['access_policy' => 'keep_until', 'access_until' => '2027-01-15'])->assertOk();
        Carbon::setTestNow('2027-01-10');
        $this->api('GET', 'profile', [], $this->worker)->assertSuccessful();
        $this->api('GET', 'profile/documents', [], $this->worker)->assertSuccessful();
        $this->api('GET', 'nav', [], $this->worker)->assertSuccessful();
        $this->api('GET', 'company/people', [], $this->worker)->assertForbidden()->assertJsonPath('reason', 'departure_personal_only');
        $this->api('GET', 'workforce/me/shifts', [], $this->worker)->assertForbidden();
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", ['termination_date' => '2027-02-01', 'reason' => 'x'], $this->worker)->assertForbidden();
        $this->assertSame('terminated', $this->e->fresh()->status);
        $this->assertFalse($this->membership()->isSuspended(), 'kept until its date');
        Carbon::setTestNow('2027-01-16');
        $this->api('GET', 'profile/documents', [], $this->worker)->assertForbidden()->assertJsonPath('reason', 'departure');
        $this->assertTrue($this->membership()->isSuspended());
    }

    public function test_reads_and_repeated_applications_write_nothing_once_done_and_concurrent_runs_apply_once(): void
    {
        $this->schedule()->assertOk();
        Carbon::setTestNow('2027-01-03');
        $svc = app(DepartureService::class);
        $this->assertSame(['applied' => 1, 'access_closed' => 1], $svc->applyDue($this->co->id));
        $stamp = $this->e->fresh()->updated_at;
        $logs = DB::table('company_audit_logs')->count();
        Carbon::setTestNow('2027-01-04');
        $this->api('GET', 'company/people?view=former')->assertOk();
        $this->api('GET', 'company/people/employee-'.$this->e->id)->assertOk();
        $this->assertSame(['applied' => 0, 'access_closed' => 0], $svc->applyDue($this->co->id));
        $this->assertEquals($stamp, $this->e->fresh()->updated_at, 'no rewrite on read');
        $this->assertSame($logs, DB::table('company_audit_logs')->count());
        // a second worker holding a stale copy cannot apply twice : the row is re-read under lock
        $this->assertSame([], (fn () => $this->applyFor(Employee::withoutGlobalScopes()->lockForUpdate()->find(func_get_arg(0))))->call($svc, $this->e->id));
        $this->assertSame(1, DB::table('company_audit_logs')->where('action', 'employee.departure_applied')->count());
    }

    public function test_an_owner_leaving_hands_the_company_over_at_the_date(): void
    {
        $ownerEmp = $this->presenceEmployee('Boss', null, true, $this->owner);
        $body = ['termination_date' => '2026-12-20', 'reason' => 'Cession'];
        $this->api('POST', "workforce/employees/{$ownerEmp->id}/departure", $body)->assertStatus(422)->assertJsonValidationErrors(['owner_successor_user_id']);
        $this->api('POST', "workforce/employees/{$ownerEmp->id}/departure", $body + ['owner_successor_user_id' => $this->owner->id])->assertStatus(422);
        $this->api('POST', "workforce/employees/{$ownerEmp->id}/departure", $body + ['owner_successor_user_id' => $this->worker->id])->assertOk();
        $this->assertTrue(Membership::where('company_id', $this->co->id)->where('user_id', $this->owner->id)->first()->isOwner(), 'owner until the date');
        Carbon::setTestNow('2026-12-21');
        $this->api('GET', 'nav')->assertForbidden(); // the departed owner's request finalises the hand-over
        $old = Membership::where('company_id', $this->co->id)->where('user_id', $this->owner->id)->first();
        $this->assertFalse($old->isOwner());
        $this->assertNotNull($old->company_role_id);
        $this->assertFalse((bool) CompanyRole::find($old->company_role_id)?->is_administrative, 'never an admin role for the former owner');
        $this->assertTrue($old->isSuspended());
        $this->assertTrue($this->membership()->isOwner());
        $this->assertSame('transferred', $ownerEmp->fresh()->metadata['departure']['owner_transfer']);
        $this->assertSame(1, $this->co->memberships()->where('role', 'owner')->count());
    }

    public function test_a_blocked_owner_transfer_is_a_platform_incident_resolved_only_by_the_audited_procedure(): void
    {
        $ownerEmp = $this->presenceEmployee('Boss', null, true, $this->owner);
        $this->api('POST', "workforce/employees/{$ownerEmp->id}/departure", ['termination_date' => '2026-12-20', 'reason' => 'Cession', 'owner_successor_user_id' => $this->worker->id])->assertOk();
        $this->membership()->forceFill(['suspended_at' => now()])->save(); // the successor is no longer eligible
        Carbon::setTestNow('2026-12-21');
        app(DepartureService::class)->applyDue($this->co->id);
        $this->assertSame('blocked', $ownerEmp->fresh()->metadata['departure']['owner_transfer']);
        $this->api('GET', 'nav')->assertForbidden(); // the departed owner has no operational access meanwhile
        $alert = \App\Core\Alerts\PlatformAlert::where('type', 'owner_transfer_blocked')->sole();
        $this->assertSame(['critical', 'active', $this->co->id], [$alert->severity, $alert->status, (int) $alert->company_id]);
        app(DepartureService::class)->applyDue($this->co->id); // idempotent : no second incident
        $this->assertSame(1, \App\Core\Alerts\PlatformAlert::where('type', 'owner_transfer_blocked')->count());

        $ops = \App\Platform\Models\PlatformUser::create(['first_name' => 'Ops', 'last_name' => 'A', 'email' => 'ops940@test.com', 'password' => 'P@ssw0rd!Strong']);
        $ops->roles()->attach(\App\Platform\Models\PlatformRole::where('key', 'super_admin')->first());
        $p = fn ($m, $u, $b = []) => $this->actingAs($ops, 'platform')->json($m, '/api/platform/alerts/'.$alert->id.$u, $b);
        $p('PUT', '/resolve')->assertStatus(422); // never closed without the procedure
        $p('PUT', '/dismiss')->assertStatus(422);
        $third = User::factory()->create();
        $staff = CompanyRole::where('company_id', $this->co->id)->where('key', 'staff940')->first();
        Membership::create(['user_id' => $third->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $staff->id]);
        $this->assertSame([$third->id], array_column($p('GET', '/owner-handover')->assertOk()->json('candidates'), 'user_id'), 'only eligible members');
        $body = ['successor_user_id' => $this->worker->id, 'reason' => 'Gérant désigné par le Kbis', 'confirm_company_name' => $this->co->name];
        $p('POST', '/owner-handover', $body)->assertStatus(422); // suspended member : refused
        $p('POST', '/owner-handover', ['confirm_company_name' => 'wrong'] + $body + ['successor_user_id' => $third->id])->assertStatus(422);
        $p('POST', '/owner-handover', ['successor_user_id' => $third->id] + $body)->assertOk()->assertJsonPath('alert.status', 'resolved');
        $this->assertTrue(Membership::where('company_id', $this->co->id)->where('user_id', $third->id)->first()->isOwner());
        $old = Membership::where('company_id', $this->co->id)->where('user_id', $this->owner->id)->first();
        $this->assertFalse($old->isOwner());
        $this->assertTrue($old->isSuspended());
        $this->assertSame(1, $this->co->memberships()->where('role', 'owner')->count());
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'company.owner_handover_resolved']);
        $p('POST', '/owner-handover', ['successor_user_id' => $third->id] + $body)->assertStatus(422); // closed : no second transfer
    }

    public function test_rehire_on_the_same_file_keeps_the_history_and_reopens_only_what_the_departure_closed(): void
    {
        $this->schedule()->assertOk();
        Carbon::setTestNow('2027-02-01');
        app(DepartureService::class)->applyDue($this->co->id);
        $this->api('POST', "workforce/employees/{$this->e->id}/rehire", ['hire_date' => '2026-12-20', 'contract_type' => 'cdd'])->assertStatus(422); // before the exit
        $r = $this->api('POST', "workforce/employees/{$this->e->id}/rehire", ['hire_date' => '2027-02-15', 'contract_type' => 'cdd', 'end_date' => '2027-08-14'])->assertOk()->json();
        $this->assertSame(['arriving', '2027-02-15'], [$r['situation']['situation'], $r['situation']['date']]);
        $e = $this->e->fresh();
        $this->assertSame(1, Employee::withoutGlobalScopes()->where('company_id', $this->co->id)->where('first_name', 'Dora')->count(), 'no duplicate person');
        $this->assertSame([['2026-01-01', '2026-12-31']], array_map(fn ($p) => [$p['hire_date'], $p['termination_date']], $e->metadata['employment_history']));
        $this->assertSame(['terminated', 'draft'], EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->orderBy('id')->pluck('status')->all(), 'previous contract kept');
        $this->assertFalse($this->membership()->isSuspended(), 'the account the departure closed is reopened');
        $this->api('POST', "workforce/employees/{$this->e->id}/rehire", ['hire_date' => '2027-03-01', 'contract_type' => 'cdi'])->assertStatus(422); // not former any more
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'viewer940', 'name' => 'Viewer', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $viewer = User::factory()->create();
        Membership::create(['user_id' => $viewer->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", ['termination_date' => '2026-12-31', 'reason' => 'x'], $viewer)->assertForbidden();
        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $otherEmp = Employee::withoutGlobalScopes()->create(['company_id' => $other->id, 'first_name' => 'X', 'last_name' => 'Y', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $this->api('POST', "workforce/employees/{$otherEmp->id}/departure", ['termination_date' => '2026-12-31', 'reason' => 'x'])->assertNotFound();
        $this->assertNull($otherEmp->fresh()->termination_date);
    }

    public function test_the_historical_endpoint_now_records_a_dated_departure(): void
    {
        $this->api('POST', "workforce/employees/{$this->e->id}/terminate", ['reason' => 'Fin'])->assertOk();
        $e = $this->e->fresh();
        $this->assertSame('active', $e->status, 'today is still worked');
        $this->assertSame('departing', EmploymentSituation::of($e)['situation']);
    }

    public function test_a_value_for_an_inactive_company_field_is_refused_not_silently_dropped(): void
    {
        \App\Core\Fields\FieldDefinition::where('code', 'naf_code')->whereNull('company_id')->get()->each(fn ($d) => \App\Core\Fields\FieldActivation::where('field_definition_id', $d->id)->where('company_id', $this->co->id)->delete());
        $this->api('PUT', 'company', ['name' => $this->co->name, 'dynamic_fields' => ['naf_code' => '49.41B']])
            ->assertStatus(422)->assertJsonValidationErrors(['dynamic_fields.naf_code']);
        $this->api('PUT', 'company', ['name' => $this->co->name])->assertOk();
    }
}
