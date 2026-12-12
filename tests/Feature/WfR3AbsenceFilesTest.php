<?php

namespace Tests\Feature;

use App\Core\Notifications\NotificationEvent;
use App\Core\Notifications\NotificationTopic;
use App\Core\Workforce\LeaveType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R3 — absences operable end to end :
 *  GA-06 a topic of the code registry not synced yet still reaches the bell (never silently e-mail only) ; every
 *        registry topic exists after the normal synchronisation (SystemSeeder → NotificationTopicSeeder) ;
 *  GA-09 HR has a queue of files (to review, late, expected, refused, undecided) within its perimeter ;
 *  GA-25 a decision never names a health nature ; GA-24 an absence recorded for the employee is not « your request » ;
 *  GA-31 the type's « declarable by » is applied by the server.
 */
class WfR3AbsenceFilesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setUpAbsences(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Modules\ModuleRegistry::clearCache();
        Carbon::setTestNow('2026-11-20 10:00:00');
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    public function test_every_registry_topic_is_synced_and_an_unsynced_one_still_reaches_the_bell(): void
    {
        $this->setUpAbsences();
        $missing = array_diff(array_keys(\App\Core\Notifications\NotificationTopicRegistry::all()), NotificationTopic::query()->pluck('key')->all());
        $this->assertSame([], array_values($missing), 'the normal synchronisation creates every topic of the code');

        NotificationTopic::query()->whereIn('key', ['workforce.absence_recorded', 'workforce.absence_justification_expected'])->delete(); // a deployment without system:sync
        $user = \App\Core\Models\User::factory()->create();
        $e = $this->presenceEmployee('Sal', null, true, $user);
        $this->co->memberships()->create(['user_id' => $user->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->co)]);
        $this->presenceShift($e, '2026-12-08', '08:00', '16:00');
        $sick = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'MAL', 'name' => 'Arrêt maladie', 'accrual_mode' => 'none', 'enabled' => true,
            'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 48]);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-12-08', 'leave_type_id' => $sick->id, 'reason' => 'Prévenu par téléphone'])->assertCreated();

        $mine = NotificationEvent::query()->where('recipient_id', $user->id)->get(['topic_key', 'title', 'body']);
        $this->assertEqualsCanonicalizing(['workforce.absence_recorded', 'workforce.absence_justification_expected'], $mine->pluck('topic_key')->all(), 'in the bell although not synced');
        $this->assertStringNotContainsStringIgnoringCase('maladie', $mine->pluck('body')->implode(' ').$mine->pluck('title')->implode(' '), 'never the health nature');
        $this->assertNotContains('workforce.request_decided', $mine->pluck('topic_key')->all(), 'a recorded absence is not « your request »');
    }

    public function test_hr_has_a_queue_of_absence_files_and_the_declarable_by_is_applied(): void
    {
        $this->setUpAbsences();
        $e = $this->presenceEmployee('Ana');
        $this->presenceShift($e, '2026-12-08', '08:00', '16:00');
        $this->presenceShift($e, '2026-12-09', '08:00', '16:00');
        $sick = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'MAL', 'name' => 'Arrêt maladie', 'accrual_mode' => 'none', 'enabled' => true,
            'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 48]);
        $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-12-08', 'leave_type_id' => $sick->id, 'reason' => 'Prévenu'])->assertCreated()->json('leave_request_id');
        $q = $this->api()->getJson('/api/workforce/absences')->assertOk()->json();
        $this->assertSame(1, $q['counts']['expected']);
        $this->assertSame($id, $q['rows'][0]['id']);
        $this->assertFalse($q['automation']['running'], 'the deadlines task never ran here : the screen says it');

        $own = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'PERSO', 'name' => 'Absence perso (salarié seulement)', 'accrual_mode' => 'none', 'enabled' => true,
            'category' => 'personal', 'declarable_by' => ['employee']]);
        $manager = \App\Core\Models\User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr', 'name' => 'Mgr', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.leave_approve', 'workforce.leave_request'])->pluck('id'));
        $this->co->memberships()->create(['user_id' => $manager->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $boss = $this->presenceEmployee('Boss', null, true, $manager);
        $e->update(['manager_id' => $boss->id]);
        $this->actingAs($manager)->withHeaders(['X-Company-Id' => $this->co->id])
            ->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-12-09', 'leave_type_id' => $own->id, 'reason' => 'Pour lui'])->assertStatus(422);
        $types = collect($this->actingAs($manager)->withHeaders(['X-Company-Id' => $this->co->id])->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-12-09")->json('absence_types'));
        $this->assertNull($types->firstWhere('id', $own->id), 'never offered to who may not declare it');
    }

    /** GA-10 — a historical type shows its policy state and a proposal ; only the Company's save confirms it (traced). GA-16 — no « balance » for a type without one. */
    public function test_historical_types_are_proposed_never_changed_silently_and_no_balance_without_counter(): void
    {
        $this->setUpAbsences();
        $sick = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Congé maladie', 'accrual_mode' => 'none', 'enabled' => true, 'is_system' => true]);
        $row = collect($this->api()->getJson('/api/workforce/leaves/types?all=1')->assertOk()->json())->firstWhere('id', $sick->id);
        $this->assertSame(['proposed', 'sickness', null], [$row['policy_review']['state'], $row['policy_review']['proposal']['category'], $row['policy_review']['proposal']['justification_policy']], 'proposed, the document never invented');
        $this->assertNull($sick->fresh()->category, 'nothing written until the Company decides');
        $this->api()->putJson("/api/workforce/leaves/types/{$sick->id}", ['category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 48])->assertOk();
        $row = collect($this->api()->getJson('/api/workforce/leaves/types?all=1')->json())->firstWhere('id', $sick->id);
        $this->assertSame(['confirmed', $this->owner->id], [$row['policy_review']['state'], $row['policy_review']['confirmed_by']]);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'leave_type.policy_confirmed', 'target_id' => (string) $sick->id]);

        $e = $this->presenceEmployee('Bal');
        $this->presenceShift($e, '2026-12-08', '08:00', '16:00');
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-12-08', 'leave_type_id' => $sick->id, 'reason' => 'Malade'])->assertCreated();
        $b = collect($this->api()->getJson('/api/workforce/leaves/balances?year=2026')->assertOk()->json('data'));
        $this->assertNull($b->firstWhere('leave_type_id', $sick->id), 'a type without counter never reads « −1 available »');
        // ADR-946 — nor on the person's own balances (the carried-over fallback re-added it from the ledger)
        $this->assertTrue(\App\Core\Workforce\LeaveLedgerEntry::withoutGlobalScopes()->where('employee_id', $e->id)->where('leave_type_id', $sick->id)->exists(), 'the day taken stays in the ledger');
        $own = collect($this->api()->getJson("/api/workforce/employees/{$e->id}/leave-balances?year=2026")->assertOk()->json());
        $this->assertNull($own->firstWhere('leave_type_id', $sick->id), 'never « −1 j disponibles » on the file');
    }

    /** ADR-962.27 (C-059) — the absence files to decide reach the ONE queue « À traiter », same perimeter as their queue. */
    public function test_absence_files_to_decide_reach_the_single_decision_queue_within_the_queue_perimeter(): void
    {
        $this->setUpAbsences();
        $e = $this->presenceEmployee('Ana');
        $this->presenceShift($e, '2026-12-08', '08:00', '16:00');
        $sick = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'MAL', 'name' => 'Arrêt maladie', 'accrual_mode' => 'none', 'enabled' => true,
            'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 48]);
        $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-12-08', 'leave_type_id' => $sick->id, 'reason' => 'Prévenu'])->assertCreated()->json('leave_request_id');

        $types = fn ($r) => collect($r->json('items'))->pluck('type')->all();
        $this->assertNotContains('absence_justification', $types($this->api()->getJson('/api/decisions')->assertOk()), 'only expected : nothing to decide yet');

        \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->whereKey($id)->update(['status' => 'approved', 'justification_status' => 'submitted', 'authorization_status' => 'to_review']);
        $res = $this->api()->getJson('/api/decisions')->assertOk();
        $row = collect($res->json('items'))->firstWhere('type', 'absence_justification');
        $this->assertSame(1, $row['weight']);
        $this->assertSame('/company/workforce/leave/files?state=to_review', $row['link']);
        $this->assertSame('/company/workforce/leave/files?state=undecided', collect($res->json('items'))->firstWhere('type', 'absence_authorization')['link']);
        $this->assertNull($row['employee'], 'grouped : no name, no nature in the queue');

        // a reader without the absence rights : nothing
        $other = \App\Core\Models\User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'ro', 'name' => 'RO', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.timesheet_approve'])->pluck('id'));
        $this->co->memberships()->create(['user_id' => $other->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->assertEmpty(array_intersect(['absence_justification', 'absence_authorization'],
            $types($this->actingAs($other)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/decisions')->assertOk())));

        // a manager outside the person's team : nothing either (same perimeter as the absence files queue)
        $manager = \App\Core\Models\User::factory()->create();
        $mrole = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr2', 'name' => 'Mgr', 'is_system' => false, 'is_administrative' => true]);
        $mrole->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.leave_approve'])->pluck('id'));
        $this->co->memberships()->create(['user_id' => $manager->id, 'role' => 'user', 'company_role_id' => $mrole->id]);
        $this->presenceEmployee('Boss', null, true, $manager);
        $this->assertNotContains('absence_justification', $types($this->actingAs($manager)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/decisions')->assertOk()));
    }
}
