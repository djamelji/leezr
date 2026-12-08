<?php

namespace Tests\Feature;

use App\Core\Automation\SchedulerInstrumentation as SI;
use App\Core\Notifications\NotificationEvent;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-946.5 — a scheduled task that keeps failing (email:fetch-inbox runs every 15 s) notifies the platform
 * admins ONCE when it starts failing, not once per failed run ; a new failure after a success notifies again.
 * Every run is still recorded as failed (nothing hidden).
 */
class SchedulerFailureNotificationOnceTest extends TestCase
{
    use RefreshDatabase;

    private function runTask(string $outcome): void
    {
        (SI::before('email:fetch-inbox'))();
        ($outcome === 'ok' ? SI::onSuccess('email:fetch-inbox') : SI::onFailure('email:fetch-inbox'))();
    }

    private function notified(): int
    {
        return NotificationEvent::where('topic_key', 'platform.scheduler_task_failed')->count();
    }

    public function test_a_long_outage_notifies_once_and_a_new_outage_notifies_again(): void
    {
        $this->seed(\Database\Seeders\NotificationTopicSeeder::class);
        PlatformUser::create(['first_name' => 'Ops', 'last_name' => 'Admin', 'email' => 'ops@test.com', 'password' => 'P@ssw0rd!Strong']);

        $this->runTask('ok');
        $this->runTask('fail');
        $once = $this->notified();
        $this->assertGreaterThan(0, $once, 'the start of an outage is notified');

        foreach (range(1, 5) as $_) {
            $this->runTask('fail');
        }
        $this->assertSame($once, $this->notified(), 'repeated failures of the same outage are not re-notified');
        $this->assertSame(6, \App\Core\Automation\ScheduledTaskRun::where('task', 'email:fetch-inbox')->where('status', 'failed')->count(), 'every failed run is still recorded');

        $this->runTask('ok');
        $this->runTask('fail');
        $this->assertSame(2 * $once, $this->notified(), 'a new outage after a recovery is notified again');
    }
}
