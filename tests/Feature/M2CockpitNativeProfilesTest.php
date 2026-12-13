<?php

namespace Tests\Feature;

use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\Models\Device;
use App\Core\Modules\ModuleRegistry;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Mission 2 (owner, real Smart TV : « une fois paramétrée la TV n'a aucun profil ») — Leezr's ready-made display
 * profiles and the profile chosen AT the pairing : the screen starts with it. A profile is presentation : it never
 * grants an indicator — its recommendation is only what the pairing page pre-ticks for the operator to validate.
 */
class M2CockpitNativeProfilesTest extends TestCase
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
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Native', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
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

    private function approve(PlatformUser $op, array $extra): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Smart TV', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $r = $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'TV '.Str::random(3), 'application_key' => 'live_cockpit',
            'capabilities' => ['cockpit.metric.companies.total'], 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true, ...$extra,
        ]);

        return [$r, $started];
    }

    public function test_leezr_ready_made_profiles_exist_first_recommend_without_granting_and_can_not_be_deleted_nor_renamed(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_billing', 'view_companies']);
        $list = $this->actingAs($op, 'platform')->getJson('/api/platform/live-cockpit/profiles')->assertOk()->json('profiles');
        $this->assertSame(['standard', 'finance', 'commercial', 'activity', 'infrastructure'], array_slice(array_column($list, 'native'), 0, 5));
        $this->assertSame('Command Center — Standard', $list[0]['name']);
        $finance = collect($list)->firstWhere('native', 'finance');
        $this->assertContains('cockpit.metric.billing.mrr', $finance['recommended']);
        foreach ($list as $p) {
            foreach ($p['recommended'] as $c) {
                $this->assertMatchesRegularExpression('/^cockpit\.(metric|celebration)\./', $c); // indicators, and celebrations to receive
            }
        }
        $this->assertSame(['finance', 'trends', 'overview'], array_slice($finance['settings']['views']['order'], 0, 3));

        // idempotent : listing again creates nothing
        $this->actingAs($op, 'platform')->getJson('/api/platform/live-cockpit/profiles')->assertOk();
        $this->assertSame(5, CockpitProfile::query()->whereNotNull('native_key')->count());

        // never deleted, never renamed ; its presentation stays editable
        $this->actingAs($op, 'platform')->deleteJson("/api/platform/live-cockpit/profiles/{$finance['id']}")->assertStatus(422);
        $this->actingAs($op, 'platform')->putJson("/api/platform/live-cockpit/profiles/{$finance['id']}", ['name' => 'Autre nom', 'settings' => $finance['settings']])->assertStatus(422);
        $settings = $finance['settings'];
        $settings['rotation']['seconds'] = 45;
        $this->actingAs($op, 'platform')->putJson("/api/platform/live-cockpit/profiles/{$finance['id']}", ['name' => $finance['name'], 'settings' => $settings])->assertOk()
            ->assertJsonPath('profile.settings.rotation.seconds', 45);

        // « Restaurer les paramètres d'origine » : Leezr's presentation again ; only for a Leezr profile
        $this->actingAs($op, 'platform')->getJson("/api/platform/live-cockpit/profiles/{$finance['id']}")->assertJsonPath('profile.modified', true);
        $this->actingAs($op, 'platform')->postJson("/api/platform/live-cockpit/profiles/{$finance['id']}/restore")->assertOk()
            ->assertJsonPath('profile.settings.rotation.seconds', $finance['settings']['rotation']['seconds'])->assertJsonPath('profile.modified', false);
        $own = $this->actingAs($op, 'platform')->postJson('/api/platform/live-cockpit/profiles', ['name' => 'Mon profil', 'settings' => $finance['settings']])->assertCreated()->json('profile.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/live-cockpit/profiles/$own/restore")->assertStatus(422);
    }

    public function test_the_profile_chosen_at_the_pairing_is_the_screen_s_from_the_start_and_grants_nothing(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_billing', 'view_companies']);
        $finance = collect($this->actingAs($op, 'platform')->getJson('/api/platform/live-cockpit/profiles')->json('profiles'))->firstWhere('native', 'finance');

        [$r, $started] = $this->approve($op, ['profile' => $finance['id']]);
        $r->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();
        $device = Device::where('public_id', $tokens['device']['id'])->first();

        $this->assertSame(CockpitProfile::where('public_id', $finance['id'])->value('id'), $device->profile_id);
        // the profile recommends billing indicators : none was granted — only what the operator ticked
        $this->assertSame(['companies.total'], \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::metricKeys($device->capabilities));
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$tokens['access_token']}"])->getJson('/api/device/config')->assertOk()
            ->assertJsonPath('config.views.order.0', 'finance');

        // the device list says it, without opening the screen's sheet
        app('auth')->forgetGuards();
        $row = collect($this->actingAs($op, 'platform')->getJson('/api/platform/devices')->assertOk()->json('devices'))->firstWhere('id', $device->public_id);
        $this->assertSame(['id' => $finance['id'], 'name' => 'Command Center — Finance'], $row['profile']);

        // restoring the profile's presentation never extends what the screen may show
        $this->actingAs($op, 'platform')->postJson("/api/platform/live-cockpit/profiles/{$finance['id']}/restore")->assertOk();
        $this->assertSame(['companies.total'], \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::metricKeys($device->fresh()->capabilities));
    }

    public function test_a_screen_without_indicator_gets_its_profile_and_indicators_in_one_confirmed_operation(): void
    {
        // the owner's TV : paired with no indicator, then a profile chosen — nothing shown. One operation fixes it.
        $op = $this->operator(['view_devices', 'manage_devices', 'view_billing', 'view_companies']);
        [$r, $started] = $this->approve($op, ['capabilities' => []]);
        $r->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();
        $id = $tokens['device']['id'];
        $finance = collect($this->actingAs($op, 'platform')->getJson('/api/platform/live-cockpit/profiles')->json('profiles'))->firstWhere('native', 'finance');
        $wanted = ['cockpit.metric.billing.mrr', 'cockpit.metric.companies.total'];

        // an extension of access : without a fresh factor nothing is recorded — neither the indicators nor the profile
        app('auth')->forgetGuards();
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/$id/capabilities", ['capabilities' => $wanted, 'profile' => $finance['id']])
            ->assertStatus(422)->assertJsonPath('error', 'fresh_factor_required');
        $device = Device::where('public_id', $id)->first();
        $this->assertNull($device->profile_id);
        $this->assertSame([], \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::metricKeys($device->capabilities));

        // with the code : both, at once
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/$id/capabilities", ['capabilities' => $wanted, 'profile' => $finance['id'], 'code' => $this->otp($op)])->assertOk();
        $device->refresh();
        $this->assertSame(CockpitProfile::where('public_id', $finance['id'])->value('id'), $device->profile_id);
        $this->assertEqualsCanonicalizing(['billing.mrr', 'companies.total'], \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::metricKeys($device->capabilities));

        // an unknown profile refuses the whole operation
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/$id/capabilities", ['capabilities' => $wanted, 'profile' => (string) Str::ulid()])->assertStatus(422);
        // a narrowing (no new access) with another profile : no code needed
        $standard = collect($this->actingAs($op, 'platform')->getJson('/api/platform/live-cockpit/profiles')->json('profiles'))->firstWhere('native', 'standard');
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/$id/capabilities", ['capabilities' => ['cockpit.metric.companies.total'], 'profile' => $standard['id']])->assertOk();
        $this->assertSame(CockpitProfile::where('public_id', $standard['id'])->value('id'), $device->fresh()->profile_id);
    }

    public function test_an_unknown_profile_or_a_profile_for_another_application_refuses_the_pairing(): void
    {
        $op = $this->operator(['view_devices', 'manage_devices', 'view_companies']);
        [$r] = $this->approve($op, ['profile' => (string) Str::ulid()]);
        $r->assertStatus(422);
        $this->assertSame(0, Device::query()->count());
    }
}
