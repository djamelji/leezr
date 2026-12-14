<?php

namespace Tests\Feature;

use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceAvailability;
use App\Core\Devices\DeviceLifecycle;
use App\Core\Devices\DevicePresence;
use App\Core\Devices\DeviceRetention;
use App\Core\Devices\DeviceSecrets;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use App\Core\Modules\PlatformModule;
use App\Core\Security\SecurityAlert;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ADR-967.3 (DM-1B) — heartbeat, presence, connection episodes, availability alerts, retention purge. */
class Adr9673DeviceSupervisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['devices.applications' => [\Tests\Fixtures\Devices\ScreenApplication::class]]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
        Cache::flush();
    }

    /** An active, covered device with a live access token : [device, plain access token]. */
    private function device(array $attrs = []): array
    {
        $op = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Sup', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['manage_devices', 'view_billing'])->pluck('id')->all());
        $op->roles()->attach($role);
        $device = Device::create(['owner_scope' => 'platform', 'name' => 'Écran '.Str::random(4), 'kind' => 'web', 'auth_mode' => 'native_bearer',
            'status' => DeviceStatus::ACTIVE, 'application_key' => 'screen', 'capabilities' => ['device.heartbeat', 'device.config.read', 'screen.finance'],
            'responsible_user_id' => $op->id, ...$attrs]);
        $plain = DeviceSecrets::token(DeviceSecrets::PREFIX_ACCESS);
        DeviceToken::create(['device_id' => $device->id, 'type' => DeviceToken::ACCESS, 'auth_mode' => 'native_bearer', 'token_hash' => DeviceSecrets::hash($plain),
            'prefix' => DeviceSecrets::displayPrefix($plain), 'family_id' => (string) Str::ulid(), 'expires_at' => now()->addYear(), 'family_expires_at' => now()->addYear()]);

        return [$device, $plain];
    }

    private function beat(string $access, array $payload = []): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $access"])->postJson('/api/device/heartbeat', $payload);
    }

    // ── heartbeat ────────────────────────────────────────────────────────────

    public function test_heartbeat_contract_server_time_and_throttled_writes(): void
    {
        [$device, $access] = $this->device();
        $this->freezeSecond();
        $res = $this->beat($access, ['app_version' => '2.1.0', 'battery' => 80, 'screen' => 'on', 'config_version' => 3])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['server_time', 'next_heartbeat_in', 'config_version'], array_keys($res->json()));
        $this->assertSame(30, $res->json('next_heartbeat_in'));
        $d = $device->fresh();
        $this->assertSame(now()->getTimestamp(), $d->last_seen_at->getTimestamp(), 'server clock only');
        $this->assertSame('2.1.0', $d->app_version);
        $this->assertSame(3, $d->applied_config_version);
        $this->assertEqualsCanonicalizing(['battery' => 80, 'screen' => 'on', 'battery_at' => now()->toIso8601String()], $d->telemetry); // the measure, timestamped by the SERVER

        $this->travel(10)->seconds();
        $this->beat($access, ['battery' => 10])->assertOk();
        $this->assertSame(80, $device->fresh()->telemetry['battery'], 'inside the write window : nothing written');
        $this->travel(20)->seconds();
        $this->beat($access, ['battery' => 10])->assertOk();
        $this->assertSame(10, $device->fresh()->telemetry['battery']);
        $this->assertSame(1, DeviceSession::where('device_id', $device->id)->count());
    }

    public function test_heartbeat_refuses_anonymous_invalid_suspended_revoked_and_bad_payloads(): void
    {
        $this->postJson('/api/device/heartbeat')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer lzd_at_nope'])->postJson('/api/device/heartbeat')->assertStatus(401);
        [$device, $access] = $this->device();
        $this->beat($access, ['battery' => 140])->assertStatus(422)->assertJsonPath('fields', ['battery']);
        $this->beat($access, ['live_cursor' => str_repeat('x', 3000)])->assertStatus(413);
        // a declared « capability » never becomes a right
        $this->beat($access, ['capabilities' => ['screen.health']])->assertOk();
        $this->assertNotContains('screen.health', $device->fresh()->capabilities);

        app(DeviceLifecycle::class)->suspend($device, 'test', DeviceActor::system());
        $this->beat($access)->assertStatus(401)->assertJsonPath('error', 'invalid_token');   // state not disclosed
        [$other, $access2] = $this->device();
        app(DeviceLifecycle::class)->revoke($other, 'test', DeviceActor::system());
        $this->beat($access2)->assertStatus(401)->assertJsonPath('error', 'invalid_token');
    }

    public function test_the_screen_reports_its_real_browser_bounded_and_informative_only(): void
    {
        // Mission 2 (owner's Smart TV) : an embedded browser is diagnosed remotely — its engine and what it lacks
        [$device, $access] = $this->device();
        $ua = 'Mozilla/5.0 (X11; Linux armv7l) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/87.0.4280.88 Safari/537.36 SmartTV';
        $this->beat($access, ['client' => ['ua' => $ua, 'viewport' => '1920x1080', 'dpr' => 1, 'missing' => ['container-queries', 'dvh', 'has']]])->assertOk();
        $client = $device->fresh()->telemetry['client'];
        ksort($client); // a JSON column (MySQL) does not keep the order of the keys
        $this->assertSame(['dpr' => 1, 'missing' => ['container-queries', 'dvh', 'has'], 'ua' => $ua, 'viewport' => '1920x1080'], $client);

        $this->travel(31)->seconds();
        $this->beat($access, ['client' => ['ua' => str_repeat('x', 301)]])->assertStatus(422);
        $this->beat($access, ['client' => ['viewport' => 'huge']])->assertStatus(422);
        $this->beat($access, ['client' => ['missing' => ['anything-else']]])->assertStatus(422);
        $this->beat($access, ['client' => ['secret' => 'x']])->assertStatus(422); // no other key
    }

    // ── presence ─────────────────────────────────────────────────────────────

    public function test_presence_boundaries(): void
    {
        $now = now();
        $this->assertSame('unknown', DevicePresence::of(null));
        $this->assertSame('online', DevicePresence::of($now->copy(), true, $now));
        $this->assertSame('online', DevicePresence::of($now->copy()->subSeconds(89), true, $now));
        $this->assertSame('unstable', DevicePresence::of($now->copy()->subSeconds(90), true, $now));
        $this->assertSame('unstable', DevicePresence::of($now->copy()->subSeconds(299), true, $now));
        $this->assertSame('offline', DevicePresence::of($now->copy()->subSeconds(300), true, $now));
        $this->assertSame('online', DevicePresence::of($now->copy()->addSeconds(5), true, $now), 'a future timestamp counts as now');
        $this->assertSame('unknown', DevicePresence::of($now->copy(), false, $now), 'supervision not reliable');
    }

    // ── sessions = connection episodes ───────────────────────────────────────

    public function test_rotation_does_not_open_a_session_silence_closes_it_and_reconnection_opens_a_new_one(): void
    {
        [$device, $access] = $this->device();
        $this->freezeSecond(); // the heartbeat and the expectation read the SAME second (MariaDB CI : a boundary crossed in between)
        $this->beat($access)->assertOk();
        $first = DeviceSession::where('device_id', $device->id)->sole();
        $lastBeat = now()->getTimestamp();

        // a new token family / rotation : no new session
        app(\App\Core\Devices\DeviceTokens::class)->issueNewFamily($device->fresh(), null);
        $this->assertSame(1, DeviceSession::where('device_id', $device->id)->count());

        $this->travel(6)->minutes();
        $this->artisan('devices:evaluate-presence')->assertSuccessful();
        $first->refresh();
        $this->assertSame('timeout', $first->end_reason, 'a silence is not a sign-out');
        $this->assertSame($lastBeat, $first->ended_at->getTimestamp(), 'ended at the last heartbeat');

        $this->beat($access)->assertOk();
        $this->assertSame(2, DeviceSession::where('device_id', $device->id)->count());
        $this->assertSame(1, DeviceSession::where('device_id', $device->id)->whereNull('ended_at')->count());
    }

    public function test_reconnection_without_sweep_closes_the_previous_episode_itself(): void
    {
        [$device, $access] = $this->device();
        $this->beat($access)->assertOk();
        $this->travel(7)->minutes();
        $this->beat($access)->assertOk();
        $this->assertSame(['timeout'], DeviceSession::where('device_id', $device->id)->whereNotNull('ended_at')->pluck('end_reason')->all());
        $this->assertSame(1, DeviceSession::where('device_id', $device->id)->whereNull('ended_at')->count());
    }

    public function test_suspension_closes_the_open_session_immediately(): void
    {
        [$device, $access] = $this->device();
        $this->beat($access)->assertOk();
        app(DeviceLifecycle::class)->suspend($device, 'test', DeviceActor::system());
        $this->assertSame('suspended', DeviceSession::where('device_id', $device->id)->value('end_reason'));
    }

    // ── availability alerts ──────────────────────────────────────────────────

    public function test_one_offline_alert_per_episode_resolved_when_the_device_is_back(): void
    {
        [$device, $access] = $this->device();
        [$neverSeen] = $this->device();
        $this->beat($access)->assertOk();
        $sweep = app(DeviceAvailability::class);

        $raised = 0;
        for ($m = 0; $m < 9; $m++) {
            $this->travel(1)->minutes();
            $raised += $sweep->evaluate()['alerts_raised'];
        }
        $this->assertSame(0, $raised, 'not before alert_after');
        $this->travel(1)->minutes();             // 10 min of silence : alert_after reached
        $r = $sweep->evaluate();
        $this->assertSame(1, $r['alerts_raised']);
        $this->assertSame(1, $r['never_seen'], 'never seen : presence unknown, no alert');
        $this->travel(1)->minutes();
        $this->assertSame(0, $sweep->evaluate()['alerts_raised'], 'no duplicate on later sweeps');
        $alert = SecurityAlert::where('alert_type', 'device.offline')->sole();
        $this->assertSame($device->public_id, $alert->evidence['device']);

        $this->beat($access)->assertOk();
        $this->assertSame('resolved', $alert->fresh()->status);
        $this->assertNull($device->fresh()->offline_alert_id);
    }

    public function test_suspended_or_revoked_devices_raise_no_availability_alert_and_close_their_open_alert(): void
    {
        [$a, $accessA] = $this->device();
        [$b, $accessB] = $this->device();
        $this->beat($accessA)->assertOk();
        $this->beat($accessB)->assertOk();
        app(DeviceLifecycle::class)->revoke($b, 'test', DeviceActor::system());
        $sweep = app(DeviceAvailability::class);
        $raised = 0;
        for ($m = 0; $m < 11; $m++) {
            $this->travel(1)->minutes();
            $raised += $sweep->evaluate()['alerts_raised'];
        }
        $this->assertSame(1, $raised);
        $this->assertSame(0, SecurityAlert::where('evidence', 'like', '%'.$b->public_id.'%')->count());

        app(DeviceLifecycle::class)->suspend($a, 'test', DeviceActor::system());
        $sweep->evaluate();
        $this->assertSame('resolved', SecurityAlert::where('alert_type', 'device.offline')->sole()->status);
    }

    public function test_a_fleet_going_silent_together_raises_one_mass_alert_not_an_avalanche(): void
    {
        $tokens = [];
        for ($i = 0; $i < 6; $i++) {
            [, $tokens[]] = $this->device();
        }
        foreach ($tokens as $t) {
            $this->beat($t)->assertOk();
        }
        $sweep = app(DeviceAvailability::class);
        for ($m = 0; $m < 12; $m++) {     // the sweep keeps running every minute (no supervision gap)
            $sweep->evaluate();
            $this->travel(1)->minutes();
        }
        $sweep->evaluate();
        $this->assertSame(0, SecurityAlert::where('alert_type', 'device.offline')->count());
        $this->assertSame(1, SecurityAlert::where('alert_type', 'device.offline_mass')->count());

        foreach ($tokens as $t) {
            $this->beat($t)->assertOk();
        }
        $sweep->evaluate();
        $this->assertSame('resolved', SecurityAlert::where('alert_type', 'device.offline_mass')->sole()->status);
    }

    public function test_a_supervision_gap_grants_a_grace_period_instead_of_alerting(): void
    {
        [, $access] = $this->device();
        $this->beat($access)->assertOk();
        $sweep = app(DeviceAvailability::class);
        $sweep->evaluate();
        $this->travel(30)->minutes();                       // the scheduler (or the whole server) was down
        $r = $sweep->evaluate();
        $this->assertTrue($r['grace']);
        $this->assertSame(0, $r['alerts_raised']);
        for ($m = 0; $m < 11; $m++) {     // the sweep is back, every minute : the grace ends after alert_after
            $this->travel(1)->minutes();
            $sweep->evaluate();
        }
        $this->assertSame(1, SecurityAlert::where('alert_type', 'device.offline')->count(), 'still silent after the grace : alert');
    }

    public function test_sweep_pauses_when_the_module_is_off(): void
    {
        PlatformModule::where('key', 'platform.devices')->update(['is_enabled_globally' => false]);
        $this->artisan('devices:evaluate-presence')->expectsOutputToContain('paused')->assertSuccessful();
    }

    // ── DM-3 server precisions (ADR-967.4) ───────────────────────────────────

    public function test_history_distinguishes_last_heartbeat_estimated_loss_and_detection(): void
    {
        [$device, $access] = $this->device();
        $this->beat($access)->assertOk();
        $beatAt = now()->getTimestamp();
        $this->travel(8)->minutes();
        app(DeviceAvailability::class)->evaluate();
        $s = DeviceSession::where('device_id', $device->id)->sole();
        $this->assertSame($beatAt, $s->last_heartbeat_at->getTimestamp(), 'last proof of life');
        $this->assertSame($beatAt, $s->ended_at->getTimestamp(), 'estimated loss');
        $this->assertSame(now()->getTimestamp(), $s->closed_at->getTimestamp(), 'detection');

        $this->beat($access)->assertOk();
        app(DeviceLifecycle::class)->suspend($device->fresh(), 'test', DeviceActor::system());
        $s2 = DeviceSession::where('device_id', $device->id)->orderByDesc('id')->first();
        $this->assertSame('suspended', $s2->end_reason);
        $this->assertNotNull($s2->last_heartbeat_at);
        $this->assertNotNull($s2->closed_at);
    }

    public function test_presence_is_unknown_during_the_grace_after_a_supervision_gap(): void
    {
        [$device, $access] = $this->device();
        $this->beat($access)->assertOk();
        $sweep = app(DeviceAvailability::class);
        $sweep->evaluate();
        $this->travel(30)->minutes();
        $sweep->evaluate();                                                     // gap detected : grace
        $op = PlatformUser::where('id', $device->responsible_user_id)->first();
        $res = $this->actingAs($op, 'platform')->getJson('/api/platform/devices')->assertOk();
        $this->assertFalse($res->json('supervision_reliable'));
        $this->assertSame('unknown', $res->json('devices.0.presence'));
        $this->travel(11)->minutes();
        $this->assertTrue(DeviceAvailability::supervisionReliable());
    }

    public function test_device_list_is_paginated_filtered_searchable_and_summarised(): void
    {
        [$a, $accessA] = $this->device(['name' => 'Écran direction']);
        [$b] = $this->device(['name' => 'Tablette 100%_test']);
        [$c] = $this->device(['name' => 'ESP32 bureau']);
        $this->beat($accessA)->assertOk();
        Device::whereKey($c->id)->update(['last_seen_at' => now()->subMinutes(20)]);
        app(DeviceLifecycle::class)->suspend($b, 'test', DeviceActor::system());
        $op = PlatformUser::find($a->responsible_user_id);
        $get = fn (string $qs) => $this->actingAs($op, 'platform')->getJson('/api/platform/devices'.$qs)->assertOk();

        $all = $get('?per_page=5');
        $this->assertSame(3, $all->json('total'));
        $this->assertSame(['total' => 3, 'online' => 1, 'unstable' => 0, 'offline' => 1, 'never_seen' => 0, 'suspended' => 1, 'reliable' => true], $all->json('summary')); // ADR-967.6 : presence counts are null while not reliable
        $this->assertSame(['Écran direction'], array_column($get('?presence=online')->json('devices'), 'name'));
        $this->assertSame(['ESP32 bureau'], array_column($get('?presence=offline')->json('devices'), 'name'));
        $this->assertSame(['Tablette 100%_test'], array_column($get('?status=suspended')->json('devices'), 'name'));
        $this->assertSame(['Tablette 100%_test'], array_column($get('?q='.urlencode('100%_'))->json('devices'), 'name'), 'LIKE wildcards escaped');
        $this->assertSame(1, $get('?q='.urlencode('%'))->json('total'), 'a literal % matches only names containing it');
        $this->assertSame(0, $get('?q='.urlencode('%%'))->json('total'));
        $this->actingAs($op, 'platform')->getJson('/api/platform/devices?per_page=1000')->assertStatus(422);
    }

    // ── retention ────────────────────────────────────────────────────────────

    public function test_prune_keeps_live_families_deletes_closed_ones_after_30_days_and_supports_dry_run(): void
    {
        [$device] = $this->device();
        $mk = fn (string $family, array $a) => DeviceToken::create(['device_id' => $device->id, 'type' => DeviceToken::REFRESH, 'auth_mode' => 'native_bearer',
            'token_hash' => Str::random(64), 'prefix' => 'lzd_rt_x', 'family_id' => $family, 'expires_at' => now()->addDays(30),
            'family_expires_at' => now()->addYear(), ...$a]);
        // live family : an old consumed token + its usable successor — kept whatever their age (late reuse detection)
        $mk('LIVE', ['used_at' => now()->subDays(200), 'expires_at' => now()->subDays(170)]);
        $mk('LIVE', []);
        // family closed 40 days ago (suspension / re-pairing) : purged
        $mk('CLOSED_OLD', ['used_at' => now()->subDays(60), 'revoked_at' => now()->subDays(40)]);
        $mk('CLOSED_OLD', ['revoked_at' => now()->subDays(40)]);
        // family closed 10 days ago : kept
        $mk('CLOSED_RECENT', ['revoked_at' => now()->subDays(10)]);
        DevicePairing::create(['device_code_hash' => Str::random(64), 'user_code_hash' => Str::random(64), 'status' => 'expired', 'expires_at' => now()->subDays(8), 'interval' => 5]);
        DevicePairing::create(['device_code_hash' => Str::random(64), 'user_code_hash' => Str::random(64), 'status' => 'expired', 'expires_at' => now()->subDays(2), 'interval' => 5]);
        DeviceSession::create(['device_id' => $device->id, 'started_at' => now()->subDays(200), 'ended_at' => now()->subDays(190), 'end_reason' => 'timeout']);
        DeviceSession::create(['device_id' => $device->id, 'started_at' => now()->subDays(20), 'ended_at' => now()->subDays(19), 'end_reason' => 'timeout']);
        $before = DeviceToken::count();

        $this->artisan('devices:prune', ['--dry-run' => true])->expectsOutputToContain('[dry run] would delete pairings 1, tokens 2, sessions 1')->assertSuccessful();
        $this->assertSame($before, DeviceToken::count(), 'dry run deletes nothing');

        $this->artisan('devices:prune')->expectsOutputToContain('deleted pairings 1, tokens 2, sessions 1')->assertSuccessful();
        $this->assertSame(['CLOSED_RECENT', 'LIVE'], DeviceToken::where('type', 'refresh')->distinct()->orderBy('family_id')->pluck('family_id')->all());
        $this->assertSame(1, Device::whereKey($device->id)->count(), 'identities are never purged');
        $this->assertSame(['pairings' => 0, 'tokens' => 0, 'sessions' => 0], app(DeviceRetention::class)->purge(), 'idempotent');
    }

    public function test_prune_runs_one_at_a_time(): void
    {
        $lock = Cache::lock('devices:prune', 60);
        $this->assertTrue($lock->get());
        $this->artisan('devices:prune')->expectsOutputToContain('skipped')->assertSuccessful();
        $lock->release();
    }

    // ── battery (Mission 2 closing lot 5) ────────────────────────────────────

    private function batteryAlerts(Device $d): \Illuminate\Support\Collection
    {
        return SecurityAlert::query()->whereIn('alert_type', ['device.battery_low', 'device.battery_critical'])->where('evidence->device', $d->public_id)
            ->orderBy('id')->get(['alert_type', 'status']);
    }

    public function test_the_battery_is_what_the_device_measured_timestamped_by_the_server_and_stale_when_old(): void
    {
        [$d, $access] = $this->device();
        $this->beat($access, ['battery' => 64, 'charging' => true, 'battery_source' => 'web'])->assertOk();
        $this->beat($access, ['battery_source' => 'solar'])->assertStatus(422);

        $b = \App\Core\Devices\DeviceBattery::present($d->fresh());
        $this->assertSame(64, $b['level']);
        $this->assertTrue($b['charging']);
        $this->assertSame('web', $b['source']);
        $this->assertFalse($b['stale']);
        // « charging » is not « mains » : no power source is inferred
        $this->assertArrayNotHasKey('power', $d->fresh()->telemetry);

        $this->travel((int) config('devices.presence.offline_after') + 1)->seconds();
        $this->assertTrue(\App\Core\Devices\DeviceBattery::present($d->fresh())['stale']);
    }

    public function test_low_then_critical_battery_alerts_once_escalate_and_resolve_when_charging(): void
    {
        [$d, $access] = $this->device();
        $window = (int) config('devices.presence.write_min_interval') + 1;

        $this->beat($access, ['battery' => 19, 'charging' => false])->assertOk();
        $this->assertSame([['device.battery_low', 'open']], $this->batteryAlerts($d)->map(fn ($a) => [$a->alert_type, $a->status])->all());

        // still low : no second alert (deduplicated)
        $this->travel($window)->seconds();
        $this->beat($access, ['battery' => 15, 'charging' => false])->assertOk();
        $this->assertCount(1, $this->batteryAlerts($d));

        // critical : the worse replaces the lighter
        $this->travel($window)->seconds();
        $this->beat($access, ['battery' => 4, 'charging' => false])->assertOk();
        $this->assertSame([['device.battery_low', 'resolved'], ['device.battery_critical', 'open']], $this->batteryAlerts($d)->map(fn ($a) => [$a->alert_type, $a->status])->all());

        // plugged in : resolved automatically
        $this->travel($window)->seconds();
        $this->beat($access, ['battery' => 4, 'charging' => true])->assertOk();
        $this->assertSame(['resolved', 'resolved'], $this->batteryAlerts($d)->pluck('status')->all());
    }

    public function test_no_alert_without_a_fresh_measure_nor_when_charging_is_unknown(): void
    {
        [$d, $access] = $this->device();
        $window = (int) config('devices.presence.write_min_interval') + 1;

        $this->beat($access, ['battery' => 3])->assertOk(); // charging unknown : never a guess
        $this->assertCount(0, $this->batteryAlerts($d));

        // a throttled heartbeat (inside the write window) is not a fresh written measure
        $this->beat($access, ['battery' => 3, 'charging' => false])->assertOk();
        $this->assertCount(0, $this->batteryAlerts($d));

        $this->travel($window)->seconds();
        $this->beat($access, ['battery' => 3, 'charging' => false])->assertOk();
        $this->assertSame(['device.battery_critical'], $this->batteryAlerts($d)->pluck('alert_type')->all());

        // the platform sweep never raises a battery alert from a stored (stale) value
        $this->travel((int) config('devices.presence.offline_after') + 1)->seconds();
        app(DeviceAvailability::class)->evaluate();
        $this->assertCount(1, $this->batteryAlerts($d));
    }
}
