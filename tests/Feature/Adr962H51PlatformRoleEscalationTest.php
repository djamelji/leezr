<?php

namespace Tests\Feature;

use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.39 (H5.1, P-036) — a Platform user is not a super admin by default : managing team members
 * (`manage_platform_users`) does not let anyone hand out roles they could not otherwise grant.
 */
class Adr962H51PlatformRoleEscalationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function userWith(array $permissionKeys): PlatformUser
    {
        $role = PlatformRole::create(['key' => 'r_'.uniqid(), 'name' => 'R']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $permissionKeys)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => 'P', 'last_name' => 'U', 'email' => uniqid().'@t.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function superAdminRoleId(): int
    {
        return PlatformRole::where('key', 'super_admin')->value('id');
    }

    public function test_member_manager_cannot_make_himself_super_admin(): void
    {
        $actor = $this->userWith(['manage_platform_users']);
        $this->actingAs($actor, 'platform')
            ->putJson("/api/platform/platform-users/{$actor->id}", ['roles' => [$this->superAdminRoleId()]])
            ->assertForbidden();
        $this->assertFalse($actor->fresh()->hasRole('super_admin'));
    }

    public function test_member_manager_cannot_create_a_super_admin(): void
    {
        $actor = $this->userWith(['manage_platform_users']);
        $this->actingAs($actor, 'platform')
            ->postJson('/api/platform/platform-users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 'x'.uniqid().'@t.com', 'password' => 'P@ssw0rd!Strong123', 'password_confirmation' => 'P@ssw0rd!Strong123', 'roles' => [$this->superAdminRoleId()]])
            ->assertForbidden();
        $this->assertSame(0, PlatformUser::where('email', 'like', 'x%@t.com')->count());
    }

    public function test_member_manager_without_manage_roles_cannot_change_roles_but_can_edit_the_rest(): void
    {
        $actor = $this->userWith(['manage_platform_users']);
        $target = $this->userWith([]);
        $other = PlatformRole::create(['key' => 'other_'.uniqid(), 'name' => 'Other']);
        $this->actingAs($actor, 'platform')
            ->putJson("/api/platform/platform-users/{$target->id}", ['roles' => [$other->id]])
            ->assertForbidden();
        $this->actingAs($actor, 'platform')
            ->putJson("/api/platform/platform-users/{$target->id}", ['first_name' => 'Renamed'])
            ->assertOk();
        $this->assertSame('Renamed', $target->fresh()->first_name);
    }

    public function test_role_manager_assigns_ordinary_roles_but_only_a_super_admin_grants_super_admin(): void
    {
        $actor = $this->userWith(['manage_platform_users', 'manage_roles']);
        $target = $this->userWith([]);
        $other = PlatformRole::create(['key' => 'other_'.uniqid(), 'name' => 'Other']);
        $this->actingAs($actor, 'platform')
            ->putJson("/api/platform/platform-users/{$target->id}", ['roles' => [$other->id]])
            ->assertOk();
        $this->actingAs($actor, 'platform')
            ->putJson("/api/platform/platform-users/{$target->id}", ['roles' => [$this->superAdminRoleId()]])
            ->assertForbidden();

        $super = $this->userWith([]);
        $super->roles()->attach($this->superAdminRoleId());
        $this->actingAs($super->fresh(), 'platform')
            ->putJson("/api/platform/platform-users/{$target->id}", ['roles' => [$this->superAdminRoleId()]])
            ->assertOk();
    }

    private function superAdmin(): PlatformUser
    {
        $u = $this->userWith([]);
        $u->roles()->attach($this->superAdminRoleId());

        return $u->fresh();
    }

    public function test_member_manager_cannot_take_over_or_delete_a_super_admin_account(): void
    {
        $actor = $this->userWith(['manage_platform_users']);
        $super = $this->superAdmin();
        $this->superAdmin(); // not the last one : the refusal is about rights, not the last-super rule
        $this->actingAs($actor, 'platform')->putJson("/api/platform/platform-users/{$super->id}", ['email' => 'mine'.uniqid().'@t.com'])->assertForbidden();
        $this->actingAs($actor, 'platform')->deleteJson("/api/platform/platform-users/{$super->id}")->assertForbidden();
        $this->assertNotNull($super->fresh());

        $member = $this->userWith([]);
        $this->actingAs($actor, 'platform')->putJson("/api/platform/platform-users/{$member->id}", ['email' => 'new'.uniqid().'@t.com'])->assertOk();
    }

    public function test_role_editor_never_raises_its_own_privileges(): void
    {
        $actor = $this->userWith(['manage_roles', 'view_companies']);
        $own = $actor->roles()->first();
        $billing = PlatformPermission::where('key', 'manage_billing')->value('id');
        $viewCompanies = PlatformPermission::where('key', 'view_companies')->value('id');

        $this->actingAs($actor, 'platform')->putJson("/api/platform/roles/{$own->id}", ['permissions' => [$billing]])->assertForbidden();
        $other = PlatformRole::create(['key' => 'other_'.uniqid(), 'name' => 'Other']);
        $this->actingAs($actor, 'platform')->putJson("/api/platform/roles/{$other->id}", ['permissions' => [$billing]])->assertForbidden();
        $this->actingAs($actor, 'platform')->putJson("/api/platform/roles/{$other->id}", ['permissions' => [$viewCompanies]])->assertOk();
        $this->actingAs($actor, 'platform')->postJson('/api/platform/roles', ['key' => 'super_admin', 'name' => 'X'])->assertStatus(422); // key unique anyway
        $this->actingAs($actor, 'platform')->putJson("/api/platform/roles/{$this->superAdminRoleId()}", ['key' => 'renamed'])->assertForbidden();
        $this->assertFalse($actor->fresh()->hasPermission('manage_billing'));
    }

    public function test_the_last_super_admin_stays_and_role_changes_are_audited(): void
    {
        $super = $this->superAdmin();
        foreach (PlatformUser::whereKeyNot($super->id)->get() as $u) {
            $u->roles()->detach($this->superAdminRoleId());
        }
        $other = PlatformRole::create(['key' => 'other_'.uniqid(), 'name' => 'Other']);
        $this->actingAs($super, 'platform')->putJson("/api/platform/platform-users/{$super->id}", ['roles' => [$other->id]])->assertStatus(409);
        $this->actingAs($super, 'platform')->deleteJson("/api/platform/platform-users/{$super->id}")->assertStatus(409);
        $this->assertTrue($super->fresh()->hasRole('super_admin'));

        $target = $this->userWith([]);
        $this->actingAs($super, 'platform')->putJson("/api/platform/platform-users/{$target->id}", ['roles' => [$other->id]])->assertOk();
        $log = \App\Core\Audit\PlatformAuditLog::where('target_type', 'platform_user')->where('target_id', (string) $target->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString($other->key, json_encode($log->getAttributes()));
    }
}
