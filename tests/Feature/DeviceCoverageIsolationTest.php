<?php

namespace Tests\Feature;

use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceCoverage;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Core\Modules\ModuleRegistry;
use App\Core\Security\SecurityAlert;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication as App;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Mission 2, P0 (ChatGPT) — a right withdrawn from a device's responsible operator stops ONLY the devices holding a
 * capability guarded by that right ; the others keep authenticating and rotating their refresh tokens, again and again.
 *
 * Root cause of the intermittent ADR-967.8 recipe failure (scenario 6) : the « unaffected » phone held
 * `trials.in_progress`, which is guarded by view_billing (CommercialMetrics) — it WAS concerned. The per-request
 * coverage check (DeviceBearerAuthenticator → DeviceCoverage::deviceStillValid) refused it at its next request and its
 * refresh was refused as invalid (no reuse, no suspension) : the recipe passed only when its assertion ran before the
 * phone's next polling request. Nothing is relaxed here : the dependent device is still refused, the independent one
 * never is, and no refresh-reuse alert is ever raised by a permission change.
 */
class DeviceCoverageIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        $this->g2fa = new Google2FA;
        Cache::flush();
    }

    private PlatformRole $role;

    private function operator(): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Cover', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $this->role = PlatformRole::create(['key' => 'role_'.Str::lower(Str::random(6)), 'name' => 'Role '.Str::random(4)]);
        $this->role->permissions()->sync(PlatformPermission::whereIn('key', ['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies'])->pluck('id')->all());
        $u->roles()->attach($this->role);
        $svc = app(TwoFactorService::class);
        $svc->enable($u);
        $svc->confirm($u, $this->g2fa->getCurrentOtp($this->secret($u)));

        return $u;
    }

    private function secret(PlatformUser $u): string
    {
        return TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)->first()->secret;
    }

    private function otp(PlatformUser $u): string
    {
        TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)
            ->update(['last_totp_timestep' => intdiv(time(), 30) - 2]);

        return $this->g2fa->getCurrentOtp($this->secret($u));
    }

    /** @return array{device: Device, access: string, refresh: string} a native screen granted $metrics */
    private function paired(PlatformUser $op, array $metrics): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Screen', 'app_version' => '1.0.0']])->assertOk()->json();
        app('auth')->forgetGuards();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Ecran '.Str::random(4), 'application_key' => App::KEY,
            'capabilities' => array_map(fn ($k) => App::PREFIX.$k, $metrics), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        app('auth')->forgetGuards();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();

        return ['device' => Device::where('public_id', $tokens['device']['id'])->first(), 'access' => $tokens['access_token'], 'refresh' => $tokens['refresh_token']];
    }

    private function metrics(string $access): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->flushHeaders()->withHeaders(['Authorization' => "Bearer $access"])->getJson('/api/device/cockpit/metrics');
    }

    private function rotate(string $refresh): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->flushHeaders()->postJson('/api/device/token/refresh', ['refresh_token' => $refresh]);
    }

    public function test_a_withdrawn_right_stops_only_the_devices_whose_capabilities_need_it(): void
    {
        $op = $this->operator();
        $independent = $this->paired($op, ['companies.active', 'companies.by_status']);   // view_companies only
        $recipePhone = $this->paired($op, ['companies.active', 'trials.in_progress']);     // trials.in_progress ← view_billing
        $wall = $this->paired($op, ['companies.total', 'billing.mrr']);
        foreach ([$independent, $recipePhone, $wall] as $s) {
            $this->metrics($s['access'])->assertOk();
        }

        // the recipe's way : the right removed from the role directly (no RBAC event, the per-request check alone)
        $this->role->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        Cache::flush();

        // the independent screen : authenticated and rotating, again and again (each new refresh token used once)
        $refresh = $independent['refresh'];
        for ($i = 0; $i < 20; $i++) {
            $this->travel(1)->minutes();
            $r = $this->rotate($refresh)->assertOk()->json();
            $this->assertNotSame($refresh, $r['refresh_token']);
            $refresh = $r['refresh_token'];
            $this->metrics($r['access_token'])->assertOk();
        }

        // the screens holding a billing capability : refused at their next request, refresh invalid — never a reuse,
        // never a suspension by the per-request check, never an alert
        foreach ([$recipePhone, $wall] as $s) {
            $this->metrics($s['access'])->assertUnauthorized();
            $this->rotate($s['refresh'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
            $this->assertSame(DeviceStatus::ACTIVE, $s['device']->fresh()->status);
        }
        $this->assertSame(0, SecurityAlert::where('alert_type', 'device.refresh_reuse')->count());

        // the proactive re-evaluation (an RBAC change through the product) suspends exactly the uncovered ones
        $this->assertSame(2, app(DeviceCoverage::class)->afterRbacChange());
        $this->assertSame(DeviceStatus::ACTIVE, $independent['device']->fresh()->status);
        $this->assertSame(DeviceStatus::SUSPENDED, $recipePhone['device']->fresh()->status);
        $this->assertSame(DeviceStatus::SUSPENDED, $wall['device']->fresh()->status);
        $this->rotate($refresh)->assertOk(); // the independent screen still rotates afterwards
        $this->assertSame(0, SecurityAlert::where('alert_type', 'device.refresh_reuse')->count());
    }

    public function test_the_lc12_phone_grant_of_the_recipe_is_really_independent_of_view_billing(): void
    {
        // the recipe's phone is now granted two view_companies metrics : a withdrawal of view_billing must never reach it
        $caps = app(DeviceApplicationRegistry::class)->get(App::KEY)->capabilities();
        foreach (['companies.active', 'companies.by_status'] as $k) {
            $this->assertSame('view_companies', $caps[App::PREFIX.$k]['permission'], $k);
        }
        $this->assertSame('view_billing', $caps[App::PREFIX.'trials.in_progress']['permission']); // the former, dependent grant
    }
}
