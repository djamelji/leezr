<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Live\DomainEvent;
use App\Core\Live\LiveAudience;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/** ADR-884 — a client joins only the permission channels that exist; an unlisted permission audience is still delivered. */
class Adr884LiveChannelsTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['broadcasting.default' => 'null']);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->c = Company::create(['name' => 'LC', 'slug' => 'lc-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->c);
        $this->setUpCompanyRbac($this->c);
    }

    private function member(array $perms): User
    {
        $role = CompanyRole::create(['company_id' => $this->c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    public function test_config_lists_only_existing_permission_channels_the_member_holds(): void
    {
        $owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $cfg = $this->actingAs($owner)->withHeaders(['X-Company-Id' => $this->c->id])->getJson('/api/live/config')->assertOk()->json();
        $this->assertSame(LiveAudience::BROADCAST_PERMISSIONS, $cfg['permission_channels'], 'the owner joins the few channels that exist, not one per permission');

        $this->flushHeaders();
        $plain = $this->member(['workforce.view']);
        $cfg = $this->actingAs($plain)->withHeaders(['X-Company-Id' => $this->c->id])->getJson('/api/live/config')->assertOk()->json();
        $this->assertSame(['workforce.view'], $cfg['permission_channels']);
    }

    public function test_an_unlisted_permission_audience_goes_to_the_user_channels_of_its_holders(): void
    {
        $holder = $this->member(['workforce.planning_view']);
        $other = $this->member(['workforce.view']);
        $e = new DomainEvent(['company_id' => $this->c->id, 'audience' => ['permission' => 'workforce.planning_view']]);

        $channels = app(LiveAudience::class)->channels($e);
        $this->assertContains("user.{$holder->id}", $channels);
        $this->assertNotContains("user.{$other->id}", $channels);

        $listed = new DomainEvent(['company_id' => $this->c->id, 'audience' => ['permission' => 'workforce.view']]);
        $this->assertSame(["company.{$this->c->id}.p.workforce_view"], app(LiveAudience::class)->channels($listed));
    }
}
