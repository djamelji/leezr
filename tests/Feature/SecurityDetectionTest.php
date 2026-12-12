<?php

namespace Tests\Feature;

use App\Core\Security\AlertTypeRegistry;
use App\Core\Security\SecurityAlert;
use App\Core\Security\SecurityDetector;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityDetectionTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private PlatformUser $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = PlatformUser::create([
            'name' => 'Test Admin',
            'email' => 'sectest-admin@test.com',
            'password' => bcrypt('password'),
        ]);
    }

    private function redisAvailable(): bool
    {
        // ADR-969.6 — reachability through the CONFIGURED client (predis by default), not the phpredis extension

        try {
            \Illuminate\Support\Facades\Redis::connection()->ping();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function cleanRedisKeys(): void
    {
        $redis = \Illuminate\Support\Facades\Redis::connection();

        // KEYS returns prefixed names, DEL prefixes again : strip the connection prefix (only this test's keys, never a flush)
        $prefix = (string) config('database.redis.options.prefix', '');
        foreach ($redis->keys('leezr:security:*') ?: [] as $key) {
            $redis->del(str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
        }
    }

    // ─── Threshold detection (requires Redis) ───────────

    public function test_no_alert_below_threshold(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }

        $this->cleanRedisKeys();

        $definition = AlertTypeRegistry::get('suspicious.login_attempts');

        for ($i = 0; $i < $definition['threshold']; $i++) {
            SecurityDetector::check('suspicious.login_attempts', '192.168.1.1');
        }

        $this->assertDatabaseCount('security_alerts', 0);
    }

    public function test_alert_raised_when_threshold_exceeded(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }

        $this->cleanRedisKeys();

        $definition = AlertTypeRegistry::get('suspicious.login_attempts');

        for ($i = 0; $i <= $definition['threshold']; $i++) {
            SecurityDetector::check('suspicious.login_attempts', '192.168.1.1');
        }

        $this->assertDatabaseCount('security_alerts', 1);

        $alert = SecurityAlert::first();

        $this->assertEquals('suspicious.login_attempts', $alert->alert_type);
        $this->assertEquals($definition['severity'], $alert->severity);
        $this->assertEquals('open', $alert->status);
        $this->assertNotNull($alert->evidence);
    }

    public function test_only_one_alert_per_window(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }

        $this->cleanRedisKeys();

        $definition = AlertTypeRegistry::get('suspicious.login_attempts');

        for ($i = 0; $i < $definition['threshold'] + 5; $i++) {
            SecurityDetector::check('suspicious.login_attempts', '192.168.1.1');
        }

        $this->assertDatabaseCount('security_alerts', 1);
    }

    public function test_different_actor_keys_track_independently(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }

        $this->cleanRedisKeys();

        $definition = AlertTypeRegistry::get('suspicious.login_attempts');

        // IP #1: exceed threshold
        for ($i = 0; $i <= $definition['threshold']; $i++) {
            SecurityDetector::check('suspicious.login_attempts', '192.168.1.1');
        }

        // IP #2: below threshold
        for ($i = 0; $i < $definition['threshold']; $i++) {
            SecurityDetector::check('suspicious.login_attempts', '10.0.0.1');
        }

        $this->assertDatabaseCount('security_alerts', 1);

        $alert = SecurityAlert::first();

        $this->assertStringContainsString('192.168.1.1', json_encode($alert->evidence));
    }

    public function test_alert_includes_company_and_actor(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }

        $this->cleanRedisKeys();

        $definition = AlertTypeRegistry::get('mass.role_changes');

        // ADR-969.6 — real rows (the alert references them) : this test was always skipped, it never ran against the schema
        $company = \App\Core\Models\Company::create(['name' => 'Sec Co', 'slug' => 'sec-co-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $actor = \App\Core\Models\User::factory()->create();
        for ($i = 0; $i <= $definition['threshold']; $i++) {
            SecurityDetector::check('mass.role_changes', 'user:'.$actor->id, $company->id, null, ['company_user_id' => $actor->id]);
        }

        $this->assertDatabaseCount('security_alerts', 1);

        $alert = SecurityAlert::first();

        $this->assertEquals($company->id, $alert->company_id);
        // ADR-969.14 — a Company user is recorded in the evidence ; actor_id only ever names a Platform operator
        $this->assertNull($alert->actor_id);
        $this->assertSame($actor->id, $alert->evidence['company_user_id']);
    }

    // ─── Alert lifecycle (no Redis needed) ──────────────

    public function test_alert_lifecycle_open_to_acknowledged(): void
    {
        $alert = SecurityAlert::create([
            'alert_type' => 'suspicious.login_attempts',
            'severity' => 'high',
            'evidence' => ['test' => true],
            'status' => 'open',
            'created_at' => now(),
        ]);

        $this->assertEquals('open', $alert->status);

        $alert->update([
            'status' => 'acknowledged',
            'acknowledged_by' => $this->platformAdmin->id,
            'acknowledged_at' => now(),
        ]);

        $this->assertEquals('acknowledged', $alert->fresh()->status);
    }

    public function test_alert_lifecycle_acknowledged_to_resolved(): void
    {
        $alert = SecurityAlert::create([
            'alert_type' => 'mass.role_changes',
            'severity' => 'medium',
            'evidence' => ['test' => true],
            'status' => 'acknowledged',
            'acknowledged_by' => $this->platformAdmin->id,
            'acknowledged_at' => now(),
            'created_at' => now(),
        ]);

        $alert->update([
            'status' => 'resolved',
            'resolved_by' => $this->platformAdmin->id,
            'resolved_at' => now(),
        ]);

        $this->assertEquals('resolved', $alert->fresh()->status);
    }

    public function test_unknown_alert_type_is_silently_ignored(): void
    {
        // The detector's try/catch + null-check should prevent any issue.
        // Even if Redis is unavailable, the null-check on AlertTypeRegistry returns early.
        SecurityDetector::check('nonexistent.type', 'key');

        $this->assertDatabaseCount('security_alerts', 0);
    }

    // ─── Registry validation (no Redis needed) ──────────

    public function test_alert_type_registry_has_all_types(): void
    {
        $keys = AlertTypeRegistry::keys();

        $this->assertContains('suspicious.login_attempts', $keys);
        $this->assertContains('mass.role_changes', $keys);
        $this->assertContains('abnormal.module_toggling', $keys);
        $this->assertContains('excessive.stream_connections', $keys);
        $this->assertContains('bulk.member_removal', $keys);
        $this->assertContains('unauthorized.access_pattern', $keys);
        $this->assertContains('realtime.event_flood', $keys);
    }

    public function test_each_alert_type_has_required_fields(): void
    {
        foreach (AlertTypeRegistry::all() as $key => $definition) {
            $this->assertArrayHasKey('threshold', $definition, "Alert type '{$key}' missing threshold");
            $this->assertArrayHasKey('window', $definition, "Alert type '{$key}' missing window");
            $this->assertArrayHasKey('severity', $definition, "Alert type '{$key}' missing severity");
            $this->assertArrayHasKey('description', $definition, "Alert type '{$key}' missing description");
            $this->assertContains($definition['severity'], ['low', 'medium', 'high', 'critical'], "Alert type '{$key}' has invalid severity");
        }
    }
}
