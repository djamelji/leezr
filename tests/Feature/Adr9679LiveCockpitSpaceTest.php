<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Audit\PlatformAuditLog;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\Models\Device;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Navigation\NavBuilder;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * ADR-967.9 (LC-1.3) — the single Platform › Live Cockpit space : one menu entry offered by the Device Manager (so a
 * switched-off Live Cockpit never makes a device unmanageable) with a fallback entry when the Device Manager is off ;
 * each section keeps its own permissions ; an installed screen changes APPLICATION without re-pairing (fresh second
 * factor, audited, same credentials) ; desired vs. confirmed configuration ; canonical pairing address.
 */
class Adr9679LiveCockpitSpaceTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        config(['devices.web_origins' => ['https://leezr-lc.test']]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        $this->g2fa = new Google2FA;
        Cache::flush();
    }

    private function operator(array $perms): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Space', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => 'role_'.Str::lower(Str::random(6)), 'name' => 'Role '.Str::random(4)]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);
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

    /** Pair a screen for $application : [device, access token, pair/start payload]. */
    private function screen(PlatformUser $op, string $application, array $capabilities = []): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Android tablet', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Tablette '.Str::random(3), 'application_key' => $application,
            'capabilities' => $capabilities, 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token'], $started];
    }

    private function asDevice(string $access): static
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"]);
    }

    private function navKeys(?array $permissions = null): array
    {
        ModuleRegistry::clearCache();

        return NavBuilder::leafKeys(NavBuilder::forAdmin($permissions));
    }

    private function moduleOff(string $key): void
    {
        PlatformModule::where('key', $key)->update(['is_enabled_globally' => false]);
        ModuleRegistry::clearCache();
    }

    public function test_one_menu_entry_offered_by_the_device_manager_with_a_fallback_when_it_is_off(): void
    {
        $keys = $this->navKeys();
        $this->assertContains('liveCockpit', $keys, 'the single entry');
        $this->assertNotContains('liveCockpitMetrics', $keys, 'the fallback steps aside while the Device Manager is on');
        $this->assertNotContains('devices', $keys, 'no second « Devices » entry in System');

        $this->moduleOff('platform.live_cockpit');
        $this->assertContains('liveCockpit', $this->navKeys(), 'Live Cockpit off : devices stay manageable from the same entry');

        PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => true]);
        $this->moduleOff('platform.devices');
        $keys = $this->navKeys();
        $this->assertNotContains('liveCockpit', $keys);
        $this->assertContains('liveCockpitMetrics', $keys, 'Device Manager off : the metrics stay reachable');
    }

    public function test_the_entry_shows_with_any_section_right_and_each_section_keeps_its_own(): void
    {
        $this->assertContains('liveCockpit', $this->navKeys(['view_live_cockpit']));
        $this->assertContains('liveCockpit', $this->navKeys(['view_devices']));
        $this->assertNotContains('liveCockpit', $this->navKeys(['view_billing']));

        $metricsOnly = $this->operator(['view_live_cockpit']);
        $this->actingAs($metricsOnly, 'platform')->getJson('/api/platform/devices')->assertForbidden(); // the overview is no fleet right
        $this->actingAs($metricsOnly, 'platform')->getJson('/api/platform/cockpit/metrics')->assertOk();

        $fleetOnly = $this->operator(['view_devices']);
        $this->actingAs($fleetOnly, 'platform')->getJson('/api/platform/cockpit/metrics')->assertForbidden(); // nor a metrics right
        $this->actingAs($fleetOnly, 'platform')->getJson('/api/platform/devices')->assertOk();
    }

    public function test_an_installed_generic_screen_becomes_a_live_cockpit_screen_without_re_pairing(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies']);
        [$device, $access] = $this->screen($op, 'display_shell');
        $version = (int) $device->config_version;
        $this->asDevice($access)->getJson('/api/device/cockpit/metrics')->assertStatus(403); // not a cockpit screen yet

        $res = $this->actingAs($op, 'platform')->putJson("/api/platform/devices/{$device->public_id}/capabilities", [
            'application_key' => LiveCockpitDeviceApplication::KEY, 'capabilities' => ['cockpit.metric.companies.total'], 'code' => $this->otp($op),
        ])->assertOk();
        $this->assertSame('live_cockpit', $res->json('device.application'));
        $device->refresh();
        $this->assertSame('live_cockpit', $device->application_key);
        $this->assertSame($version + 1, (int) $device->config_version, 'the device learns it at its next heartbeat');

        // SAME credentials : the screen now reads its metrics, nobody touched it
        $this->asDevice($access)->getJson('/api/device/me')->assertOk()->assertJsonPath('device.application', 'live_cockpit');
        $this->asDevice($access)->getJson('/api/device/cockpit/metrics')->assertOk()->assertJsonPath('granted', ['companies.total']);

        $log = PlatformAuditLog::where('action', AuditAction::DEVICE_APPLICATION_CHANGED)->where('target_id', $device->public_id)->first();
        $this->assertNotNull($log, 'an application change is a distinct audited event');
        $this->assertSame('warning', $log->severity);
        $this->assertSame('display_shell', $log->diff_before['application']);
        $this->assertSame('live_cockpit', $log->diff_after['application']);
    }

    public function test_an_application_change_follows_the_approval_rules(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies']);
        [$device] = $this->screen($op, 'display_shell');
        $put = fn (PlatformUser $who, array $body) => $this->actingAs($who, 'platform')->putJson("/api/platform/devices/{$device->public_id}/capabilities", $body);

        $put($op, ['application_key' => 'unknown_app', 'capabilities' => [], 'code' => $this->otp($op)])->assertStatus(422);
        $put($op, ['application_key' => 'live_cockpit', 'capabilities' => []])->assertStatus(422); // no fresh second factor
        $reader = $this->operator(['view_devices']);
        $put($reader, ['application_key' => 'live_cockpit', 'capabilities' => [], 'code' => $this->otp($reader)])->assertForbidden();
        $this->assertSame('display_shell', $device->fresh()->application_key, 'nothing changed');

        // a metric the operator may not see is never granted with the application
        $put($op, ['application_key' => 'live_cockpit', 'capabilities' => ['cockpit.metric.billing.mrr'], 'code' => $this->otp($op)]);
        $this->assertNotContains('cockpit.metric.billing.mrr', $device->fresh()->capabilities ?? []);

        $op->roles()->first()->permissions()->syncWithoutDetaching(PlatformPermission::where('key', 'view_billing')->pluck('id')->all());
        app(\App\Core\Devices\DeviceLifecycle::class)->revoke($device->fresh(), 'test', \App\Core\Devices\DeviceActor::system());
        $put($op->fresh(), ['application_key' => 'live_cockpit', 'capabilities' => [], 'code' => $this->otp($op)])->assertStatus(422); // revoked
    }

    public function test_the_sheet_tells_the_desired_configuration_from_the_one_the_device_confirmed(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies']);
        [$device, $access] = $this->screen($op, LiveCockpitDeviceApplication::KEY, ['cockpit.metric.companies.total']);
        $this->asDevice($access)->postJson('/api/device/heartbeat', ['config_version' => (int) $device->config_version])->assertOk();
        $sheet = fn () => $this->actingAs($op, 'platform')->getJson("/api/platform/devices/{$device->public_id}")->json('device');
        $this->assertSame($sheet()['config_version'], $sheet()['applied_config_version']);

        // changed while the device is silent (offline) : pending
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/{$device->public_id}/capabilities", [
            'capabilities' => ['cockpit.metric.companies.total', 'cockpit.metric.companies.active'], 'code' => $this->otp($op),
        ])->assertOk();
        $s = $sheet();
        $this->assertGreaterThan($s['applied_config_version'], $s['config_version']);

        // reconnection : the heartbeat answers the new version ; once applied, the device confirms it
        $beat = $this->asDevice($access)->postJson('/api/device/heartbeat', [])->assertOk();
        $this->assertSame($s['config_version'], $beat->json('config_version'));
        $this->asDevice($access)->postJson('/api/device/heartbeat', ['config_version' => $beat->json('config_version')])->assertOk();
        $this->assertSame($sheet()['config_version'], $sheet()['applied_config_version']);
    }

    public function test_the_pairing_address_is_canonical_and_the_old_one_is_redirected_by_the_spa(): void
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'TV', 'app_version' => '1.0.0']])->assertOk()->json();
        $this->assertStringEndsWith('/platform/live-cockpit/devices/pair', $started['verification_uri']);
        // M-A (2026-12-14) : the code travels in the FRAGMENT — never sent by a browser, so in no access log nor Referer
        $this->assertSame($started['verification_uri'].'#'.rawurlencode($started['user_code']), $started['verification_uri_complete']);
        $this->assertStringNotContainsString('?', $started['verification_uri_complete'], 'clean URL : no query string');
        $this->assertStringNotContainsString('/pair/', $started['verification_uri_complete'], 'never a path segment any more');

        // the page carrying the code never sends anything to another site (same-origin : the SPA's own API calls keep the
        // Referer Sanctum needs to recognise the cookie session) ; other pages keep the default policy
        $code = $started['user_code'];
        $this->withoutVite(); // the SPA page's headers, not its built assets (CI builds none)
        $this->get('/platform/live-cockpit/devices/pair/'.$code)->assertOk()->assertHeader('Referrer-Policy', 'same-origin');
        $this->get('/platform/devices/pair?code='.$code)->assertOk()->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertNotSame('same-origin', $this->get('/platform/live-cockpit/overview')->assertOk()->headers->get('Referrer-Policy'));

        $routes = file_get_contents(resource_path('js/plugins/1.router/additional-routes.js'));
        foreach (["path: '/platform/devices'", "path: '/platform/devices/pair'", "path: '/platform/devices/:id'", "path: '/platform/live-cockpit'"] as $legacy) {
            $this->assertStringContainsString($legacy, $routes, 'printed QR codes and bookmarks keep working');
        }
        $this->assertStringContainsString('pairPath(to.query.code)', $routes, 'an old « ?code= » QR lands on the clean page');
        $link = file_get_contents(resource_path('js/modules/platform-admin/devices/pairingLink.js'));
        $this->assertStringContainsString('hash: `#${encodeURIComponent(code)}`', $link, '… with the code in the fragment only');
        $guards = file_get_contents(resource_path('js/plugins/1.router/guards.js'));
        $this->assertStringContainsString('rememberPairingCode(codeFromRoute(to))', $guards, 'signed out : the code waits in session storage');
        $this->assertStringContainsString("{ name: 'platform403', query: { reason: 'module', from: safeFrom(to) } }", $guards, 'a Platform refusal never records a pairing code in a query');
        $this->assertStringContainsString("{ name: 'platform403', query: { from: safeFrom(to) } }", $guards);
        $this->assertStringNotContainsString("name: 'platform403', query: { reason: 'module', from: to.fullPath", $guards);
        $this->assertStringContainsString('takePairingReturn()', file_get_contents(resource_path('js/pages/platform/login.vue')));
        $this->assertStringContainsString("path: '/platform/live-cockpit/devices/pair/:code?'", file_get_contents(resource_path('js/pages/platform/live-cockpit/devices/pair.vue')));
    }

    public function test_the_pairing_code_carried_by_the_clean_url_is_short_lived_single_use_and_never_stored_in_clear(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices']);
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'TV', 'app_version' => '1.0.0']])->json();
        $code = $started['user_code'];
        $this->assertDatabaseMissing((new \App\Core\Devices\Models\DevicePairing)->getTable(), ['user_code_hash' => $code]); // hashed, never in clear

        $lookup = fn () => $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $code]);
        $id = $lookup()->assertOk()->json('pairing.id');
        $approve = fn (string $typed) => $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$id/approve", [
            'user_code' => $typed, 'code' => $this->otp($op), 'name' => 'TV hall', 'application_key' => 'display_shell',
            'capabilities' => [], 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ]);
        $approve('ZZZZ-ZZZZ')->assertStatus(422); // a link pointing at another code never approves this request
        $approve($code)->assertOk();
        $lookup()->assertNotFound();               // single use : a replayed or bookmarked URL leads nowhere
        $approve($code)->assertStatus(422);

        $other = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'TV', 'app_version' => '1.0.0']])->json('user_code');
        $this->travel((int) config('devices.pairing.expires_in') + 1)->seconds();
        $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $other])->assertNotFound(); // expired

        // guessing codes through the URL is throttled
        $statuses = collect(range(1, 25))->map(fn ($i) => $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => sprintf('AAAA-%04d', $i)])->status());
        $this->assertContains(429, $statuses->all());
    }
}
