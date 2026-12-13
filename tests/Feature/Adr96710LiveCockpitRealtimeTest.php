<?php

namespace Tests\Feature;

use App\Core\Alerts\PlatformAlert;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\Models\Device;
use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Live\Platform\PlatformLiveEvents;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetric;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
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
 * ADR-967.10 (LC-2) — Live Cockpit realtime : the durable Platform journal (transactional capture, sequence after
 * commit, dedup, recovery), the authorised feed (opaque cursor, no replay, resync, permission / granted metric checked
 * at READ time), signal-only channels and their authorisation, the cache race guard and the synchronous beat.
 */
class Adr96710LiveCockpitRealtimeTest extends TestCase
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
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Live', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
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

    /** A Live Cockpit screen granted $metrics : [device, access token]. */
    private function screen(PlatformUser $op, array $metrics): array
    {
        $started = $this->postJson('/api/device/pair/start', ['device' => ['kind' => 'web', 'model' => 'Wall TV', 'app_version' => '1.0.0']])->assertOk()->json();
        $pairing = $this->actingAs($op, 'platform')->postJson('/api/platform/devices/pairings/lookup', ['user_code' => $started['user_code']])->json('pairing.id');
        $this->actingAs($op, 'platform')->postJson("/api/platform/devices/pairings/$pairing/approve", [
            'user_code' => $started['user_code'], 'code' => $this->otp($op), 'name' => 'Ecran '.Str::random(3), 'application_key' => LiveCockpitDeviceApplication::KEY,
            'capabilities' => array_map(fn ($k) => LiveCockpitDeviceApplication::PREFIX.$k, $metrics), 'auth_mode' => $started['auth_mode'], 'code_confirmed' => true,
        ])->assertOk();
        $this->travel(6)->seconds();
        $tokens = $this->postJson('/api/device/pair/token', ['device_code' => $started['device_code']])->assertOk()->json();

        return [Device::where('public_id', $tokens['device']['id'])->first(), $tokens['access_token']];
    }

    private function asDevice(string $access): static
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"]);
    }

    private function company(string $k = 'A'): Company
    {
        return Company::create(['name' => "Fictive $k", 'slug' => 'fictive-'.strtolower($k).Str::lower(Str::random(4)), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
    }

    private function pay(Company $c, int $cents, string $status = 'succeeded'): Payment
    {
        $inv = Invoice::create(['company_id' => $c->id, 'number' => 'LC2-'.Str::random(6), 'amount' => $cents, 'subtotal' => $cents, 'tax_amount' => 0, 'tax_rate_bps' => 0,
            'currency' => 'EUR', 'status' => 'open', 'issued_at' => now()]);

        return Payment::create(['invoice_id' => $inv->id, 'company_id' => $c->id, 'amount' => $cents, 'currency' => 'EUR', 'status' => $status, 'provider' => 'internal']);
    }

    private function types(): array
    {
        return PlatformLiveEvent::query()->orderBy('id')->pluck('type')->all();
    }

    public function test_capture_is_transactional_sequenced_after_commit_deduplicated_and_dispatched(): void
    {
        $seen = [];
        PlatformLiveEvents::consume('test-probe', function (PlatformLiveEvent $e) use (&$seen) {
            $seen[] = [$e->type, $e->seq];
        });

        // a rolled back business change leaves no fact
        try {
            DB::transaction(function () {
                PlatformLiveEvents::record('test.fact', 'test:rollback', 'info', null, []);
                throw new \RuntimeException('business failure');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, PlatformLiveEvent::count(), 'rollback : nothing journaled');

        // inside a transaction : pending (no seq) until the commit, then numbered and dispatched
        DB::transaction(function () {
            PlatformLiveEvents::record('test.fact', 'test:one', 'info', null, ['k.a']);
            PlatformLiveEvents::record('test.fact', 'test:one', 'info', null, ['k.a']); // same fact twice
            PlatformLiveEvents::record('test.fact', 'test:two', 'success', null, ['k.b']);
            $this->assertSame(0, PlatformLiveEvent::whereNotNull('seq')->count(), 'no number before the commit');
        });
        $rows = PlatformLiveEvent::orderBy('seq')->get();
        $this->assertCount(2, $rows, 'dedup : a fact is journaled once');
        $this->assertSame([1, 2], $rows->pluck('seq')->all(), 'contiguous order of commit');
        $this->assertTrue($rows->every(fn ($r) => $r->dispatched_at !== null));
        $this->assertSame([['test.fact', 1], ['test.fact', 2]], $seen);
        $this->assertSame(2, PlatformLiveEvents::head());

        // a crash between commit and dispatch : the beat recovers it
        DB::table('platform_live_events')->insert(['uuid' => (string) Str::uuid(), 'type' => 'test.fact', 'priority' => 'info', 'dedup_key' => 'test:crashed',
            'metric_keys' => '[]', 'occurred_at' => now(), 'created_at' => now()]);
        $this->artisan('cockpit:refresh')->assertSuccessful();
        $this->assertSame(3, PlatformLiveEvent::where('dedup_key', 'test:crashed')->value('seq'));
        $this->assertNotNull(PlatformLiveEvent::where('dedup_key', 'test:crashed')->value('dispatched_at'));
        $this->assertSame(['test.fact', 3], end($seen));
    }

    public function test_business_facts_are_captured_from_model_hooks_without_personal_data(): void
    {
        $c = $this->company();
        $this->pay($c, 12500);
        $this->pay($c, 3000, 'failed');
        PlatformAlert::create(['source' => 'test', 'type' => 'test.alert', 'severity' => 'critical', 'status' => 'active', 'title' => 'Boom', 'fingerprint' => 'fp-'.uniqid()]);
        PlatformAlert::create(['source' => 'test', 'type' => 'test.info', 'severity' => 'info', 'status' => 'active', 'title' => 'Noise', 'fingerprint' => 'fp-'.uniqid()]);
        PlatformAlert::where('severity', 'critical')->first()->resolve();

        $types = $this->types();
        foreach (['company.created', 'payment.succeeded', 'payment.failed', 'incident.opened', 'incident.resolved'] as $t) {
            $this->assertContains($t, $types);
        }
        $this->assertSame(1, PlatformLiveEvent::where('type', 'incident.opened')->count(), 'info alerts are not incidents');

        $paid = PlatformLiveEvent::where('type', 'payment.succeeded')->first();
        $this->assertSame('celebration', $paid->priority);
        $this->assertSame('view_billing', $paid->required_permission);
        $payload = $paid->payload;
        ksort($payload); // a MySQL JSON column normalises the key order : the content is what counts
        $this->assertSame(['amount_cents' => 12500, 'currency' => 'EUR'], $payload);
        $this->assertContains('billing.collected_30d', $paid->metric_keys);
        $this->assertSame(['id', 'seq', 'type', 'priority', 'metrics', 'payload', 'occurred_at'], array_keys($paid->toWire()), 'no dedup key, no internal id on the wire');
        $this->assertStringNotContainsString('Fictive', json_encode(PlatformLiveEvent::all()->map->toWire()), 'no company name');

        // the same payment saved again is not a second fact
        Payment::first()->update(['status' => 'succeeded']);
        $this->assertSame(1, PlatformLiveEvent::where('type', 'payment.succeeded')->count());
    }

    public function test_feed_opaque_cursor_no_replay_resync_and_permission_at_read_time(): void
    {
        $billing = $this->operator(['view_live_cockpit', 'view_billing', 'view_companies']);
        $companies = $this->operator(['view_live_cockpit', 'view_companies']);
        $this->pay($this->company('Old'), 100);                                              // before the reader connected

        $first = $this->actingAs($billing, 'platform')->getJson('/api/platform/cockpit/events')->assertOk()->json();
        $this->assertStringContainsString('no-store', $this->actingAs($billing, 'platform')->getJson('/api/platform/cockpit/events')->headers->get('Cache-Control'));
        $this->assertSame([], $first['events'], 'first connection : nothing replayed (no celebration of the past)');
        $this->assertSame('polling', $first['transport'], 'realtime not enabled : polling, said so');
        $this->assertNull($first['realtime']);
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', $first['cursor'], 'opaque cursor');

        $c = $this->company('New');
        $this->pay($c, 4200);

        $page = $this->actingAs($billing, 'platform')->getJson('/api/platform/cockpit/events?since='.$first['cursor'])->assertOk()->json();
        $this->assertSame(['company.created', 'payment.succeeded'], array_column($page['events'], 'type'));
        $this->assertFalse($page['has_more']);
        $again = $this->actingAs($billing, 'platform')->getJson('/api/platform/cockpit/events?since='.$page['cursor'])->json();
        $this->assertSame([], $again['events'], 'the cursor moves forward : no duplicate');

        $limited = $this->actingAs($companies, 'platform')->getJson('/api/platform/cockpit/events?since='.$first['cursor'])->json();
        $this->assertSame(['company.created'], array_column($limited['events'], 'type'), 'billing facts hidden without view_billing');
        $this->assertSame($page['cursor'], $limited['cursor'], 'the cursor advances over hidden facts too');

        // withdrawal : evaluated at read time
        $billing->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        $billing->unsetRelation('roles');
        app('auth')->forgetGuards();
        $after = $this->actingAs($billing->fresh(), 'platform')->getJson('/api/platform/cockpit/events?since='.$first['cursor'])->json();
        $this->assertNotContains('payment.succeeded', array_column($after['events'], 'type'));

        // unreadable, future or purged cursor : resync
        foreach (['garbage!', PlatformLiveEvents::cursor(999)] as $bad) {
            $r = $this->actingAs($companies, 'platform')->getJson('/api/platform/cockpit/events?since='.urlencode($bad))->assertOk()->json();
            $this->assertTrue($r['resync_required']);
            $this->assertSame(PlatformLiveEvents::cursor(PlatformLiveEvents::head()), $r['cursor']);
        }
        PlatformLiveEvent::where('seq', '<=', 2)->delete();
        $this->assertTrue($this->actingAs($companies, 'platform')->getJson('/api/platform/cockpit/events?since='.PlatformLiveEvents::cursor(1))->json('resync_required'));

        // pagination
        for ($i = 0; $i < 105; $i++) {
            PlatformLiveEvents::record('test.fact', "test:page:$i", 'info', 'view_companies', []);
        }
        $p1 = $this->actingAs($companies, 'platform')->getJson('/api/platform/cockpit/events?since='.$page['cursor'])->json();
        $this->assertCount(100, $p1['events']);
        $this->assertTrue($p1['has_more']);
        $p2 = $this->actingAs($companies, 'platform')->getJson('/api/platform/cockpit/events?since='.$p1['cursor'])->json();
        $this->assertCount(5, $p2['events']);
        $this->assertFalse($p2['has_more']);

        $this->actingAs($this->operator(['view_billing']), 'platform')->getJson('/api/platform/cockpit/events')->assertForbidden();
    }

    public function test_device_reads_only_the_facts_of_its_granted_metrics_now(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device, $access] = $this->screen($op, ['companies.total']);

        $start = $this->asDevice($access)->getJson('/api/device/cockpit/events')->assertOk()->json();
        $this->assertSame([], $start['events']);
        $this->assertSame('private-device.'.$device->public_id, $start['channel']);

        $c = $this->company('Dev');
        $this->pay($c, 990);
        $page = $this->asDevice($access)->getJson('/api/device/cockpit/events?since='.$start['cursor'])->assertOk()->json();
        $this->assertSame(['company.created'], array_column($page['events'], 'type'), 'payment facts : billing metrics not granted');

        // the grant changes : read at once, nothing else needed
        $device->forceFill(['capabilities' => [LiveCockpitDeviceApplication::PREFIX.'billing.collected_30d', 'device.config.read', 'device.heartbeat']])->save();
        $page2 = $this->asDevice($access)->getJson('/api/device/cockpit/events?since='.$start['cursor'])->json();
        $this->assertSame(['payment.succeeded'], array_column($page2['events'], 'type'));

        // a display shell device is not a cockpit : its cockpit grants are not declared by its application → withdrawn at
        // its next request (ADR-967.15), and the cockpit feed refuses another application
        $device->forceFill(['application_key' => 'display_shell'])->save();
        $this->asDevice($access)->getJson('/api/device/cockpit/events')->assertForbidden()->assertJsonPath('error', 'application_mismatch');
        $this->assertSame(['device.config.read', 'device.heartbeat'], $device->fresh()->capabilities);
    }

    public function test_channel_authorisation_device_and_platform_only_when_realtime_is_enabled(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device, $access] = $this->screen($op, ['companies.total']);
        [$other] = $this->screen($op, ['companies.total']);
        $body = fn (string $ch) => ['socket_id' => '1234.5678', 'channel_name' => $ch];

        $this->asDevice($access)->postJson('/api/device/broadcasting/auth', $body('private-device.'.$device->public_id))->assertNotFound();

        config(['live_cockpit.realtime' => true, 'broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'lc-key',
            'broadcasting.connections.reverb.secret' => 'lc-secret', 'live_cockpit.client.host' => 'ws.leezr-lc.test']);

        $ok = $this->asDevice($access)->postJson('/api/device/broadcasting/auth', $body('private-device.'.$device->public_id))->assertOk()->json('auth');
        $this->assertSame('lc-key:'.hash_hmac('sha256', '1234.5678:private-device.'.$device->public_id, 'lc-secret'), $ok);
        $this->asDevice($access)->postJson('/api/device/broadcasting/auth', $body('private-device.'.$other->public_id))->assertForbidden();
        $this->asDevice($access)->postJson('/api/device/broadcasting/auth', $body('private-platform.cockpit.p.view_billing'))->assertForbidden();
        $this->asDevice($access)->postJson('/api/device/broadcasting/auth', ['socket_id' => 'x', 'channel_name' => 'private-device.'.$device->public_id])->assertUnprocessable();

        $companiesOnly = $this->operator(['view_live_cockpit', 'view_companies']);
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->actingAs($companiesOnly, 'platform')->postJson('/api/platform/broadcasting/auth', $body('private-platform.cockpit.p.view_companies'))->assertOk();
        $this->actingAs($companiesOnly, 'platform')->postJson('/api/platform/broadcasting/auth', $body('private-platform.cockpit.p.view_billing'))->assertForbidden();
        $this->actingAs($companiesOnly, 'platform')->postJson('/api/platform/broadcasting/auth', $body('private-device.'.$device->public_id))->assertForbidden();

        $events = $this->asDevice($access)->getJson('/api/device/cockpit/events')->json();
        $this->assertSame('reverb', $events['transport']);
        $this->assertSame(['key' => 'lc-key', 'host' => 'ws.leezr-lc.test', 'port' => 443, 'scheme' => 'https'], $events['realtime']);
        $this->assertStringNotContainsString('lc-secret', json_encode($events), 'the secret never leaves the server');
    }

    public function test_cache_generation_guard_an_older_computation_never_overwrites_a_newer_fact(): void
    {
        $cache = app(CockpitMetricCache::class);
        $calls = 0;
        $metric = null;
        $metric = new CockpitMetric('test.race', 'commercial', 'count', 'now', 'exact', 'view_companies', 'test', 300, function () use (&$calls, $cache) {
            $calls++;
            if ($calls === 1) {
                $cache->forget('test.race'); // a business fact lands while this computation runs on old data
            }

            return ['value' => $calls];
        });

        $this->assertSame(1, $cache->read($metric)['value'], 'served once');
        $this->assertSame(2, $cache->read($metric)['value'], 'but not kept as fresh : recomputed at the next read');
        $this->assertSame(2, $cache->read($metric)['value'], 'now fresh');
        $this->assertSame(2, $calls);
    }

    public function test_beat_reads_only_displayed_metrics_and_purges_old_facts(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device] = $this->screen($op, ['companies.total']);
        $device->forceFill(['last_seen_at' => now()])->save();

        $this->artisan('cockpit:refresh')->expectsOutputToContain('displayed metrics 1')->assertSuccessful();
        $this->assertNotNull(Cache::get('cockpit:beat:companies.total'));
        $this->assertNull(Cache::get('cockpit:beat:billing.mrr'), 'a metric nobody displays is not computed');

        $device->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
        $this->artisan('cockpit:refresh')->expectsOutputToContain('displayed metrics 0')->assertSuccessful();

        PlatformLiveEvents::record('test.old', 'test:old', 'info', null, []);
        PlatformLiveEvent::where('dedup_key', 'test:old')->update(['occurred_at' => now()->subDays(30)]);
        Cache::forget('cockpit:retention:hourly');
        $this->artisan('cockpit:refresh')->assertSuccessful();
        $this->assertSame(0, PlatformLiveEvent::where('dedup_key', 'test:old')->count());
    }

    public function test_fresh_factor_only_when_access_is_extended_decided_by_the_server(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device] = $this->screen($op, ['companies.total', 'companies.active', 'billing.mrr']);
        $p = LiveCockpitDeviceApplication::PREFIX;
        $url = "/api/platform/devices/{$device->public_id}/capabilities";
        $as = fn () => $this->actingAs($op, 'platform');

        // withdrawing : no second factor, audited, version bumped
        $v = (int) $device->fresh()->config_version;
        $as()->putJson($url, ['capabilities' => [$p.'companies.total', $p.'companies.active']])->assertOk();
        $this->assertNotContains($p.'billing.mrr', $device->fresh()->capabilities);
        $this->assertSame($v + 1, (int) $device->fresh()->config_version);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => \App\Core\Audit\AuditAction::DEVICE_CAPABILITIES_CHANGED, 'target_id' => $device->public_id]);

        // adding one back : refused without a fresh factor, nothing changed
        $as()->putJson($url, ['capabilities' => [$p.'companies.total', $p.'companies.active', $p.'billing.mrr']])
            ->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);
        $this->assertNotContains($p.'billing.mrr', $device->fresh()->capabilities);
        // a swap (one out, one in) is an extension too
        $as()->putJson($url, ['capabilities' => [$p.'companies.total', $p.'billing.mrr']])->assertStatus(422);

        // with a fresh factor : accepted
        $as()->putJson($url, ['capabilities' => [$p.'companies.total', $p.'companies.active', $p.'billing.mrr'], 'code' => $this->otp($op)])->assertOk();
        $this->assertContains($p.'billing.mrr', $device->fresh()->capabilities);

        // a code given is ALWAYS verified, even for a withdrawal
        $as()->putJson($url, ['capabilities' => [$p.'companies.total'], 'code' => '000000'])->assertStatus(422);
        $this->assertContains($p.'billing.mrr', $device->fresh()->capabilities);

        // another application : sensitive, whatever the capabilities
        $as()->putJson($url, ['capabilities' => [], 'application_key' => 'display_shell'])->assertStatus(422)->assertJson(['error' => 'fresh_factor_required']);
        $this->assertSame(LiveCockpitDeviceApplication::KEY, $device->fresh()->application_key);

        // the lifecycle decides on the locked row : without the verified flag, an extension never passes
        $this->expectException(\App\Core\Devices\FreshFactorRequired::class);
        app(\App\Modules\Platform\Devices\PlatformDeviceOperations::class)->changeCapabilities($op, $device->fresh(), [$p.'companies.total', $p.'companies.active', $p.'billing.mrr', $p.'billing.arr']);
    }

    public function test_display_layout_orders_and_hides_within_the_grant_without_second_factor(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$device, $access] = $this->screen($op, ['companies.total', 'companies.active', 'billing.mrr']);
        $url = "/api/platform/devices/{$device->public_id}/display";
        $v = (int) $device->fresh()->config_version;

        $this->actingAs($op, 'platform')->putJson($url, ['order' => ['billing.mrr', 'companies.total'], 'hidden' => ['companies.active']])
            ->assertOk()->assertJsonPath('display.order', ['billing.mrr', 'companies.total']);
        $this->assertSame($v + 1, (int) $device->fresh()->config_version, 'the screen picks the layout at its next heartbeat');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => \App\Core\Audit\AuditAction::DEVICE_DISPLAY_CHANGED, 'target_id' => $device->public_id]);
        $this->actingAs($op, 'platform')->getJson("/api/platform/devices/{$device->public_id}")->assertJsonPath('device.display.hidden', ['companies.active']);

        // the screen : operator's order, hidden one gone, grant unchanged
        $r = $this->asDevice($access)->getJson('/api/device/cockpit/metrics')->assertOk();
        $this->assertSame(['billing.mrr', 'companies.total'], array_column($r->json('metrics'), 'key'));
        $this->assertTrue($r->json('ordered'));
        $this->assertContains('companies.active', $r->json('granted'));

        // never beyond the grant
        app('auth')->forgetGuards();
        $this->actingAs($op, 'platform')->putJson($url, ['order' => ['billing.arr'], 'hidden' => []])->assertStatus(422);
        $this->actingAs($op, 'platform')->putJson($url, ['order' => [], 'hidden' => ['billing.arr']])->assertStatus(422);

        // a reader (view_devices only) can not arrange a screen
        $reader = $this->operator(['view_live_cockpit', 'view_devices']);
        app('auth')->forgetGuards();
        $this->actingAs($reader, 'platform')->putJson($url, ['order' => [], 'hidden' => []])->assertForbidden();

        // a capability withdrawn later drops out of the layout by itself (never re-granted by it)
        app('auth')->forgetGuards();
        $p = LiveCockpitDeviceApplication::PREFIX;
        $this->actingAs($op, 'platform')->putJson("/api/platform/devices/{$device->public_id}/capabilities", ['capabilities' => [$p.'companies.total', $p.'companies.active']])->assertOk();
        $r = $this->asDevice($access)->getJson('/api/device/cockpit/metrics')->assertOk();
        $this->assertSame(['companies.total'], array_column($r->json('metrics'), 'key'));
    }

    /** Captures what would leave for Reverb : channel => list of [event name, payload]. */
    private function spyBroadcasts(): \ArrayObject
    {
        $sent = new \ArrayObject;
        config(['live_cockpit.realtime' => true, 'broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'lc2-test', 'live_cockpit.client.host' => 'ws.test']);
        $manager = app(\Illuminate\Broadcasting\BroadcastManager::class);
        $manager->extend('reverb', fn () => new class($sent) extends \Illuminate\Broadcasting\Broadcasters\Broadcaster
        {
            public function __construct(private \ArrayObject $sent) {}

            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                foreach ($channels as $c) {
                    $list = $this->sent[(string) $c] ?? [];
                    $list[] = [$event, $payload];
                    $this->sent[(string) $c] = $list;
                }
            }
        });
        $manager->purge('reverb');

        return $sent;
    }

    public function test_signals_carry_no_value_and_never_reach_a_withdrawn_or_revoked_screen(): void
    {
        $op = $this->operator(['view_live_cockpit', 'manage_devices', 'view_devices', 'view_billing', 'view_companies']);
        [$billingScreen] = $this->screen($op, ['billing.collected_30d']);
        [$companyScreen] = $this->screen($op, ['companies.total']);
        [$revoked] = $this->screen($op, ['billing.collected_30d']);
        $revoked->forceFill(['status' => 'revoked'])->saveQuietly();
        $company = $this->company('Sig');

        $sent = $this->spyBroadcasts();
        $this->pay($company, 4321);

        $billingCh = 'private-device.'.$billingScreen->public_id;
        $this->assertArrayHasKey($billingCh, $sent->getArrayCopy(), 'the granted screen is signalled');
        $this->assertArrayNotHasKey('private-device.'.$revoked->public_id, $sent->getArrayCopy(), 'a revoked screen is never signalled');
        $leak = collect($sent['private-device.'.$companyScreen->public_id] ?? [])->filter(fn ($s) => in_array('billing.collected_30d', $s[1]['metrics'] ?? [], true));
        $this->assertCount(0, $leak, 'a screen without the billing metric learns nothing of the payment');

        // the signal itself : a head and metric keys, never an amount, a currency, a name or an identifier
        $all = json_encode($sent->getArrayCopy());
        $this->assertStringNotContainsString('4321', $all);
        $this->assertStringNotContainsString('43.21', $all);
        $this->assertStringNotContainsString('EUR', $all);
        $this->assertStringNotContainsString('Fictive', $all);
        foreach ($sent[$billingCh] as [$name, $payload]) {
            $this->assertSame([], array_diff(array_keys($payload), ['head', 'metrics', 'emitted_at', 'socket']), "$name carries only head + metric keys");
        }

        // the grant is withdrawn : the next payment signals nothing about billing to that screen
        $billingScreen->forceFill(['capabilities' => [LiveCockpitDeviceApplication::PREFIX.'companies.total']])->saveQuietly();
        $sent->exchangeArray([]);
        $this->pay($company, 1000);
        $after = collect($sent[$billingCh] ?? [])->filter(fn ($s) => in_array('billing.collected_30d', $s[1]['metrics'] ?? [], true));
        $this->assertCount(0, $after, 'a withdrawn grant stops the signals at once');
    }
}
