<?php

namespace Tests\Feature;

use App\Company\RBAC\CapabilityAccessService;
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Models\Company;
use App\Core\Models\Shipment;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-962.7 (H2) — the owner's start-up list ends on real work declared by the active modules (first person, first
 * shipment), without padding nor a push to buy ; a first use is ticked once done.
 */
class Adr9627FirstUseOnboardingTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function company(string $tag, array $modules, bool $testActivation = true): array
    {
        Jobdomain::where('key', 'logistique')->update(['default_modules' => $modules]);
        $c = Company::create(['name' => "D9627 $tag", 'slug' => 'd9627-'.strtolower($tag).'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro']);
        if ($testActivation) {
            $this->activateCompanyModules($c);
        }
        foreach ($modules as $m) {
            CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($c);
        $owner = User::factory()->create();
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);

        return [$c, $owner];
    }

    private function as(User $u, Company $c)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id]);
    }

    private function member(Company $c, array $perms, bool $admin = false): User
    {
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R', 'is_administrative' => $admin]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function shipment(Company $c, ?int $assignee, string $status = Shipment::STATUS_PLANNED): Shipment
    {
        $creator = $c->memberships()->where('role', 'owner')->value('user_id');

        return Shipment::withoutGlobalScopes()->create(['company_id' => $c->id, 'created_by_user_id' => $creator, 'assigned_to_user_id' => $assignee,
            'reference' => 'S-'.uniqid(), 'status' => $status]);
    }

    public function test_an_active_module_brings_its_first_use_and_it_is_ticked_once_done(): void
    {
        [$c, $owner] = $this->company('F', ['logistics_shipments']);

        $steps = collect($this->as($owner, $c)->getJson('/api/dashboard/onboarding')->assertOk()->json('steps'))->keyBy('key');
        $this->assertTrue($steps->has('first_shipment'));
        $this->assertFalse($steps['first_shipment']['completed']);
        $this->assertSame(['name' => 'company-shipments-create'], $steps['first_shipment']['to']);
        $this->assertFalse($steps->has('account_created'));
        $this->assertFalse($steps->has('activate_module'));
        $this->assertFalse($steps->has('invite_member'), 'a module first use replaces the generic chores');

        $this->shipment($c, null);
        $steps = collect($this->as($owner, $c)->getJson('/api/dashboard/onboarding')->json('steps'))->keyBy('key');
        $this->assertTrue($steps['first_shipment']['completed']);
    }

    public function test_without_any_first_use_the_generic_steps_remain(): void
    {
        [$c, $owner] = $this->company('G', []);

        $keys = collect($this->as($owner, $c)->getJson('/api/dashboard/onboarding')->assertOk()->json('steps'))->pluck('key')->all();
        $this->assertContains('invite_member', $keys);
        $this->assertContains('first_document', $keys);
        $this->assertNotContains('first_shipment', $keys);
    }
}
