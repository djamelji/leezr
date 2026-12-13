<?php

namespace Tests\Feature;

use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\Subscription;
use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\Models\Device;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Modules\Platform\LiveCockpit\Live\CockpitCelebrationDetails;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication as App;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Mission 2 (ChatGPT D2-E) — the celebrations' optional details : the trade name (cockpit.celebration.company_name,
 * view_companies) and the plan / billing period (cockpit.celebration.subscription, view_billing). Off by default, two
 * separate capabilities, extended only with a fresh second factor, added by the server at READ time for the screen that
 * holds them NOW — never in the journal, never in a signal ; withdrawn → gone at the next read.
 */
class M2CelebrationDetailsTest extends TestCase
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
        \App\Core\Plans\Plan::query()->firstOrCreate(['key' => 'pro'], ['name' => 'Pro', 'level' => 2, 'price_monthly' => 4900, 'price_yearly' => 49000, 'is_active' => true]);
    }

    private function operator(array $perms): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Cel', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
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

    /** @return array{0: Device, 1: string} */
    private function screen(PlatformUser $op, array $capabilities): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Wall TV', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Ecran '.Str::random(3), 'application_key' => App::KEY,
            'capabilities' => $capabilities, 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token']];
    }

    private function read(string $access, ?string $cursor = null): array
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"])->getJson('/api/device/cockpit/events'.($cursor ? '?since='.$cursor : ''))->assertOk()->json();
    }

    private function company(): Company
    {
        return Company::create(['name' => 'Nova Services Fictive', 'slug' => 'nova-'.Str::lower(Str::random(6)), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
    }

    private function pay(Company $c, int $cents): Payment
    {
        $inv = Invoice::create(['company_id' => $c->id, 'number' => 'M2C-'.Str::random(6), 'amount' => $cents, 'subtotal' => $cents, 'tax_amount' => 0, 'tax_rate_bps' => 0,
            'currency' => 'EUR', 'status' => 'open', 'issued_at' => now()]);

        return Payment::create(['invoice_id' => $inv->id, 'company_id' => $c->id, 'amount' => $cents, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'internal']);
    }

    private const METRICS = [App::PREFIX.'companies.total', App::PREFIX.'billing.collected_month'];

    private const ALL = ['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies'];

    public function test_the_two_capabilities_are_declared_separately_with_their_own_permission(): void
    {
        $caps = app(App::class)->capabilities();

        $this->assertSame('view_companies', $caps[App::CELEBRATION_COMPANY_NAME]['permission']);
        $this->assertSame('view_billing', $caps[App::CELEBRATION_SUBSCRIPTION]['permission']);
        $this->assertSame('celebrations', $caps[App::CELEBRATION_COMPANY_NAME]['group']);
        $this->assertNotContains(App::CELEBRATION_COMPANY_NAME, App::metricKeys(array_keys($caps)), 'not a metric');
    }

    public function test_off_by_default_the_celebration_names_nobody(): void
    {
        [, $access] = $this->screen($this->operator(self::ALL), self::METRICS);
        $start = $this->read($access);
        $this->pay($this->company(), 4900);

        $events = $this->read($access, $start['cursor'])['events'];
        $this->assertSame(['company.created', 'payment.succeeded'], array_column($events, 'type'));
        foreach ($events as $e) {
            $this->assertArrayNotHasKey('details', $e);
        }
        $this->assertStringNotContainsString('Nova', json_encode($events));
    }

    public function test_a_celebration_reaches_a_screen_allowed_to_receive_it_whatever_it_shows(): void
    {
        // owner on DEV : his TV showed finance charts only — the new company was never celebrated there
        $op = $this->operator(self::ALL);
        [, $finance] = $this->screen($op, [App::PREFIX.'billing.mrr', App::CELEBRATE_COMPANY_CREATED]);
        [, $silent] = $this->screen($op, [App::PREFIX.'billing.mrr']);
        $a = $this->read($finance);
        $b = $this->read($silent);
        $this->pay($this->company(), 4900);

        // the company is celebrated where it is allowed, not elsewhere ; the payment (no indicator, no capability) nowhere
        $this->assertSame(['company.created'], array_column($this->read($finance, $a['cursor'])['events'], 'type'));
        $this->assertSame([], $this->read($silent, $b['cursor'])['events']);

        // anonymous unless the name is granted too ; the screen is told what it celebrates
        $this->assertStringNotContainsString('Nova', json_encode($this->read($finance, $a['cursor'])));
        app('auth')->forgetGuards();
        $metrics = $this->withHeaders(['Authorization' => "Bearer $finance"])->getJson('/api/device/cockpit/metrics')->assertOk()->json();
        $this->assertSame(['company.created'], $metrics['celebrations']);
    }

    public function test_a_detail_declares_the_celebrations_it_depends_on(): void
    {
        $caps = app(App::class)->capabilities();
        foreach ([App::CELEBRATION_COMPANY_NAME, App::CELEBRATION_SUBSCRIPTION] as $detail) {
            $this->assertEqualsCanonicalizing(array_keys(App::CELEBRATED_EVENTS), $caps[$detail]['requires']);
        }
        $this->assertArrayNotHasKey('requires', $caps[App::CELEBRATE_COMPANY_CREATED]);
        $this->assertSame(['payment.succeeded'], App::celebratedTypes([App::CELEBRATE_PAYMENT_SUCCEEDED]));
        $this->assertSame([], App::celebratedTypes([App::CELEBRATION_COMPANY_NAME]), 'a detail never lets an event through');
    }

    public function test_each_capability_adds_only_its_own_details_read_now_never_stored(): void
    {
        $op = $this->operator(self::ALL);
        [$device, $access] = $this->screen($op, [...self::METRICS, App::CELEBRATION_COMPANY_NAME]);
        $start = $this->read($access);
        $c = $this->company();
        $this->pay($c, 4900);

        $events = collect($this->read($access, $start['cursor'])['events'])->keyBy('type');
        $this->assertSame(['company' => 'Nova Services Fictive'], $events['company.created']['details']);
        $this->assertSame(['company' => 'Nova Services Fictive'], $events['payment.succeeded']['details']);

        // the plan and period : the other capability, only
        $device->forceFill(['capabilities' => [...self::METRICS, App::CELEBRATION_SUBSCRIPTION, 'device.config.read', 'device.heartbeat']])->save();
        $events = collect($this->read($access, $start['cursor'])['events'])->keyBy('type');
        $this->assertSame(['plan' => 'Pro'], $events['company.created']['details']);

        // never written to the journal
        $this->assertSame(0, DB::table('platform_live_events')->where('payload', 'like', '%Nova%')->count());

        // withdrawn : gone at the next read, the fact itself still shown
        $device->forceFill(['capabilities' => [...self::METRICS, 'device.config.read', 'device.heartbeat']])->save();
        $events = $this->read($access, $start['cursor'])['events'];
        $this->assertCount(2, $events);
        $this->assertArrayNotHasKey('details', $events[0]);
    }

    public function test_extension_needs_a_fresh_factor_and_the_source_permission(): void
    {
        $op = $this->operator(self::ALL);
        [$device] = $this->screen($op, self::METRICS);
        $url = "/api/platform/devices/{$device->public_id}/capabilities";

        $this->actingAs($op, 'platform')->putJson($url, ['capabilities' => [...self::METRICS, App::CELEBRATION_COMPANY_NAME]])
            ->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);
        $this->assertNotContains(App::CELEBRATION_COMPANY_NAME, $device->fresh()->capabilities);

        $this->actingAs($op, 'platform')->putJson($url, ['capabilities' => [...self::METRICS, App::CELEBRATION_COMPANY_NAME], 'code' => $this->otp($op)])->assertOk();
        $this->assertContains(App::CELEBRATION_COMPANY_NAME, $device->fresh()->capabilities);

        // an operator without view_companies can not hand out the trade name
        $billingOnly = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing']);
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Wall TV', 'app_version' => '1.0.0']])->json();
        $pairing = $this->actingAs($billingOnly, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $res = $this->actingAs($billingOnly, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($billingOnly), 'name' => 'Ecran X', 'application_key' => App::KEY,
            'capabilities' => [App::PREFIX.'billing.collected_month', App::CELEBRATION_COMPANY_NAME], 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ]);
        $this->assertContains($res->status(), [403, 422]);
        $this->assertSame(0, Device::query()->whereJsonContains('capabilities', App::CELEBRATION_COMPANY_NAME)->where('name', 'Ecran X')->count());
    }

    public function test_never_another_tenants_entity_a_fact_names_only_its_own_kind_and_company(): void
    {
        \App\Core\Plans\Plan::query()->firstOrCreate(['key' => 'business'], ['name' => 'Business', 'level' => 3, 'price_monthly' => 9900, 'price_yearly' => 99000, 'is_active' => true]);
        $nova = $this->company();
        $other = Company::create(['name' => 'Autre Tenant Fictif', 'slug' => 'autre-'.Str::lower(Str::random(6)), 'plan_key' => 'business', 'jobdomain_key' => 'logistique']);
        $foreign = Subscription::withoutCompanyScope()->create(['company_id' => $other->id, 'plan_key' => 'business', 'interval' => 'yearly', 'status' => 'active', 'provider' => 'internal']);
        $payment = $this->pay($nova, 4900);
        $payment->forceFill(['subscription_id' => $foreign->id])->saveQuietly(); // corrupt link to another tenant's subscription
        $all = [App::CELEBRATION_COMPANY_NAME, App::CELEBRATION_SUBSCRIPTION];
        $fact = fn (string $type, string $key) => new PlatformLiveEvent(['type' => $type, 'dedup_key' => $key]);

        // the payment's company, never the foreign subscription's plan or period
        $details = CockpitCelebrationDetails::for($fact('payment.succeeded', "payment:{$payment->id}:succeeded"), $all);
        $this->assertSame('Nova Services Fictive', $details['company']);
        $this->assertSame('Pro', $details['plan']); // the company's own plan
        $this->assertArrayNotHasKey('interval', $details);

        // a key of another kind is never read for a fact (a payment id taken for a company id, …)
        $this->assertNull(CockpitCelebrationDetails::for($fact('company.created', "payment:{$payment->id}:succeeded"), $all));
        $this->assertNull(CockpitCelebrationDetails::for($fact('payment.succeeded', "company:{$other->id}:created"), $all));
        $this->assertNull(CockpitCelebrationDetails::for($fact('payment.failed', "payment:{$payment->id}:failed"), $all));
        $this->assertNull(CockpitCelebrationDetails::for($fact('payment.succeeded', 'payment:999999:succeeded'), $all));
    }
}
