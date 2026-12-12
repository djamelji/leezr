<?php

namespace Tests\Feature;

use App\Core\Automation\ScheduledTaskRegistry;
use App\Core\Automation\SchedulerHeartbeat;
use App\Modules\Platform\Dashboard\SystemHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-972 — a scheduler that has NEVER run reads « inactive » (never_started) everywhere, never healthy ; within the
 * startup grace it is « starting » ; one shared rule for the probe, the cockpit and the system health. No scheduler is
 * started by this test : heartbeats are written directly (isolated test database).
 */
class Adr972SchedulerInactiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_never_run_scheduler_is_inactive_never_healthy(): void
    {
        $h = ScheduledTaskRegistry::globalHealth();
        $this->assertSame(['unknown', true, 'never_started'], [$h['status'], $h['never_started'], $h['phase']]);

        $section = collect(app(SystemHealthService::class)->check()['sections'])->firstWhere('key', 'scheduler');
        $this->assertNotSame('healthy', $section['status']);
        $this->assertTrue($section['details']['never_started']);
    }

    public function test_within_grace_it_is_starting_then_inactive_after(): void
    {
        SchedulerHeartbeat::create(['beat_at' => null, 'installed_at' => now(), 'environment' => 'testing']);
        $this->assertSame([false, 'starting'], [ScheduledTaskRegistry::globalHealth()['never_started'], ScheduledTaskRegistry::globalHealth()['phase']]);

        $this->travel((int) config('automations.heartbeat_grace_seconds', 600) + 5)->seconds();
        $this->assertSame([true, 'never_started'], [ScheduledTaskRegistry::globalHealth()['never_started'], ScheduledTaskRegistry::globalHealth()['phase']]);
    }

    public function test_a_beating_scheduler_is_not_never_started(): void
    {
        SchedulerHeartbeat::pulse();
        $h = ScheduledTaskRegistry::globalHealth();
        $this->assertSame(['ok', false, 'active'], [$h['status'], $h['never_started'], $h['phase']]);

        $this->travel((int) config('automations.heartbeat_ok_seconds', 180) + 10)->seconds();
        $this->assertSame('late', ScheduledTaskRegistry::globalHealth()['phase']);
        $this->travel((int) config('automations.heartbeat_dead_seconds', 300))->seconds();
        $this->assertSame(['dead', 'stale'], [ScheduledTaskRegistry::globalHealth()['status'], ScheduledTaskRegistry::globalHealth()['phase']]);
    }
}
