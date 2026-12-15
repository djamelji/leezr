<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Company\RBAC\MemberAccessAdjustments;
use App\Company\RBAC\MembershipPermissionAdjustment;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * MF-5 — individual exceptions inside the company RBAC engine : effective = role + active grants − active
 * restrictions (restriction wins), temporary grants end at their date on the server, delegation limits, no admin
 * right to an operational role, tenant isolation, never on the owner nor on oneself ; every reader of permissions
 * (API check, menus, client list) sees the same result.
 */
class Mf5MemberAccessAdjustmentsTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    private User $admin;

    private User $agentUser;

    private Membership $agentM;

    private Membership $adminM;

    private CompanyRole $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->company = Company::create(['name' => 'MF5 access', 'slug' => 'mf5-access-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        $gestion = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'gestion', 'name' => 'Gestion', 'is_administrative' => true]);
        $gestion->syncPermissionsSafe(CompanyPermission::whereIn('key', ['members.view', 'members.manage', 'roles.view', 'documents.view'])->pluck('id')->all());
        $this->admin = User::factory()->create();
        $this->adminM = $this->company->memberships()->create(['user_id' => $this->admin->id, 'role' => 'user', 'company_role_id' => $gestion->id]);

        $this->agent = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'agent', 'name' => 'Agent', 'is_administrative' => false]);
        $this->agent->syncPermissionsSafe(CompanyPermission::whereIn('key', ['members.view'])->pluck('id')->all());
        $this->agentUser = User::factory()->create();
        $this->agentM = $this->company->memberships()->create(['user_id' => $this->agentUser->id, 'role' => 'user', 'company_role_id' => $this->agent->id]);
    }

    private function as(User $u)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    private function can(User $u, string $key): bool
    {
        return $u->fresh()->hasCompanyPermission($this->company, $key);
    }

    public function test_grant_and_restrict_change_every_reader_and_restriction_wins(): void
    {
        $this->assertFalse($this->can($this->agentUser, 'documents.view'));
        $this->as($this->admin)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'documents.view', 'effect' => 'grant'])->assertOk();
        $this->assertTrue($this->can($this->agentUser, 'documents.view'), 'API check');
        $this->assertContains('documents.view', $this->agentM->fresh()->effectivePermissionKeys(), 'menus and client list');
        $this->assertFalse($this->can($this->agentUser, 'roles.view'), 'nothing else is opened');

        $this->as($this->admin)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'members.view', 'effect' => 'restrict'])->assertOk();
        $this->assertFalse($this->can($this->agentUser, 'members.view'), 'a restriction removes a role right for this member only');
        $other = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $other->id, 'role' => 'user', 'company_role_id' => $this->agent->id]);
        $this->assertTrue($this->can($other, 'members.view'), 'the role and its other members are untouched');
        $this->assertSame(['members.view'], $this->agent->fresh()->permissions()->pluck('key')->all());

        $sheet = $this->as($this->admin)->getJson("/api/company/members/{$this->agentM->id}/access")->assertOk()->json();
        $rows = collect($sheet['permissions'])->keyBy('key');
        $this->assertTrue($rows['members.view']['from_role']);
        $this->assertFalse($rows['members.view']['held']);
        $this->assertSame('restrict', $rows['members.view']['adjustment']['effect']);
        $this->assertSame('grant', $rows['documents.view']['adjustment']['effect']);

        // back to the role : the exception is revoked, kept in history
        $this->as($this->admin)->deleteJson("/api/company/members/{$this->agentM->id}/access/{$rows['members.view']['adjustment']['id']}")->assertOk();
        $this->assertTrue($this->can($this->agentUser, 'members.view'));
        $this->assertSame(2, MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $this->agentM->id)->count());
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->company->id, 'action' => 'member.access_grant']);
    }

    public function test_a_temporary_grant_ends_on_the_server_at_its_date_then_is_announced_once(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->as($this->admin)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'documents.view', 'effect' => 'grant', 'until' => now()->addHour()->toIso8601String(), 'reason' => 'Remplacement'])->assertOk();
        $this->assertTrue($this->can($this->agentUser, 'documents.view'));
        $this->travel(61)->minutes();
        $this->assertFalse($this->can($this->agentUser, 'documents.view'), 'no job needed : the end date is checked at every check');
        $this->assertSame(1, app(MemberAccessAdjustments::class)->announceExpired());
        $this->assertSame(0, app(MemberAccessAdjustments::class)->announceExpired(), 'announced once');
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->company->id, 'action' => 'member.access_expired']);
        $this->as($this->admin)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'documents.view', 'effect' => 'grant', 'until' => now()->subMinute()->toIso8601String()])->assertUnprocessable();
    }

    public function test_an_individual_grant_never_bypasses_a_module_pending_confirmation_nor_widens_without_confirmation(): void
    {
        // a right awaiting confirmation in its module's assistant (for any role) is not opened by an individual grant
        \App\Core\Modules\Setup\CompanyModuleSetup::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'core.documents'],
            ['pending_access' => [(string) $this->adminM->company_role_id => ['documents.view']]]);
        $this->as($this->owner)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'documents.view', 'effect' => 'grant'])->assertOk();
        $this->assertFalse($this->can($this->agentUser, 'documents.view'), 'pending confirmation wins over an individual grant');

        // a company-wide perimeter needs an explicit confirmation
        $this->as($this->owner)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'workforce.view_all', 'effect' => 'grant'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_company_wide');
        $this->as($this->owner)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'workforce.view_all', 'effect' => 'grant', 'confirm_company_wide' => true])->assertOk();
    }

    public function test_limits_delegation_admin_rights_owner_self_and_tenant(): void
    {
        // beyond the actor's rights (the admin does not hold workforce.manage)
        $this->as($this->admin)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'roles.manage', 'effect' => 'grant'])->assertUnprocessable();
        // the company's structure never goes to an operational role, even from the owner ...
        $adminKey = 'roles.manage';
        $this->as($this->owner)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => $adminKey, 'effect' => 'grant'])->assertUnprocessable();
        // ... but a delegable sensitive responsibility does (a driver managing his team's documents), team perimeter kept
        $this->as($this->owner)->postJson("/api/company/members/{$this->agentM->id}/access", ['permission' => 'documents.manage', 'effect' => 'grant'])->assertOk();
        $this->assertTrue($this->can($this->agentUser, 'documents.manage'));
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'member.access_grant', 'severity' => 'warning']);
        $this->assertFalse($this->agentM->fresh()->isAdmin(), 'a responsibility, not administrator status');
        // and a stored grant of one would not be honoured
        MembershipPermissionAdjustment::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'membership_id' => $this->agentM->id, 'permission_key' => $adminKey, 'effect' => 'grant']);
        $this->assertFalse($this->can($this->agentUser, $adminKey));
        // never on the owner, never on oneself
        $ownerM = Membership::where('company_id', $this->company->id)->where('user_id', $this->owner->id)->first();
        $this->as($this->admin)->postJson("/api/company/members/{$ownerM->id}/access", ['permission' => 'documents.view', 'effect' => 'restrict'])->assertUnprocessable();
        $this->as($this->admin)->postJson("/api/company/members/{$this->adminM->id}/access", ['permission' => 'documents.view', 'effect' => 'restrict'])->assertUnprocessable();
        // an operational member cannot reach the endpoint ; another company's member is not found
        $this->as($this->agentUser)->getJson("/api/company/members/{$this->agentM->id}/access")->assertForbidden();
        $other = Company::create(['name' => 'MF5 other', 'slug' => 'mf5-other-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $foreignRole = CompanyRole::create(['company_id' => $other->id, 'key' => 'agent', 'name' => 'Agent', 'is_administrative' => false]);
        $foreign = $other->memberships()->create(['user_id' => User::factory()->create()->id, 'role' => 'user', 'company_role_id' => $foreignRole->id]);
        $this->as($this->admin)->getJson("/api/company/members/{$foreign->id}/access")->assertNotFound();
    }
}
