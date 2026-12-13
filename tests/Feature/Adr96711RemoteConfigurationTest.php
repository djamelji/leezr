<?php

namespace Tests\Feature;

use App\Core\Auth\RecentStepUp;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\Models\Device;
use App\Core\Modules\ModuleRegistry;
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
 * ADR-967.11 (Mission 2, DM-4) — remote configuration of a device, and the owner's step-up rule : an extension of
 * access (another application, an added capability) accepts a strong authentication passed less than 15 minutes ago
 * in the same session ; pairing, transfer and revocation never do ; current rights are always re-checked.
 */
class Adr96711RemoteConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    private string $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        config(['devices.web_origins' => ['https://leezr-lc.test']]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        $this->g2fa = new Google2FA;
        Cache::flush();
        $this->sid = Str::random(40);
    }

    private function operator(array $perms): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Step', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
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

    /** The operator's browser : one session cookie for the whole scenario. */
    private function as(PlatformUser $op, ?string $sid = null): static
    {
        app('auth')->forgetGuards();

        // the SPA : a stateful (Sanctum) request carrying its session cookie
        return $this->actingAs($op, 'platform')->withHeader('Referer', 'http://localhost/platform')->withCredentials()
            ->withCookie(config('session.cookie'), $sid ?? $this->sid);
    }

    /** A Live Cockpit screen granted $metrics, approved WITHOUT leaving a proof in the scenario's session. */
    private function screen(PlatformUser $op, array $metrics): Device
    {
        return $this->paired($op, $metrics)[0];
    }

    /** @return array{0: Device, 1: string} the screen and its access token */
    private function paired(PlatformUser $op, array $metrics): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Wall TV', 'app_version' => '1.0.0']])->assertOk()->json();
        $other = 'pairing-'.Str::random(30);
        $pairing = $this->as($op, $other)->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->as($op, $other)->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Ecran '.Str::random(3), 'application_key' => LiveCockpitDeviceApplication::KEY,
            'capabilities' => array_map(fn ($k) => LiveCockpitDeviceApplication::PREFIX.$k, $metrics), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();
        $this->app['session']->driver()->flush(); // the in-memory test session must not carry the pairing proof over

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token']];
    }

    private function asDevice(string $access, array $headers = []): static
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access", ...$headers]);
    }

    private function caps(array $metrics): array
    {
        return array_map(fn ($k) => LiveCockpitDeviceApplication::PREFIX.$k, $metrics);
    }

    public function test_a_recent_strong_authentication_spares_the_code_of_an_extension_for_15_minutes_only(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        $device = $this->screen($op, ['companies.total']);
        $url = "/api/platform/devices/{$device->public_id}/capabilities";

        // no proof yet : an extension asks for the code, and the sheet says so
        $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('step_up_until', null);
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active'])])->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);

        // one fresh code : accepted, and it leaves a proof in THIS session
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active']), 'code' => $this->otp($op)])->assertOk();
        $until = $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->json('step_up_until');
        $this->assertNotNull($until);
        $this->assertEqualsWithDelta(now()->addSeconds(900)->getTimestamp(), strtotime($until), 2);

        // within the window : another extension and an application change pass without a code
        $this->travel(10)->minutes();
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active', 'billing.mrr'])])->assertOk();
        $this->assertContains(LiveCockpitDeviceApplication::PREFIX.'billing.mrr', $device->fresh()->capabilities);

        // never from another session (another browser, a new login)
        $this->as($op, 'other-'.Str::random(30))->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active', 'billing.mrr', 'billing.arr'])])
            ->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);

        // strict expiry, not sliding : the reads above did not extend it
        $this->travel(5)->minutes();
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active', 'billing.mrr', 'billing.arr'])])
            ->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);
        $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('step_up_until', null);
    }

    public function test_the_proof_never_widens_rights_and_dies_with_the_factor_or_the_password(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        $device = $this->screen($op, ['companies.total']);
        $url = "/api/platform/devices/{$device->public_id}/capabilities";
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active']), 'code' => $this->otp($op)])->assertOk();

        // a capability the operator can not grant TODAY : refused whatever the proof
        $op->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        $op->unsetRelation('roles');
        Cache::flush();
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total', 'companies.active', 'billing.mrr'])])->assertStatus(422);
        $this->assertNotContains(LiveCockpitDeviceApplication::PREFIX.'billing.mrr', $device->fresh()->capabilities);

        // password changed : no proof any more
        $op->forceFill(['password' => 'An0ther!Strong#Pass'])->save();
        $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('step_up_until', null);

        // a new code, then the factor re-enrolled : no proof any more
        $this->as($op)->putJson($url, ['capabilities' => $this->caps(['companies.total']), 'code' => $this->otp($op)])->assertOk();
        $this->assertNotNull($this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->json('step_up_until'));
        $svc = app(TwoFactorService::class);
        $svc->disable($op);
        $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('step_up_until', null);
        $svc->enable($op);
        $svc->confirm($op, $this->g2fa->getCurrentOtp($this->secret($op)));
        $this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('step_up_until', null);
    }

    public function test_pairing_transfer_and_revocation_always_ask_for_a_fresh_code_even_with_a_fresh_proof(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        $peer = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_companies']);
        $device = $this->screen($op, ['companies.total']);
        $this->as($op)->putJson("/api/platform/devices/{$device->public_id}/capabilities", ['capabilities' => $this->caps(['companies.total', 'companies.active']), 'code' => $this->otp($op)])->assertOk();
        $this->assertNotNull($this->as($op)->getJson("/api/platform/devices/{$device->public_id}")->json('step_up_until'));

        $this->as($op)->postJson("/api/platform/devices/{$device->public_id}/transfer", ['operator_id' => $peer->id])->assertStatus(422);
        $this->as($op)->postJson("/api/platform/devices/{$device->public_id}/revoke", ['reason' => 'test'])->assertStatus(422);
        $this->assertSame($op->id, (int) $device->fresh()->responsible_user_id);
        $this->assertNotSame('revoked', $device->fresh()->status);

        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Tablet', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->as($op)->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->as($op)->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'name' => 'Tablette', 'application_key' => LiveCockpitDeviceApplication::KEY,
            'capabilities' => $this->caps(['companies.total']), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertStatus(422);
    }

    public function test_the_proof_is_bound_to_guard_user_and_session_and_forgotten_at_logout(): void
    {
        $a = $this->operator(['manage_devices']);
        $b = $this->operator(['manage_devices']);
        $session = $this->app['session']->driver();
        $session->setId(Str::random(40));
        RecentStepUp::record($session, $a, 'platform');
        $this->assertTrue(RecentStepUp::holds($session, $a, 'platform'));
        $this->assertFalse(RecentStepUp::holds($session, $b, 'platform'), 'another operator');
        $this->assertFalse(RecentStepUp::holds($session, $a, 'web'), 'another scope');
        $session->migrate(true);
        $this->assertFalse(RecentStepUp::holds($session, $a, 'platform'), 'a regenerated session id');

        RecentStepUp::record($session, $a, 'platform');
        $this->assertTrue(RecentStepUp::holds($session, $a, 'platform'));
        $request = \Illuminate\Http\Request::create('/');
        $request->setLaravelSession($session);
        \App\Core\Auth\ScopedLogout::end($request, 'platform');
        $this->assertFalse(RecentStepUp::holds($session, $a, 'platform'));
        $this->assertNull($session->get('auth.recent_step_up'), 'nothing left in the session');
    }

    public function test_the_device_reads_its_configuration_with_an_etag_compared_only_after_its_rights(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device, $access] = $this->paired($op, ['companies.total', 'companies.active', 'billing.mrr']);

        $r = $this->asDevice($access)->getJson('/api/device/config')->assertOk()
            ->assertJsonPath('application', LiveCockpitDeviceApplication::KEY)->assertJsonPath('config.display.order', []);
        $etag = $r->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));

        // unchanged : 304, empty
        $this->asDevice($access, ['If-None-Match' => $etag])->get('/api/device/config')->assertStatus(304)->assertContent('');

        // a layout change : new version, new ETag, values within the grant
        $this->as($op)->putJson("/api/platform/devices/{$device->public_id}/display", ['order' => ['billing.mrr'], 'hidden' => ['companies.active']])->assertOk();
        $r2 = $this->asDevice($access, ['If-None-Match' => $etag])->getJson('/api/device/config')->assertOk()
            ->assertJsonPath('config.display.order', ['billing.mrr'])->assertJsonPath('config.display.hidden', ['companies.active']);
        $etag2 = $r2->headers->get('ETag');
        $this->assertNotSame($etag, $etag2);

        // a withdrawal : the ETag moves and the withdrawn key leaves the layout, never re-granted by it
        $this->as($op)->putJson("/api/platform/devices/{$device->public_id}/capabilities", ['capabilities' => $this->caps(['companies.total', 'companies.active'])])->assertOk();
        $r3 = $this->asDevice($access, ['If-None-Match' => $etag2])->getJson('/api/device/config')->assertOk()->assertJsonPath('config.display.order', []);
        $etag3 = $r3->headers->get('ETag');

        // rights are checked BEFORE the validator : a suspended device gets no 304
        $this->as($op)->postJson("/api/platform/devices/{$device->public_id}/suspend", ['reason' => 'test'])->assertOk();
        $status = $this->asDevice($access, ['If-None-Match' => $etag3])->get('/api/device/config')->getStatusCode();
        $this->assertContains($status, [401, 403]);
    }

    public function test_every_version_is_recorded_and_a_restore_brings_back_the_presentation_never_a_capability(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        $reader = $this->operator(['view_live_cockpit', 'view_devices']);
        [$device, $access] = $this->paired($op, ['companies.total', 'companies.active', 'billing.mrr']);
        $base = "/api/platform/devices/{$device->public_id}";

        $this->as($op)->putJson("$base/display", ['order' => ['billing.mrr', 'companies.total'], 'hidden' => []])->assertOk();
        $this->as($op)->putJson("$base/display", ['order' => [], 'hidden' => ['companies.total']])->assertOk();
        $this->as($op)->putJson("$base/capabilities", ['capabilities' => $this->caps(['companies.total', 'companies.active'])])->assertOk();

        $cfg = $this->as($op)->getJson("$base/config")->assertOk()->json();
        $this->assertSame(['capabilities', 'presentation', 'presentation', 'paired'], array_column($cfg['history'], 'change'));
        $this->assertSame((int) $device->fresh()->config_version, $cfg['config_version']);
        $this->assertSame(['display'], $cfg['overrides']);
        $this->assertSame('admin', $cfg['history'][0]['actor_type']);
        $this->assertSame($op->id, $cfg['history'][0]['actor_id']);

        // the first layout (MRR first) — taken while billing.mrr was granted
        $first = $cfg['history'][2];
        $this->assertSame([LiveCockpitDeviceApplication::PREFIX.'billing.mrr', LiveCockpitDeviceApplication::PREFIX.'companies.active', LiveCockpitDeviceApplication::PREFIX.'companies.total'],
            array_values(array_filter($first['capabilities'], fn ($c) => str_starts_with($c, LiveCockpitDeviceApplication::PREFIX))));

        // a reader can see, not restore
        $this->as($reader)->postJson("$base/config/revisions/{$first['id']}/restore")->assertForbidden();

        $v = (int) $device->fresh()->config_version;
        $after = $this->as($op)->postJson("$base/config/revisions/{$first['id']}/restore")->assertOk()->json();
        $this->assertSame($v + 1, $after['config_version'], 'a restore is a new version');
        $this->assertSame('restore', $after['history'][0]['change']);
        $this->assertSame($first['id'], $after['history'][0]['restored_from']);
        $this->assertNotContains(LiveCockpitDeviceApplication::PREFIX.'billing.mrr', $device->fresh()->capabilities, 'never re-granted');
        $this->assertSame(['companies.total'], $after['effective']['display']['order'], 'the withdrawn indicator stays out');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => \App\Core\Audit\AuditAction::DEVICE_CONFIG_RESTORED, 'target_id' => $device->public_id]);

        // the screen follows, without re-pairing
        $this->asDevice($access)->getJson('/api/device/config')->assertOk()->assertJsonPath('config.display.order', ['companies.total']);

        // another application : its own defaults, and the old revisions can not be restored onto it
        $this->as($op)->putJson("$base/capabilities", ['capabilities' => [], 'application_key' => 'display_shell', 'code' => $this->otp($op)])->assertOk();
        $this->assertNull($device->fresh()->config_overrides);
        $this->as($op)->postJson("$base/config/revisions/{$first['id']}/restore")->assertStatus(422);
        $this->as($op)->getJson("$base/config")->assertJsonPath('configurable', false)->assertJsonPath('history.0.change', 'application');
    }

    public function test_the_history_keeps_the_last_revisions_only(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_companies']);
        $device = $this->screen($op, ['companies.total', 'companies.active']);
        for ($i = 0; $i < \App\Core\Devices\DeviceConfigHistory::KEEP + 5; $i++) {
            $this->as($op)->putJson("/api/platform/devices/{$device->public_id}/display", ['order' => $i % 2 ? ['companies.active'] : ['companies.total'], 'hidden' => []])->assertOk();
        }
        $this->assertSame(\App\Core\Devices\DeviceConfigHistory::KEEP, \App\Core\Devices\Models\DeviceConfigRevision::where('device_id', $device->id)->count());
    }

    // ── ADR-967.12 (LC-4) : shared display profiles ─────────────────────────

    public function test_a_shared_profile_reaches_every_screen_within_its_own_grant_and_propagates_its_changes(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$wall, $wallAccess] = $this->paired($op, ['companies.total', 'companies.active', 'billing.mrr']);
        [$phone, $phoneAccess] = $this->paired($op, ['companies.total', 'companies.active']);

        $settings = ['display' => ['order' => ['billing.mrr', 'companies.active'], 'hidden' => []], 'views' => ['order' => ['finance', 'overview'], 'hidden' => ['activity']],
            'rotation' => ['enabled' => true, 'seconds' => 45], 'sounds' => ['enabled' => true, 'volume' => 30],
            'night' => ['enabled' => true, 'start' => '21:30', 'end' => '06:45', 'timezone' => 'Europe/Paris', 'dim' => 70, 'animations' => false, 'sounds' => false]];
        $profile = $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Direction', 'settings' => $settings])->assertCreated()->json('profile');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => \App\Core\Audit\AuditAction::COCKPIT_PROFILE_CREATED, 'target_id' => $profile['id']]);

        // assigned to both screens : presentation, no code
        foreach ([$wall, $phone] as $d) {
            $this->as($op)->putJson("/api/platform/devices/{$d->public_id}/presentation", ['profile' => $profile['id']])->assertOk()->assertJsonPath('profile.name', 'Direction');
        }
        $this->assertSame(2, $this->as($op)->getJson("/api/platform/live-cockpit/profiles/{$profile['id']}")->json('profile.screens') ?? count($this->as($op)->getJson("/api/platform/live-cockpit/profiles/{$profile['id']}")->json('devices')));

        $w = $this->asDevice($wallAccess)->getJson('/api/device/config')->assertOk();
        $w->assertJsonPath('config.rotation.seconds', 45)->assertJsonPath('config.sounds.enabled', true)->assertJsonPath('config.views.order', ['finance', 'overview', 'trends', 'commercial', 'activity', 'systems'])
            ->assertJsonPath('config.display.order', ['billing.mrr', 'companies.active'])->assertJsonPath('config.night.timezone', 'Europe/Paris');
        // the phone is not granted billing.mrr : the profile never grants it
        $this->asDevice($phoneAccess)->getJson('/api/device/config')->assertOk()->assertJsonPath('config.display.order', ['companies.active']);
        $this->asDevice($phoneAccess)->getJson('/api/device/cockpit/metrics')->assertOk()->assertJsonMissing(['key' => 'billing.mrr']);

        // the phone overrides its rotation ; the profile changes : both follow, the override is kept
        $this->as($op)->putJson("/api/platform/devices/{$phone->public_id}/presentation", ['overrides' => ['rotation' => ['enabled' => false, 'seconds' => 30]]])->assertOk()
            ->assertJsonPath('overrides', ['rotation']);
        $vWall = (int) $wall->fresh()->config_version;
        $vPhone = (int) $phone->fresh()->config_version;
        $this->as($op)->putJson("/api/platform/live-cockpit/profiles/{$profile['id']}", ['name' => 'Direction', 'settings' => [...$settings, 'rotation' => ['enabled' => true, 'seconds' => 60]]])->assertOk();
        $this->assertSame($vWall + 1, (int) $wall->fresh()->config_version, 'propagated');
        $this->assertSame($vPhone + 1, (int) $phone->fresh()->config_version, 'propagated');
        $this->asDevice($wallAccess)->getJson('/api/device/config')->assertJsonPath('config.rotation.seconds', 60);
        $this->asDevice($phoneAccess)->getJson('/api/device/config')->assertJsonPath('config.rotation.enabled', false)->assertJsonPath('config.rotation.seconds', 30);
        $this->assertSame('profile', \App\Core\Devices\Models\DeviceConfigRevision::where('device_id', $wall->id)->latest('id')->value('change'));

        // back to the inherited value
        $this->as($op)->putJson("/api/platform/devices/{$phone->public_id}/presentation", ['overrides' => ['rotation' => null]])->assertOk()->assertJsonPath('overrides', []);
        $this->asDevice($phoneAccess)->getJson('/api/device/config')->assertJsonPath('config.rotation.seconds', 60);

        // deleting the profile : both screens fall back to their own configuration, by themselves
        $this->as($op)->deleteJson("/api/platform/live-cockpit/profiles/{$profile['id']}")->assertOk();
        $this->assertNull($wall->fresh()->profile_id);
        $this->asDevice($wallAccess)->getJson('/api/device/config')->assertJsonPath('config.rotation.seconds', 20)->assertJsonPath('config.sounds.enabled', false);
    }

    public function test_presentation_is_bounded_never_beyond_the_grant_and_reserved_to_managers(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        $reader = $this->operator(['view_live_cockpit', 'view_devices']);
        [$device, $access] = $this->paired($op, ['companies.total', 'companies.active']);
        $url = "/api/platform/devices/{$device->public_id}/presentation";

        $this->as($op)->putJson($url, ['overrides' => ['display' => ['order' => ['billing.mrr'], 'hidden' => []]]])->assertStatus(422);
        $this->as($op)->putJson($url, ['overrides' => ['rotation' => ['seconds' => 2]]])->assertStatus(422);
        $this->as($op)->putJson($url, ['overrides' => ['night' => ['timezone' => 'Mars/Olympus']]])->assertStatus(422);
        $this->as($op)->putJson($url, ['overrides' => ['sounds' => ['volume' => 400]]])->assertStatus(422);
        $this->as($op)->putJson($url, ['profile' => '01hzzzzzzzzzzzzzzzzzzzzzzz'])->assertStatus(422);
        $this->as($reader)->putJson($url, ['overrides' => ['rotation' => ['seconds' => 30]]])->assertForbidden();
        $this->as($reader)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'X', 'settings' => []])->assertForbidden();
        $this->as($reader)->getJson('/api/platform/live-cockpit/profiles')->assertOk();

        // sounds are off by default ; the wake lock is never released by the night unless explicitly chosen
        $cfg = $this->asDevice($access)->getJson('/api/device/config')->json('config');
        $this->assertFalse($cfg['sounds']['enabled']);
        $this->assertTrue($cfg['wake_lock']['enabled']);
        $this->assertFalse($cfg['night']['enabled']);

        // a valid override : audited, versioned, no code
        $v = (int) $device->fresh()->config_version;
        $this->as($op)->putJson($url, ['overrides' => ['night' => ['enabled' => true, 'start' => '20:00', 'end' => '08:00', 'timezone' => 'America/Toronto', 'dim' => 50]]])->assertOk()
            ->assertJsonPath('effective.night.timezone', 'America/Toronto')->assertJsonPath('effective.night.sounds', false);
        $this->assertSame($v + 1, (int) $device->fresh()->config_version);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => \App\Core\Audit\AuditAction::DEVICE_PRESENTATION_CHANGED, 'target_id' => $device->public_id]);
    }

    public function test_orientation_follows_the_device_by_default_and_is_bounded_inherited_and_overridable(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_companies']);
        [$device, $access] = $this->paired($op, ['companies.total']);
        $url = "/api/platform/devices/{$device->public_id}/presentation";

        $this->assertSame('auto', $this->asDevice($access)->getJson('/api/device/config')->json('config.orientation.mode'));
        // the artificial quarter turn is never imposed : off by default, an explicit and bounded choice
        $this->assertFalse($this->asDevice($access)->getJson('/api/device/config')->json('config.orientation.rotate'));
        $this->as($op)->putJson($url, ['overrides' => ['orientation' => ['rotate' => 'maybe']]])->assertStatus(422);
        $this->as($op)->putJson($url, ['overrides' => ['orientation' => ['mode' => 'upside-down']]])->assertStatus(422);

        // inherited from a shared profile…
        $profile = $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Mur vertical', 'settings' => ['orientation' => ['mode' => 'portrait']]])
            ->assertCreated()->json('profile.id');
        $this->as($op)->putJson($url, ['profile' => $profile])->assertOk()->assertJsonPath('effective.orientation.mode', 'portrait');
        $this->assertSame('portrait', $this->asDevice($access)->getJson('/api/device/config')->json('config.orientation.mode'));

        // …and overridden for this screen only
        $this->as($op)->putJson($url, ['overrides' => ['orientation' => ['mode' => 'landscape', 'rotate' => true]]])->assertOk()
            ->assertJsonPath('effective.orientation.mode', 'landscape')->assertJsonPath('effective.orientation.rotate', true);
        $this->as($op)->putJson($url, ['overrides' => ['orientation' => null]])->assertOk()->assertJsonPath('effective.orientation.mode', 'portrait');
    }

    public function test_the_profile_chooses_the_currencies_shown_all_by_default_bounded_and_never_a_capability(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_companies']);
        [$device, $access] = $this->paired($op, ['companies.total']);
        $url = "/api/platform/devices/{$device->public_id}/presentation";

        // every currency by default (owner arbitration, multi-currency option A)
        $this->assertSame([], $this->asDevice($access)->getJson('/api/device/config')->json('config.currencies.selected'));

        // ISO 4217 codes only, normalised (upper case, no duplicate)
        $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Devises', 'settings' => ['currencies' => ['selected' => ['eur', 'not-a-code']]]])->assertStatus(422);
        $profile = $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Devises', 'settings' => ['currencies' => ['selected' => ['usd', 'EUR', 'USD']]]])
            ->assertCreated()->json('profile.id');
        $this->as($op)->putJson($url, ['profile' => $profile])->assertOk()->assertJsonPath('effective.currencies.selected', ['USD', 'EUR']);
        $this->assertSame(['USD', 'EUR'], $this->asDevice($access)->getJson('/api/device/config')->json('config.currencies.selected'));

        // presentation only : choosing a currency never grants a money indicator
        $this->assertSame(['companies.total'], collect($this->asDevice($access)->getJson('/api/device/cockpit/metrics')->json('metrics'))->pluck('key')->all());
    }

    public function test_the_profile_stages_its_celebrations_for_a_bounded_time_and_never_grants_receiving_them(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_companies']);
        [$device, $access] = $this->paired($op, ['companies.total']);
        $url = "/api/platform/devices/{$device->public_id}/presentation";

        // every kind staged by default, 6 s each
        $this->assertSame(['company_created', 'payment_succeeded', 'subscription_activated'], $this->asDevice($access)->getJson('/api/device/config')->json('config.celebrations.types'));
        $this->assertSame(6, $this->asDevice($access)->getJson('/api/device/config')->json('config.celebrations.seconds'));

        // bounded : known kinds only, 3–20 s
        $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Fête', 'settings' => ['celebrations' => ['types' => ['birthday']]]])->assertStatus(422);
        $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Fête', 'settings' => ['celebrations' => ['seconds' => 60]]])->assertStatus(422);

        // a profile staging only new companies, 10 s — inherited, then overridden for this screen (none staged)
        $profile = $this->as($op)->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Fête', 'settings' => ['celebrations' => ['types' => ['company_created'], 'seconds' => 10]]])
            ->assertCreated()->json('profile.id');
        $this->as($op)->putJson($url, ['profile' => $profile])->assertOk()
            ->assertJsonPath('effective.celebrations.types', ['company_created'])->assertJsonPath('effective.celebrations.seconds', 10);
        $this->as($op)->putJson($url, ['overrides' => ['celebrations' => ['types' => [], 'seconds' => 10]]])->assertOk()->assertJsonPath('effective.celebrations.types', []);

        // presentation only : staging a celebration never lets the screen RECEIVE it (its own capability)
        $this->assertSame([], $this->asDevice($access)->getJson('/api/device/cockpit/metrics')->json('celebrations'));
    }
}
