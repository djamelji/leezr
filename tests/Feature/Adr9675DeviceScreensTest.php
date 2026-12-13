<?php

namespace Tests\Feature;

use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceLifecycle;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Modules\Platform\Devices\DevicesModule;
use App\Modules\Platform\Devices\DisplayShellApplication;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-967.5 (DM-3) — what the Platform › Devices screens and the /display shell rely on server side.
 */
class Adr9675DeviceScreensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function operator(array $permissions, bool $invited = false): PlatformUser
    {
        $op = PlatformUser::create(['first_name' => 'Op'.Str::random(3), 'last_name' => 'Dev', 'email' => Str::lower(Str::random(8)).'@platform.test',
            'password' => $invited ? null : 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $permissions)->pluck('id')->all());
        $op->roles()->attach($role);

        return $op;
    }

    public function test_the_display_shell_is_the_registered_application_and_asks_no_capability(): void
    {
        $this->assertContains(DisplayShellApplication::class, config('devices.applications'));
        $app = app(DeviceApplicationRegistry::class)->get('display_shell');
        $this->assertSame([], $app->capabilities(), 'intrinsic capabilities only : the shell reads nothing but its own state');
        $this->assertSame(['platform'], $app->ownerScopes());
        $this->assertSame([], $app->configRules(), 'no remote configuration before DM-4');
    }

    public function test_applications_list_is_the_closed_registry_for_managers_only(): void
    {
        $manager = $this->operator(['view_devices', 'manage_devices']);
        $res = $this->actingAs($manager, 'platform')->getJson('/api/platform/devices/applications')->assertOk();
        $this->assertSame(['display_shell', 'live_cockpit'], array_column($res->json('applications'), 'key')); // ADR-967.8 : the Live Cockpit screen

        config(['devices.applications' => [DisplayShellApplication::class, \Tests\Fixtures\Devices\ScreenApplication::class]]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        $screen = collect($this->actingAs($manager, 'platform')->getJson('/api/platform/devices/applications')->json('applications'))->firstWhere('key', 'screen');
        $this->assertSame([['key' => 'screen.finance', 'label' => 'Finance', 'permission' => 'view_billing', 'group' => null, 'requires' => []],
            ['key' => 'screen.health', 'label' => 'Health', 'permission' => 'view_system_health', 'group' => null, 'requires' => []]], $screen['capabilities']); // group : optional (ADR-967.8)

        $reader = $this->operator(['view_devices']);
        $this->actingAs($reader, 'platform')->getJson('/api/platform/devices/applications')->assertForbidden();
        $this->actingAs($reader, 'platform')->getJson('/api/platform/devices/operators')->assertForbidden();
    }

    public function test_transfer_candidates_are_active_operators_holding_manage_devices(): void
    {
        $manager = $this->operator(['view_devices', 'manage_devices']);
        $other = $this->operator(['view_devices', 'manage_devices']);
        $reader = $this->operator(['view_devices']);
        $invited = $this->operator(['view_devices', 'manage_devices'], invited: true);

        $ids = array_column($this->actingAs($manager, 'platform')->getJson('/api/platform/devices/operators')->assertOk()->json('operators'), 'id');
        $this->assertContains($manager->id, $ids);
        $this->assertContains($other->id, $ids);
        $this->assertNotContains($reader->id, $ids, 'a reader cannot take responsibility for a device');
        $this->assertNotContains($invited->id, $ids, 'an invited operator covers nothing');
    }

    public function test_device_sheet_carries_its_trail_and_responsible_and_never_a_secret(): void
    {
        $manager = $this->operator(['view_devices', 'manage_devices']);
        $device = Device::create(['owner_scope' => 'platform', 'name' => 'Écran hall', 'kind' => 'web', 'auth_mode' => 'browser_cookie',
            'status' => DeviceStatus::ACTIVE, 'application_key' => 'display_shell', 'capabilities' => ['device.config.read', 'device.heartbeat'],
            'responsible_user_id' => $manager->id]);
        app(DeviceLifecycle::class)->suspend($device, 'maintenance', DeviceActor::operator($manager->id));

        $res = $this->actingAs($manager, 'platform')->getJson('/api/platform/devices/'.$device->public_id)->assertOk();
        $this->assertSame($manager->id, $res->json('responsible.id'));
        $this->assertSame(['device.suspended'], array_column($res->json('audit'), 'action'));
        $this->assertSame(['status' => 'suspended'], $res->json('audit.0.after'));
        $body = json_encode($res->json());
        foreach (['token_hash', 'user_code_hash', 'device_code', 'refresh_token', 'ip_address', 'user_agent'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $reader = $this->operator(['view_devices']);
        $this->actingAs($reader, 'platform')->getJson('/api/platform/devices/'.$device->public_id)->assertOk();
    }

    public function test_navigation_entry_and_route_names(): void
    {
        $caps = DevicesModule::manifest()->capabilities;
        // LC-1.3 (ADR-967.9) : the Device Manager offers the single Platform › Live Cockpit entry
        $this->assertSame(['view_devices', 'manage_devices', 'view_live_cockpit'], $caps->navItems[0]['anyPermission']);
        $this->assertSame(['platform-live-cockpit-overview', 'platform-live-cockpit-devices', 'platform-live-cockpit-devices-id', 'platform-live-cockpit-devices-id-content', 'platform-live-cockpit-devices-pair'], $caps->routeNames);
        foreach (['platform/live-cockpit/overview.vue', 'platform/live-cockpit/devices/index.vue', 'platform/live-cockpit/devices/[id]/index.vue', 'platform/live-cockpit/devices/[id]/content.vue', 'platform/live-cockpit/devices/pair.vue', 'display.vue'] as $page) {
            $this->assertFileExists(resource_path('js/pages/'.$page));
        }
        $display = file_get_contents(resource_path('js/pages/display.vue'));
        // the access token lives in memory only : storage holds at most the leader lease (fallback without Web Locks)
        $this->assertStringNotContainsString('sessionStorage', $display);
        preg_match_all('/localStorage\.setItem\(([^,]+),/', $display, $writes);
        $this->assertSame(['LEASE_KEY'], array_values(array_unique(array_map('trim', $writes[1]))));
        $this->assertStringContainsString("navigator.locks.request(LEADER", $display, 'one active tab per browser (leader election)');
    }
}
