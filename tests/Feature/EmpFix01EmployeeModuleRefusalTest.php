<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Http\Middleware\EnsureModuleActive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * EMP-FIX-01 — no predictable 403 on the employee's « Aujourd'hui », and no refusal telling someone to do what they cannot.
 *  E1 : « Mon espace » exposes `work_incidents` (active HR record + Incidents module) ; the screen mounts the section only then.
 *  E2 : the refusal of an inactive module is worded for its reader (activate it in Réglages only for who can manage features).
 *  The server protection is unchanged : the self route still answers 403 when the module is off, whatever the client does.
 */
class EmpFix01EmployeeModuleRefusalTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private User $worker;

    private User $featureAdmin;

    private Employee $workerEmployee;

    private function scene(): void
    {
        $this->presenceCompany(); // Workforce + Planning active ; Incidents NOT active
        $this->worker = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->worker->id, 'role' => 'user', 'company_role_id' => $this->role('staff', [])->id]);
        $this->workerEmployee = $this->presenceEmployee('Sal', null, true, $this->worker);
        $this->featureAdmin = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->featureAdmin->id, 'role' => 'user', 'company_role_id' => $this->role('features', ['modules.manage'], true)->id]);
        $this->assertFalse(ModuleGate::isActive($this->co, 'workforce_incidents'), 'precondition : Incidents is off');
    }

    private function role(string $key, array $perms, bool $admin = false): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    private function activateIncidents(): void
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents']]);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_incidents'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        $this->assertTrue(ModuleGate::isActive($this->co, 'workforce_incidents'));
    }

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function capability(User $u): bool
    {
        return $this->api($u)->getJson('/api/profile/space')->assertOk()->json('capabilities.work_incidents');
    }

    public function test_work_incidents_capability_follows_the_module_and_the_active_hr_record(): void
    {
        $this->scene();
        $this->assertFalse($this->capability($this->worker), 'module off : the section is not offered');
        $this->assertFalse($this->capability($this->featureAdmin), 'no HR record : nothing of her own');

        $this->activateIncidents();
        $this->assertTrue($this->capability($this->worker), 'module on + active employee : offered');
        $this->assertFalse($this->capability($this->featureAdmin), 'a permission never grants self-service (ownership only)');
        $this->assertFalse($this->capability($this->owner), 'the owner has no HR record here');

        $this->workerEmployee->update(['status' => Employee::STATUS_TERMINATED]);
        $this->assertFalse($this->capability($this->worker), 'a former employee has no live incidents section');
    }

    public function test_the_self_route_still_refuses_when_the_module_is_off_and_answers_when_on(): void
    {
        $this->scene();
        // the frontend no longer calls it : the backend authorization stays the protection
        $off = $this->api($this->worker)->getJson('/api/workforce/me/work-incidents')->assertForbidden()->assertJsonPath('code', 'module_inactive');
        $this->assertSame(__('modules.inactive_for_member'), $off->json('message'));
        $this->api($this->worker)->postJson('/api/workforce/me/work-incidents/1/observations', ['text' => 'x'])->assertForbidden();
        $this->api($this->worker)->getJson('/api/workforce/me/work-incidents/1/documents/1')->assertForbidden();

        $this->activateIncidents();
        $this->api($this->worker)->getJson('/api/workforce/me/work-incidents')->assertOk()->assertJsonPath('incidents', []);
    }

    public function test_the_inactive_module_refusal_is_worded_for_its_reader(): void
    {
        $this->scene();
        foreach (['fr', 'en'] as $l) {
            $this->assertNotSame('modules.inactive_for_member', trans('modules.inactive_for_member', [], $l));
            $this->assertStringNotContainsString('›', trans('modules.inactive_for_member', [], $l), 'no settings path for who cannot open it');
        }
        $member = __('modules.inactive_for_member');
        $admin = __('modules.inactive_for_company');
        $this->assertNotSame($member, $admin);

        // company.access:use-module — an employee, a feature manager, the owner
        $this->assertSame($member, $this->api($this->worker)->getJson('/api/workforce/me/work-incidents')->assertForbidden()->json('message'));
        $this->assertSame($admin, $this->api($this->featureAdmin)->getJson('/api/workforce/me/work-incidents')->assertForbidden()->json('message'));
        $this->assertSame($admin, $this->api($this->owner)->getJson('/api/workforce/me/work-incidents')->assertForbidden()->json('message'));

        // other refusals keep their own wording and no module code
        $perm = $this->api($this->worker)->putJson('/api/modules/workforce_incidents/enable')->assertForbidden();
        $this->assertSame(__('access.permission_required'), $perm->json('message'));
        $this->assertNull($perm->json('code'));

        // module.active (company scope) — same rule, same code
        $mw = new EnsureModuleActive;
        foreach ([[$this->worker, $member], [$this->featureAdmin, $admin], [null, $member]] as [$user, $expected]) {
            $request = Request::create('/x', 'GET');
            $request->attributes->set('company', $this->co);
            $request->setUserResolver(fn () => $user);
            $response = $mw->handle($request, fn () => response('passed'), 'workforce_incidents');
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame($expected, $response->getData(true)['message']);
            $this->assertSame('module_inactive', $response->getData(true)['code']);
        }
        $this->activateIncidents();
        $request = Request::create('/x', 'GET');
        $request->attributes->set('company', $this->co);
        $this->assertSame('passed', $mw->handle($request, fn () => response('passed'), 'workforce_incidents')->getContent());
    }
}
