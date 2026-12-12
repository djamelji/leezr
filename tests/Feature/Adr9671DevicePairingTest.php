<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Audit\PlatformAuditLog;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\Contracts\DeviceApplication;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\DeviceTokens;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use App\Core\Devices\Models\DeviceToken;
use App\Core\Modules\PlatformModule;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * ADR-967.1 (DM-2) — device pairing (RFC 8628), machine authentication, rotation, compromise, revocation, coverage.
 * SQLite : functional and sequential guarantees. Concurrency on real MySQL is part of the recipe (DM-2 report).
 */
class Adr9671DevicePairingTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['devices.applications' => [Adr9671ScreenApplication::class], 'devices.web_origins' => ['https://leezr-lc.test']]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        $this->g2fa = new Google2FA;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function operator(array $perms, bool $twoFactor = true): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Devices', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => 'role_'.Str::lower(Str::random(6)), 'name' => 'Role '.Str::random(4)]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);
        if ($twoFactor) {
            $svc = app(TwoFactorService::class);
            $svc->enable($u);
            $svc->confirm($u, $this->g2fa->getCurrentOtp($this->secret($u)));
        }

        return $u;
    }

    private function secret(PlatformUser $u): string
    {
        return TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)->first()->secret;
    }

    private function otp(PlatformUser $u): string
    {
        return $this->g2fa->getCurrentOtp($this->secret($u));
    }

    private function startPairing(array $headers = []): array
    {
        return $this->withHeaders($headers)->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Écran test', 'app_version' => '1.0.0']])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    private function approve(PlatformUser $op, array $started, array $caps = ['screen.finance'], array $extra = []): \Illuminate\Testing\TestResponse
    {
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');

        return $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Écran direction', 'application_key' => 'screen', 'capabilities' => $caps, ...$extra,
        ]);
    }

    private function exchange(string $deviceCode, array $headers = []): \Illuminate\Testing\TestResponse
    {
        $this->travel(6)->seconds();   // respect the polling interval

        return $this->withHeaders($headers)->postJson('/api/device/pair/token', ['device_code' => $deviceCode]);
    }

    /** Full native pairing : [device, access, refresh, operator]. */
    private function paired(array $opPerms = ['manage_devices', 'view_devices', 'view_billing']): array
    {
        $op = $this->operator($opPerms);
        $started = $this->startPairing();
        $this->approve($op, $started)->assertOk();
        $tokens = $this->exchange($started['device_code'])->assertOk()->json();

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token'], $tokens['refresh_token'], $op];
    }

    private function asDevice(string $access): static
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"]);
    }

    // ── RFC 8628 flow ────────────────────────────────────────────────────────

    public function test_native_pairing_end_to_end_and_the_token_opens_nothing_else(): void
    {
        $started = $this->startPairing();
        $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', $started['user_code']);
        $this->assertStringNotContainsString($started['device_code'], $started['verification_uri'], 'the URL / QR never carries the device_code');
        $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertStatus(400)->assertJsonPath('error', 'authorization_pending');
        $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertStatus(400)->assertJsonPath('error', 'slow_down')
            ->assertJsonPath('interval', 10);

        $op = $this->operator(['manage_devices', 'view_billing']);
        $this->approve($op, $started)->assertOk()->assertJsonPath('pairing.status', 'approved');
        $this->assertSame(0, Device::count(), 'no device is activated before the exchange');

        $tokens = $this->exchange($started['device_code'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertStringStartsWith('lzd_at_', $tokens['access_token']);
        $this->assertStringStartsWith('lzd_rt_', $tokens['refresh_token'], 'native client : refresh token in the body');
        $device = Device::first();
        $this->assertSame(['device.config.read', 'device.heartbeat', 'screen.finance'], $device->capabilities);
        $this->assertSame($op->id, $device->responsible_user_id);

        $this->asDevice($tokens['access_token'])->getJson('/api/device/me')->assertOk()->assertJsonPath('device.id', $device->public_id);
        $this->asDevice($tokens['access_token'])->getJson('/api/platform/me')->assertStatus(401);
        $this->asDevice($tokens['access_token'])->getJson('/api/me')->assertStatus(401);
        $this->asDevice($tokens['access_token'])->getJson('/api/platform/devices')->assertStatus(401);

        $this->exchange($started['device_code'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');   // double exchange
        $this->assertSame(1, Device::count());
    }

    public function test_approval_requires_the_physical_code_a_fresh_second_factor_and_manage_devices(): void
    {
        $started = $this->startPairing();
        $other = $this->startPairing();
        $op = $this->operator(['manage_devices', 'view_billing']);
        $pairing = DevicePairing::orderBy('id')->first();

        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/{$pairing->id}/approve", [
            'user_code' => $other['user_code'], 'code' => $this->otp($op), 'name' => 'X', 'application_key' => 'screen',
        ])->assertStatus(422)->assertJsonPath('error', 'code_mismatch');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/{$pairing->id}/approve", [
            'user_code' => $started['user_code'], 'code' => '000000', 'name' => 'X', 'application_key' => 'screen',
        ])->assertStatus(422)->assertJsonPath('error', 'second_factor_required');

        $no2fa = $this->operator(['manage_devices'], twoFactor: false);
        $this->actingAs($no2fa, 'platform')->postJson("/api/platform/devices/pairings/{$pairing->id}/approve", [
            'user_code' => $started['user_code'], 'code' => '123456', 'name' => 'X', 'application_key' => 'screen',
        ])->assertStatus(422)->assertJsonPath('error', 'second_factor_required');

        $viewer = $this->operator(['view_devices']);
        $this->actingAs($viewer, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->assertStatus(403);
        $this->actingAs($viewer, 'platform')->getJson('/api/platform/devices')->assertOk();
        $this->assertSame('pending', $pairing->fresh()->status);
    }

    public function test_capabilities_are_capped_by_the_approver(): void
    {
        $op = $this->operator(['manage_devices', 'view_billing']);
        $this->approve($op, $this->startPairing(), ['screen.health'])->assertStatus(422);
        $this->approve($op, $this->startPairing(), ['platform.everything'])->assertStatus(422);
    }

    public function test_expired_or_denied_requests_never_create_a_device(): void
    {
        $op = $this->operator(['manage_devices', 'view_billing']);
        $a = $this->startPairing();
        $this->approve($op, $a)->assertOk();
        $this->travel(11)->minutes();
        $this->postJson('/api/device/pair/token', ['device_code' => $a['device_code']])->assertStatus(400)->assertJsonPath('error', 'expired_token');
        $this->travelBack();

        $b = $this->startPairing();
        $pairing = DevicePairing::orderByDesc('id')->first();
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/{$pairing->id}/deny", ['user_code' => $b['user_code']])->assertOk();
        $this->exchange($b['device_code'])->assertStatus(400)->assertJsonPath('error', 'access_denied');
        $this->assertSame(0, Device::count());
    }

    public function test_a_failure_while_issuing_tokens_rolls_the_whole_pairing_back(): void
    {
        $op = $this->operator(['manage_devices', 'view_billing']);
        $started = $this->startPairing();
        $this->approve($op, $started)->assertOk();
        $this->app->instance(DeviceTokens::class, new class(app(\App\Core\Devices\DeviceLifecycle::class)) extends DeviceTokens {
            public function issueNewFamily(Device $lockedDevice, ?string $ip): array
            {
                throw new \RuntimeException('token store down');
            }
        });
        $this->app->forgetInstance(\App\Core\Devices\DevicePairingFlow::class);
        $this->withoutExceptionHandling();
        try {
            $this->exchange($started['device_code']);
            $this->fail('the failure must surface');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, Device::count(), 'no active device without credentials');
        $this->assertSame('approved', DevicePairing::first()->status, 'the pairing is not half-consumed');
    }

    // ── browser vs native ────────────────────────────────────────────────────

    public function test_a_browser_gets_the_refresh_token_only_in_a_strict_cookie_and_can_not_pass_for_native(): void
    {
        $browser = ['Origin' => 'https://leezr-lc.test', 'Sec-Fetch-Mode' => 'cors', 'X-Leezr-Device' => '1'];
        $this->postJson('/api/device/pair/start', [], ['Origin' => 'https://evil.test', 'X-Leezr-Device' => '1'])->assertStatus(403)->assertJsonPath('error', 'origin_not_allowed');
        $this->postJson('/api/device/pair/start', [], ['Origin' => 'https://leezr-lc.test'])->assertStatus(403)->assertJsonPath('error', 'csrf_header_missing');

        $started = $this->startPairing($browser);
        $this->approve($this->operator(['manage_devices', 'view_billing']), $started)->assertOk();
        $res = $this->exchange($started['device_code'], $browser)->assertOk();
        $this->assertArrayNotHasKey('refresh_token', $res->json(), 'a browser never reads the refresh token');
        $cookie = collect($res->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'lzd_rt');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/api/device/token', $cookie->getPath());
        $this->assertNull($cookie->getDomain(), 'host-only');

        // a browser that tries the native body mode still gets the cookie mode (its Origin/Sec-Fetch headers decide)
        $refresh = $this->withHeaders($browser)->withCredentials()->withUnencryptedCookie('lzd_rt', $cookie->getValue())
            ->postJson('/api/device/token/refresh', ['refresh_token' => $cookie->getValue()])->assertOk();
        $this->assertArrayNotHasKey('refresh_token', $refresh->json());
        // CSRF : the custom header is mandatory on the cookie endpoint
        $this->flushHeaders()->withHeaders(['Origin' => 'https://leezr-lc.test'])->withCredentials()->withUnencryptedCookie('lzd_rt', 'x')->postJson('/api/device/token/refresh')
            ->assertStatus(403)->assertJsonPath('error', 'csrf_header_missing');
    }

    // ── rotation, compromise, revocation ─────────────────────────────────────

    public function test_rotation_and_reuse_detection_suspends_the_device_with_a_system_actor(): void
    {
        [$device, $access, $refresh] = $this->paired();
        $rotated = $this->postJson('/api/device/token/refresh', ['refresh_token' => $refresh])->assertOk()->json();
        $this->assertNotSame($refresh, $rotated['refresh_token']);
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(401);   // previous access token stopped at rotation
        $this->asDevice($rotated['access_token'])->getJson('/api/device/me')->assertOk();

        $this->travel(20)->days();   // late reuse : the consumed hash is still known while the family lives
        $this->postJson('/api/device/token/refresh', ['refresh_token' => $refresh])->assertStatus(400)->assertJsonPath('error', 'token_reused');
        $device->refresh();
        $this->assertSame(DeviceStatus::SUSPENDED, $device->status);
        $this->assertSame(0, DeviceToken::where('device_id', $device->id)->whereNull('revoked_at')->count());
        $this->postJson('/api/device/token/refresh', ['refresh_token' => $rotated['refresh_token']])->assertStatus(400);
        $log = PlatformAuditLog::where('action', AuditAction::DEVICE_REFRESH_REUSE_DETECTED)->first();
        $this->assertSame('system', $log->actor_type);
        $this->assertNull($log->actor_id);
    }

    public function test_suspension_needs_no_second_factor_but_revocation_does_and_is_terminal(): void
    {
        [$device, $access, $refresh, $op] = $this->paired();
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/revoke", ['reason' => 'perdu', 'code' => '000000'])
            ->assertStatus(422)->assertJsonPath('error', 'second_factor_required');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/suspend", ['reason' => 'déplacé'])->assertOk()
            ->assertJsonPath('device.status', 'suspended');
        app('auth')->forgetGuards();
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(401);
        $this->postJson('/api/device/token/refresh', ['refresh_token' => $refresh])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->travel(31)->seconds();   // a fresh TOTP window (the previous code may have been used)
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/revoke", ['reason' => 'perdu', 'code' => $this->otp($op)])
            ->assertOk()->assertJsonPath('device.status', 'revoked');
        $this->assertSame($op->id, PlatformAuditLog::where('action', AuditAction::DEVICE_REVOKED)->value('actor_id'));
        // a revoked device can never be re-paired
        $this->approve($op, $this->startPairing(), ['screen.finance'], ['device_id' => $device->public_id])->assertStatus(422);
    }

    public function test_re_pairing_keeps_the_identity_and_replaces_every_credential(): void
    {
        [$device, $access, $refresh, $op] = $this->paired();
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/suspend", ['reason' => 'contrôle'])->assertOk();

        $started = $this->startPairing();
        $this->travel(31)->seconds();
        $this->approve($op, $started, ['screen.finance'], ['device_id' => $device->public_id])->assertOk();
        $tokens = $this->exchange($started['device_code'])->assertOk()->json();

        $this->assertSame($device->public_id, $tokens['device']['id']);
        $this->assertSame(1, Device::count(), 'no duplicate in the inventory');
        $this->assertSame(DeviceStatus::ACTIVE, $device->fresh()->status);
        $this->asDevice($tokens['access_token'])->getJson('/api/device/me')->assertOk();
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(401);
        $this->assertSame(1, PlatformAuditLog::where('action', AuditAction::DEVICE_REPAIR_APPROVED)->count());
    }

    // ── coverage ─────────────────────────────────────────────────────────────

    public function test_a_right_withdrawn_without_any_event_is_enforced_at_the_next_request(): void
    {
        [$device, $access, , $op] = $this->paired();
        $op->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));   // no hook, no event
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(401);
    }

    public function test_rbac_change_through_the_role_api_suspends_and_restoring_rights_does_not_reactivate(): void
    {
        [$device, $access, , $op] = $this->paired();
        $role = $op->roles()->first();
        $admin = PlatformUser::create(['first_name' => 'Super', 'last_name' => 'Admin', 'email' => 'sa@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());
        $keep = PlatformPermission::whereIn('key', ['manage_devices', 'view_devices'])->pluck('id')->all();

        $this->actingAs($admin, 'platform')->putJson("/api/platform/roles/{$role->id}", ['name' => $role->name, 'permissions' => $keep])->assertOk();
        $this->assertSame(DeviceStatus::SUSPENDED, $device->fresh()->status);
        $log = PlatformAuditLog::where('action', AuditAction::DEVICE_COVERAGE_LOST)->first();
        $this->assertSame(['system', null], [$log->actor_type, $log->actor_id], 'never attributed to the admin who edited the role');

        $this->actingAs($admin, 'platform')->putJson("/api/platform/roles/{$role->id}", ['name' => $role->name,
            'permissions' => [...$keep, PlatformPermission::where('key', 'view_billing')->value('id')]])->assertOk();
        $this->assertSame(DeviceStatus::SUSPENDED, $device->fresh()->status, 'no automatic reactivation');
    }

    public function test_deleting_the_responsible_operator_cuts_the_device(): void
    {
        [$device, $access, , $op] = $this->paired();
        $op->roles()->detach();
        $op->delete();
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(401);
    }

    public function test_transfer_requires_a_fresh_factor_and_a_successor_who_covers_the_device(): void
    {
        [$device, , , $op] = $this->paired();
        $weak = $this->operator(['manage_devices']);
        $strong = $this->operator(['manage_devices', 'view_billing']);
        $this->travel(31)->seconds();
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/transfer", ['operator_id' => $weak->id, 'code' => $this->otp($op)])
            ->assertStatus(422)->assertJsonPath('error', 'refused');
        $this->travel(31)->seconds();
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/transfer", ['operator_id' => $strong->id, 'code' => $this->otp($op)])
            ->assertOk()->assertJsonPath('device.responsible_user_id', $strong->id);
        $this->assertSame(1, PlatformAuditLog::where('action', AuditAction::DEVICE_RESPONSIBILITY_TRANSFERRED)->count());
    }

    public function test_module_off_closes_every_device_entry_point(): void
    {
        [, $access] = $this->paired();
        PlatformModule::where('key', 'platform.devices')->update(['is_enabled_globally' => false]);
        $this->asDevice($access)->getJson('/api/device/me')->assertStatus(403);   // module.active, the project-wide contract
        $this->postJson('/api/device/pair/start')->assertStatus(403);
        $this->postJson('/api/device/token/refresh', ['refresh_token' => 'x'])->assertStatus(403);
    }

    public function test_no_secret_leaks_in_responses_or_audit(): void
    {
        [$device, $access, $refresh, $op] = $this->paired();
        $show = $this->actingAs($op, 'platform')->getJson("/api/platform/devices/{$device->public_id}")->assertOk()->getContent();
        $audit = PlatformAuditLog::all()->toJson();
        foreach ([$access, $refresh, 'token_hash', 'device_code', 'user_code_hash'] as $secret) {
            $this->assertStringNotContainsString($secret, $show);
            $this->assertStringNotContainsString($secret, $audit);
        }
    }

    public function test_every_platform_rbac_mutation_path_reevaluates_devices(): void
    {
        foreach (File::allFiles(app_path('Modules/Platform')) as $file) {
            $src = $file->getContents();
            $mutates = preg_match('/(permissions|roles)\(\)->(sync|detach)\(/', $src) || preg_match('/\$user->delete\(\)/', $src);
            if ($mutates && ! str_contains($file->getPathname(), '/Devices/')) {
                $this->assertStringContainsString('DeviceCoverage::afterRbacCommit()', $src,
                    $file->getRelativePathname().' mutates Platform RBAC : call DeviceCoverage::afterRbacCommit() after commit (ADR-967.1)');
            }
        }
    }
}

class Adr9671ScreenApplication implements DeviceApplication
{
    public function key(): string
    {
        return 'screen';
    }

    public function label(): string
    {
        return 'devices.apps.screen';
    }

    public function ownerScopes(): array
    {
        return ['platform'];
    }

    public function capabilities(): array
    {
        return [
            'screen.finance' => ['label' => 'Finance', 'permission' => 'view_billing'],
            'screen.health' => ['label' => 'Health', 'permission' => 'view_system_health'],
        ];
    }

    public function configRules(): array
    {
        return [];
    }
}
