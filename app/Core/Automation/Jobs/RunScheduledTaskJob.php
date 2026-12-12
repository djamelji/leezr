<?php

namespace App\Core\Automation\Jobs;

use App\Core\Automation\ScheduledTaskRegistry;
use App\Core\Automation\ScheduledTaskRun;
use App\Core\Queue\RoutesQueue;
use App\Core\Realtime\Contracts\RealtimePublisher;
use App\Core\Realtime\EventEnvelope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RunScheduledTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RoutesQueue, SerializesModels;

    public int $timeout = 300;   // 5 min max
    public int $tries = 1;       // no automatic retry

    public function __construct(
        public readonly string $taskName,
        public readonly int $runId,
    ) {
        $this->routeTo('long'); // ADR-973 — queue + connection of its execution profile
    }

    public function handle(): void
    {
        $run = ScheduledTaskRun::find($this->runId);
        if (! $run) {
            Log::warning("[RunScheduledTaskJob] Run #{$this->runId} not found for task {$this->taskName}");

            return;
        }

        // Defense in depth: never execute a task that was disabled between dispatch
        // and execution (the controller also guards, but state may change in-between).
        if (! \App\Core\Automation\ScheduledTaskState::isEnabled($this->taskName)) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error' => 'Task is disabled — execution skipped.',
            ]);

            return;
        }

        $meta = ScheduledTaskRegistry::get($this->taskName);
        $command = $meta['command'] ?? null;
        if (! $command) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error' => "Unknown command for task: {$this->taskName}",
            ]);

            return;
        }

        // ADR-973 — a manual run honours the scheduler's own overlap protection : it holds the SAME mutex as the scheduled
        // event (withoutOverlapping), so the scheduler skips while it runs, and it refuses to start while a scheduled run
        // holds it. Without this, Artisan::call bypassed the mutex and a scheduled run could start alongside.
        $event = self::scheduledEvent($command);
        if ($event && $event->withoutOverlapping && ! $event->mutex->create($event)) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'A scheduled run of this task is in progress — manual execution skipped.']);

            return;
        }

        $start = microtime(true);

        try {
            $exitCode = Artisan::call($command);
            $output = Artisan::output();
            $durationMs = (int) round((microtime(true) - $start) * 1000);

            $run->update([
                'status' => $exitCode === 0 ? 'success' : 'failed',
                'finished_at' => now(),
                'duration_ms' => $durationMs,
                'output' => Str::limit($output, 10000),
                'error' => $exitCode !== 0 ? "Exit code: {$exitCode}\n".Str::limit($output, 5000) : null,
            ]);
        } catch (\Throwable $e) {
            $durationMs = (int) round((microtime(true) - $start) * 1000);

            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'duration_ms' => $durationMs,
                'error' => Str::limit($e->getMessage(), 5000),
            ]);
        }

        if ($event && $event->withoutOverlapping) {
            $event->mutex->forget($event);
        }

        // Publish realtime event for cockpit live update
        try {
            app(RealtimePublisher::class)->publish(
                EventEnvelope::domain('automation.run.completed', null, [
                    'task' => $this->taskName,
                    'status' => $run->fresh()->status,
                    'duration_ms' => $durationMs ?? null,
                ])
            );
        } catch (\Throwable $e) {
            Log::debug("[RunScheduledTaskJob] Realtime publish failed: {$e->getMessage()}");
        }
    }

    /** The scheduled event running this artisan command, if the schedule declares one (ADR-973). */
    public static function scheduledEvent(string $command): ?\Illuminate\Console\Scheduling\Event
    {
        foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
            if (preg_match("/'artisan'\\s+".preg_quote($command, '/')."(\\s|$)/", (string) $event->command)) {
                return $event;
            }
        }

        return null;
    }
}
