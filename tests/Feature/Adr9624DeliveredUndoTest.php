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
 * ADR-962.4 (B5) — « delivered » can be taken back by the assigned driver for a few minutes, never after, never by another.
 */
class Adr9624DeliveredUndoTest extends TestCase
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
        $c = Company::create(['name' => "D962 $tag", 'slug' => 'd962-'.strtolower($tag).'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro']);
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

    public function test_the_driver_takes_back_a_delivered_mark_within_the_window_only(): void
    {
        [$c] = $this->company('U', ['logistics_shipments']);
        $driver = $this->member($c, ['shipments.view_own', 'shipments.manage_status']);
        $other = $this->member($c, ['shipments.view_own', 'shipments.manage_status']);
        $s = $this->shipment($c, $driver->id, Shipment::STATUS_IN_TRANSIT);

        $this->as($driver, $c)->putJson("/api/my-deliveries/{$s->id}/status", ['status' => 'delivered'])->assertOk();
        $this->assertSame(Shipment::STATUS_DELIVERED, $s->fresh()->status);

        // another driver cannot take it back (not assigned → not found)
        $this->as($other, $c)->postJson("/api/my-deliveries/{$s->id}/undo-delivered")->assertNotFound();
        $this->assertSame(Shipment::STATUS_DELIVERED, $s->fresh()->status);

        $this->as($driver, $c)->postJson("/api/my-deliveries/{$s->id}/undo-delivered")->assertOk()->assertJsonPath('shipment.status', 'in_transit');
        $this->assertSame(Shipment::STATUS_IN_TRANSIT, $s->fresh()->status);

        // the delivered mark and its taking back both stay in the company audit trail
        $actions = \App\Core\Audit\CompanyAuditLog::where('company_id', $c->id)->where('target_id', (string) $s->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['shipment.status_changed', 'shipment.delivered_undone'], $actions);

        // a second undo on a shipment that is no longer delivered is refused
        $this->as($driver, $c)->postJson("/api/my-deliveries/{$s->id}/undo-delivered")->assertStatus(422);

        // after the window the mark is final
        $this->as($driver, $c)->putJson("/api/my-deliveries/{$s->id}/status", ['status' => 'delivered'])->assertOk();
        $this->travel(11)->minutes();
        $this->as($driver, $c)->postJson("/api/my-deliveries/{$s->id}/undo-delivered")->assertStatus(422);
        $this->assertSame(Shipment::STATUS_DELIVERED, $s->fresh()->status);
    }

    public function test_without_status_permission_nothing_can_be_taken_back(): void
    {
        [$c] = $this->company('V', ['logistics_shipments']);
        $viewer = $this->member($c, ['shipments.view_own']);
        $s = $this->shipment($c, $viewer->id, Shipment::STATUS_DELIVERED);

        $this->as($viewer, $c)->postJson("/api/my-deliveries/{$s->id}/undo-delivered")->assertForbidden();
        $this->assertSame(Shipment::STATUS_DELIVERED, $s->fresh()->status);
    }
}
