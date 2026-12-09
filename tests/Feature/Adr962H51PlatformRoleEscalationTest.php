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
}
