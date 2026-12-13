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
use App\Core\Models\Company;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * ADR-967.8 (LC-1.2) — a paired Live Cockpit screen shows exactly the metrics it was granted : chosen at approval among
 * what the approver may see, changed later without re-pairing (fresh second factor, audit, coverage), read through the
 * same registry and cache as Platform › Indicators, refused or emptied the moment a right, the device or a module goes.
 */
class Adr9678DeviceCockpitTest extends TestCase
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
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Screens', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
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

    /** A code of a fresh TOTP step (ADR-966.20 : a step is accepted once ; verification uses the real clock). */
    private function otp(PlatformUser $u): string
    {
        TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)
            ->update(['last_totp_timestep' => intdiv(time(), 30) - 2]);

        return $this->g2fa->getCurrentOtp($this->secret($u));
    }

    /** Pair a Live Cockpit screen showing $metrics : [device, access token]. */
    private function screen(PlatformUser $op, array $metrics): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'iPhone', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Écran '.Str::random(3), 'application_key' => LiveCockpitDeviceApplication::KEY,
            'capabilities' => array_map(fn ($k) => LiveCockpitDeviceApplication::PREFIX.$k, $metrics), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token']];
    }

    private function metrics(string $access): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"])->getJson('/api/device/cockpit/metrics');
    }

    public function test_the_application_declares_one_capability_per_metric_guarded_by_its_source_permission(): void
    {
        $app = app(DeviceApplicationRegistry::class)->get(LiveCockpitDeviceApplication::KEY);
        $registry = app(CockpitMetricRegistry::class)->all();
        // Mission 2 : plus the two opt-in celebration details (trade name, plan), each guarded by its source permission
        $this->assertCount(count($registry) + count(LiveCockpitDeviceApplication::CELEBRATION_CAPABILITIES), $app->capabilities());
        foreach (LiveCockpitDeviceApplication::CELEBRATION_CAPABILITIES as $capability => $permission) {
            $this->assertSame($permission, $app->capabilities()[$capability]['permission']);
            foreach ($this->locales() as $lang => $l) {
                $this->assertNotEmpty(data_get($l, $app->capabilities()[$capability]['label']), "$lang $capability label");
            }
        }
        foreach ($registry as $key => $m) {
            $this->assertSame(['label' => "liveCockpit.metrics.$key.label", 'permission' => $m->permission, 'group' => $m->family], $app->capabilities()["cockpit.metric.$key"]);
        }
        $op = $this->operator(['manage_devices', 'view_devices']);
        $listed = collect($this->actingAs($op, 'platform')->getJson('/api/platform/devices/applications')->assertOk()->json('applications'))->keyBy('key');
        $this->assertSame('finance', collect($listed[LiveCockpitDeviceApplication::KEY]['capabilities'])->firstWhere('key', 'cockpit.metric.billing.mrr')['group']);
        foreach ($this->locales() as $lang => $l) {
            $this->assertNotEmpty($l['devices']['applications']['live_cockpit'] ?? null, "$lang application label");
        }
    }

    public function test_a_screen_shows_exactly_its_granted_metrics_two_screens_differ_and_values_equal_platform(): void
    {
        Company::create(['name' => 'A', 'slug' => 'a-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'status' => 'active']);
        $op = $this->operator(['manage_devices', 'view_devices', 'view_live_cockpit', 'view_companies', 'view_billing']);
        [, $sales] = $this->screen($op, ['companies.total', 'companies.active']);
        [, $finance] = $this->screen($op, ['billing.mrr']);

        $a = $this->metrics($sales)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['companies.total', 'companies.active'], $a->json('granted'), 'in the registry order, not alphabetical');
        $this->assertSame(['companies.total', 'companies.active'], array_column($a->json('metrics'), 'key'));
        $this->assertSame('polling', $a->json('transport'), 'never presented as live before LC-2');
        $this->assertSame(['billing.mrr'], array_column($this->metrics($finance)->assertOk()->json('metrics'), 'key'));

        $platform = collect($this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics?keys[]=companies.total')->json('metrics'))->keyBy('key');
        $this->assertSame($platform['companies.total']['value'], $a->json('metrics.0.value'), 'one registry, one cache : the same number');
        $this->assertSame($platform['companies.total']['as_of'], $a->json('metrics.0.as_of'));
    }

    public function test_an_approver_can_not_grant_a_metric_they_can_not_see_and_an_unknown_metric_is_refused(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices', 'view_companies']);
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'iPhone', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        foreach (['cockpit.metric.billing.mrr', 'cockpit.metric.does.not.exist'] as $cap) {
            $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
                'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Écran', 'application_key' => LiveCockpitDeviceApplication::KEY,
                'capabilities' => [$cap], 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
            ])->assertStatus(422);
        }
    }

    public function test_metrics_are_changed_without_re_pairing_with_a_fresh_factor_audited_and_applied_at_once(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices', 'view_companies', 'view_billing']);
        [$device, $access] = $this->screen($op, ['companies.total']);
        $version = (int) $device->config_version;
        $url = "/api/platform/devices/{$device->public_id}/capabilities";
        $caps = ['cockpit.metric.billing.mrr', 'cockpit.metric.companies.active'];

        $this->actingAs($op, 'platform')->putJson($url, ['capabilities' => $caps, 'code' => '000000'])->assertStatus(422)->assertJsonPath('error', 'second_factor_required');
        $this->actingAs($op, 'platform')->putJson($url, ['capabilities' => $caps, 'code' => $this->otp($op)])->assertOk();

        $this->assertSame(['companies.active', 'billing.mrr'], $this->metrics($access)->assertOk()->json('granted'), 'same token, new content : no re-pairing');
        $this->assertNotContains('companies.total', array_column($this->metrics($access)->json('metrics'), 'key'), 'a withdrawn metric is gone at once');
        $this->assertSame($version + 1, (int) $device->fresh()->config_version, 'the screen learns its content changed');
        $log = PlatformAuditLog::where('action', AuditAction::DEVICE_CAPABILITIES_CHANGED)->firstOrFail();
        $this->assertContains('cockpit.metric.companies.total', $log->diff_before['capabilities']);

        // another operator may not grant what they can not see ; manage_devices alone is not enough
        $limited = $this->operator(['manage_devices', 'view_devices', 'view_companies']);
        $this->actingAs($limited, 'platform')->putJson($url, ['capabilities' => ['cockpit.metric.billing.arr'], 'code' => $this->otp($limited)])->assertStatus(422);
        $this->actingAs($this->operator(['view_devices']), 'platform')->putJson($url, ['capabilities' => [], 'code' => '123456'])->assertForbidden();
    }

    public function test_the_responsible_operator_must_still_cover_a_new_selection(): void
    {
        $responsible = $this->operator(['manage_devices', 'view_devices', 'view_companies']);
        [$device] = $this->screen($responsible, ['companies.total']);
        $other = $this->operator(['manage_devices', 'view_devices', 'view_companies', 'view_billing']);
        $this->actingAs($other, 'platform')->putJson("/api/platform/devices/{$device->public_id}/capabilities", ['capabilities' => ['cockpit.metric.billing.mrr'], 'code' => $this->otp($other)])
            ->assertStatus(422);
        $this->assertSame(['cockpit.metric.companies.total', 'device.config.read', 'device.heartbeat'], $device->fresh()->capabilities, 'unchanged');
    }

    public function test_a_right_withdrawn_from_the_responsible_empties_the_screen_at_the_next_request(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices', 'view_billing']);
        [, $access] = $this->screen($op, ['billing.mrr']);
        $this->metrics($access)->assertOk();
        $op->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        // ADR-967.15 : its only indicator withdrawn, the screen becomes the generic display — no cockpit data at all
        $this->metrics($access)->assertStatus(403)->assertJsonMissingPath('metrics');
    }

    public function test_a_right_withdrawn_keeps_the_screen_with_its_other_indicators(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [, $access] = $this->screen($op, ['billing.mrr', 'companies.total']);
        $op->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        $this->assertSame(['companies.total'], array_column($this->metrics($access)->assertOk()->json('metrics'), 'key'));
    }

    public function test_suspension_revocation_and_module_switches_close_the_screen(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices', 'view_companies']);
        [$device, $access] = $this->screen($op, ['companies.total']);
        PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => false]);
        $this->metrics($access)->assertStatus(503)->assertJsonPath('error', 'module_inactive');
        PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => true]);
        $this->metrics($access)->assertOk();

        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$device->public_id}/suspend", ['reason' => 'test'])->assertOk();
        $this->metrics($access)->assertStatus(401);

        [$second, $access2] = $this->screen($op, ['companies.total']);
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/{$second->public_id}/revoke", ['reason' => 'test', 'code' => $this->otp($op)])->assertOk();
        $this->metrics($access2)->assertStatus(401);
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/{$second->public_id}/capabilities", ['capabilities' => [], 'code' => $this->otp($op)])->assertStatus(422);
    }

    public function test_a_device_of_another_application_or_without_token_reads_nothing(): void
    {
        $this->getJson('/api/device/cockpit/metrics')->assertStatus(401);
        $op = $this->operator(['manage_devices', 'view_devices']);
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Shell', 'app_version' => '1.0.0']])->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", ['user_code' => $started['user_code'], 'code' => $this->otp($op),
            'name' => 'Shell', 'application_key' => 'display_shell', 'capabilities' => [], 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true])->assertOk();
        $this->travel(6)->seconds();
        $access = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->json('access_token');
        $this->metrics($access)->assertStatus(403)->assertJsonPath('error', 'application_mismatch');
    }

    private function locales(): array
    {
        return ['fr' => json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/fr.json')), true),
            'en' => json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/en.json')), true)];
    }

    /** ADR-967.8 — the device shell routes to the application's page without naming any application (discovered views). */
    public function test_the_device_shell_routes_generically_to_discovered_application_views(): void
    {
        $shell = file_get_contents(resource_path('js/pages/display.vue'));
        $this->assertStringContainsString("path: '/display/:application?'", $shell, 'one page : entry point and application pages');
        $this->assertStringContainsString('displayForApplication', $shell);
        $this->assertDoesNotMatchRegularExpression('/live_cockpit|live-cockpit|cockpit|metric/i', $shell, 'the Device Manager never names an application');

        $registry = file_get_contents(resource_path('js/core/devices/deviceDisplays.js'));
        $this->assertStringContainsString("import.meta.glob('@/modules/**/device-display.js'", $registry);

        $declared = file_get_contents(resource_path('js/modules/platform-admin/live-cockpit/device-display.js'));
        $this->assertStringContainsString("application: '".\App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::KEY."'", $declared, 'the view is declared by its module, keyed by the device application');
    }

}
