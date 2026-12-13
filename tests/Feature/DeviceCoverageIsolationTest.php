<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Audit\PlatformAuditLog;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceCoverage;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Core\Live\Platform\PlatformLiveEvents;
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
 * ADR-967.15 (owner arbitration after the Mission 2 P0 diagnosis) — a right withdrawn from a device's responsible
 * operator removes ONLY the capabilities it covered ; the device stays authenticated and keeps the rest. Nothing left :
 * the generic display. The fundamental authorisation lost (responsible gone / inactive, application gone) stays strict.
 * Never a restoration, never a weakening of the refresh-reuse protection, every withdrawal audited.
 *
 * History : the intermittent ADR-967.8 recipe failure came from the « unaffected » phone holding `trials.in_progress`
 * (guarded by view_billing) — it WAS concerned, and ADR-967.1 then refused the whole device.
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
            'capabilities' => array_map(fn ($k) => str_starts_with($k, 'cockpit.') ? $k : App::PREFIX.$k, $metrics), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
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

    /** @return list<string> the metric keys the screen receives */
    private function shown(string $access): array
    {
        return array_column($this->metrics($access)->assertOk()->json('metrics'), 'key');
    }

    private function withdrawBilling(): void
    {
        $this->role->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));   // no RBAC event
        Cache::flush();
    }

    private function events(string $access, ?string $since = null): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->flushHeaders()->withHeaders(['Authorization' => "Bearer $access"])
            ->getJson('/api/device/cockpit/events'.($since !== null ? '?since='.$since : ''));
    }

    public function test_a_withdrawn_right_removes_only_the_capabilities_it_covered_and_every_screen_goes_on(): void
    {
        $op = $this->operator();
        $independent = $this->paired($op, ['companies.active', 'companies.by_status']);   // view_companies only
        $recipePhone = $this->paired($op, ['companies.active', 'trials.in_progress']);     // trials.in_progress ← view_billing
        $wall = $this->paired($op, ['companies.total', 'billing.mrr']);
        $versions = [];
        foreach ([$independent, $recipePhone, $wall] as $i => $s) {
            $this->metrics($s['access'])->assertOk();
            $versions[$i] = (int) $s['device']->fresh()->config_version;
        }

        $this->withdrawBilling();

        // the screens holding a billing capability : at their next request (their access token still valid), ONLY that
        // capability is withdrawn ; they stay authenticated and keep the rest
        $this->assertSame(['companies.active'], $this->shown($recipePhone['access']));
        $this->assertSame(['companies.total'], $this->shown($wall['access']));

        // the independent screen : untouched, authenticated and rotating, again and again (each refresh token used once)
        $refresh = $independent['refresh'];
        for ($i = 0; $i < 20; $i++) {
            $this->travel(1)->minutes();
            $r = $this->rotate($refresh)->assertOk()->json();
            $this->assertNotSame($refresh, $r['refresh_token']);
            $refresh = $r['refresh_token'];
            $this->metrics($r['access_token'])->assertOk();
        }
        $this->assertSame($versions[0], (int) $independent['device']->fresh()->config_version, 'nothing withdrawn, nothing moved');

        // the concerned screens rotate normally afterwards — never a reuse, never a suspension, never an alert
        foreach ([[$recipePhone, 1, 'trials.in_progress'], [$wall, 2, 'billing.mrr']] as [$s, $i, $gone]) {
            $d = $s['device']->fresh();
            $this->assertSame(DeviceStatus::ACTIVE, $d->status);
            $this->assertNotContains(App::PREFIX.$gone, $d->capabilities);
            $this->assertSame($versions[$i] + 1, (int) $d->config_version, 'the screen recomposes : its configuration version moved once');
            $this->rotate($s['refresh'])->assertOk();
        }
        $this->assertSame(0, SecurityAlert::where('alert_type', 'device.refresh_reuse')->count());

        // audited, by the system, with what was withdrawn — once per device
        $logs = PlatformAuditLog::where('action', AuditAction::DEVICE_CAPABILITIES_WITHDRAWN)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertSame(['system', null], [$log->actor_type, $log->actor_id]);
        }

        // the proactive re-evaluation finds nothing left to withdraw and suspends nobody
        $this->assertSame(0, app(DeviceCoverage::class)->afterRbacChange());
        $this->assertCount(2, PlatformAuditLog::where('action', AuditAction::DEVICE_CAPABILITIES_WITHDRAWN)->get());
    }

    public function test_the_proactive_re_evaluation_withdraws_without_waiting_for_a_request(): void
    {
        $op = $this->operator();
        $wall = $this->paired($op, ['companies.total', 'billing.mrr']);
        $this->withdrawBilling();
        $this->assertSame(0, app(DeviceCoverage::class)->afterRbacChange(), 'no suspension for a business right');
        $d = $wall['device']->fresh();
        $this->assertSame(DeviceStatus::ACTIVE, $d->status);
        $this->assertSame([App::PREFIX.'companies.total', 'device.config.read', 'device.heartbeat'], $d->capabilities);
    }

    public function test_nothing_left_the_screen_becomes_the_generic_display_still_active(): void
    {
        $op = $this->operator();
        $finance = $this->paired($op, ['billing.mrr']);
        $this->withdrawBilling();

        // its next request : authenticated, but it is now the generic Leezr display — no cockpit data at all
        $this->metrics($finance['access'])->assertStatus(403)->assertJsonPath('error', 'application_mismatch');
        $d = $finance['device']->fresh();
        $this->assertSame([DeviceStatus::ACTIVE, 'display_shell', ['device.config.read', 'device.heartbeat']], [$d->status, $d->application_key, $d->capabilities]);
        $this->assertNull($d->profile_id);
        app('auth')->forgetGuards();
        $this->flushHeaders()->withHeaders(['Authorization' => "Bearer {$finance['access']}"])->getJson('/api/device/me')->assertOk();
        $this->rotate($finance['refresh'])->assertOk();
        $log = PlatformAuditLog::where('action', AuditAction::DEVICE_CAPABILITIES_WITHDRAWN)->firstOrFail();
        $this->assertTrue((bool) ($log->metadata['generic'] ?? false));
    }

    public function test_a_right_given_back_never_restores_a_withdrawn_capability(): void
    {
        $op = $this->operator();
        $wall = $this->paired($op, ['companies.total', 'billing.mrr']);
        $this->withdrawBilling();
        $this->assertSame(['companies.total'], $this->shown($wall['access']));

        $this->role->permissions()->attach(PlatformPermission::where('key', 'view_billing')->value('id'));
        Cache::flush();
        $this->assertSame(0, app(DeviceCoverage::class)->afterRbacChange());
        $this->assertSame(['companies.total'], $this->shown($wall['access']), 'an operator must grant it again (fresh factor)');
        $this->assertNotContains(App::PREFIX.'billing.mrr', $wall['device']->fresh()->capabilities);
    }

    public function test_the_facts_of_a_withdrawn_capability_are_gone_at_once(): void
    {
        $op = $this->operator();
        $s = $this->paired($op, ['companies.total', 'billing.collected_30d']);
        $start = $this->events($s['access'])->assertOk()->json('cursor');
        PlatformLiveEvents::record('payment.succeeded', 'test:pay:'.Str::random(6), 'celebration', 'view_billing', ['billing.collected_30d']);
        PlatformLiveEvents::record('company.created', 'test:co:'.Str::random(6), 'celebration', 'view_companies', ['companies.total']);
        $read = fn () => array_column($this->events($s['access'], $start)->assertOk()->json('events'), 'type');
        $this->assertEqualsCanonicalizing(['payment.succeeded', 'company.created'], $read());

        $this->withdrawBilling();
        $this->assertSame(['company.created'], $read(), 'the billing fact already in the journal is never served again');
        $this->assertNotContains('billing.collected_30d', $this->shown($s['access']));
    }

    public function test_the_fundamental_authorisation_lost_stays_strict(): void
    {
        $op = $this->operator();
        $s = $this->paired($op, ['companies.total']);
        $op->roles()->detach();
        $op->delete();
        Cache::flush();
        $this->metrics($s['access'])->assertUnauthorized();
        $this->rotate($s['refresh'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(1, app(DeviceCoverage::class)->afterRbacChange());
        $this->assertSame(DeviceStatus::SUSPENDED, $s['device']->fresh()->status);
        $this->assertSame(1, PlatformAuditLog::where('action', AuditAction::DEVICE_COVERAGE_LOST)->count());
        $this->assertSame(0, PlatformAuditLog::where('action', AuditAction::DEVICE_CAPABILITIES_WITHDRAWN)->count());
    }

    public function test_replay_protection_is_untouched_by_a_withdrawal(): void
    {
        $op = $this->operator();
        $s = $this->paired($op, ['companies.total', 'billing.mrr']);
        $this->withdrawBilling();
        $this->rotate($s['refresh'])->assertOk();                                    // capability withdrawn, rotation fine
        $this->rotate($s['refresh'])->assertStatus(400)->assertJson(['error' => 'token_reused']); // the consumed one, replayed
        $this->assertSame(DeviceStatus::SUSPENDED, $s['device']->fresh()->status);
        $this->assertSame(1, PlatformAuditLog::where('action', AuditAction::DEVICE_REFRESH_REUSE_DETECTED)->count());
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

    public function test_a_withdrawn_right_removes_only_the_celebrations_it_covered(): void
    {
        $op = $this->operator();
        $screen = $this->paired($op, ['companies.active', App::CELEBRATE_COMPANY_CREATED, App::CELEBRATION_COMPANY_NAME, App::CELEBRATE_PAYMENT_SUCCEEDED]);
        $this->assertEqualsCanonicalizing(['company.created', 'payment.succeeded'], $this->metrics($screen['access'])->assertOk()->json('celebrations'));

        $this->withdrawBilling();

        // still authenticated : the new customers are still celebrated (and named), the payments no longer
        $this->assertSame(['company.created'], $this->metrics($screen['access'])->assertOk()->json('celebrations'));
        $caps = $screen['device']->fresh()->capabilities;
        $this->assertContains(App::CELEBRATE_COMPANY_CREATED, $caps);
        $this->assertContains(App::CELEBRATION_COMPANY_NAME, $caps);
        $this->assertNotContains(App::CELEBRATE_PAYMENT_SUCCEEDED, $caps);
    }
}
