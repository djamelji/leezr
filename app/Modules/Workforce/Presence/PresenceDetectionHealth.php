<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Automation\ScheduledTaskRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C3.1 (ADR-907) — health of the automatic presence detection, on three distinct levels (never one green light) :
 *  1. INSTALLED : the tables exist, the command is registered and declared in the schedule registry ;
 *  2. EXECUTED  : the scheduler is alive (per-minute heartbeat) AND the detector has really run recently ;
 *  3. ACTIVE    : for a company, detection is activated (first run done) and keeps up (recent run, days covered).
 * Read only : it never runs the detector, never creates an incident.
 */
final class PresenceDetectionHealth
{
    public const COMMAND = 'workforce:detect-presence-incidents';

    public const RUN_STALE_MINUTES = 15; // scheduled every 5 minutes

    public function report(?int $companyId = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $tables = Schema::hasTable('workforce_presence_incidents') && Schema::hasTable('workforce_presence_detection_states');
        $installed = ['tables' => $tables, 'command' => array_key_exists(self::COMMAND, Artisan::all()), 'scheduled' => ScheduledTaskRegistry::exists(self::COMMAND)];
        $installed['ok'] = ! in_array(false, $installed, true);

        $scheduler = ScheduledTaskRegistry::globalHealth();
        $lastRun = $tables ? DB::table('workforce_presence_detection_states')->max('last_run_at') : null;
        $lastRunAge = $lastRun ? (int) CarbonImmutable::parse($lastRun, 'UTC')->diffInMinutes($now) : null;
        $executed = ['scheduler' => $scheduler['status'], 'last_heartbeat_at' => $scheduler['last_heartbeat_at'] ?? null,
            'detector_last_run_at' => $lastRun, 'detector_last_run_minutes' => $lastRunAge,
            'ok' => in_array($scheduler['status'], ['ok', 'silent'], true) && $lastRunAge !== null && $lastRunAge <= self::RUN_STALE_MINUTES];

        $active = null;
        if ($companyId !== null && $tables) {
            $state = DB::table('workforce_presence_detection_states')->where('company_id', $companyId)->first();
            $age = $state?->last_run_at ? (int) CarbonImmutable::parse($state->last_run_at, 'UTC')->diffInMinutes($now) : null;
            $active = ['status' => ! $state ? 'not_activated' : ($age !== null && $age <= self::RUN_STALE_MINUTES ? 'active' : 'stalled'),
                'since' => $state?->since, 'last_day_done' => $state?->last_day_done, 'last_run_at' => $state?->last_run_at, 'last_run_minutes' => $age,
                'open_incidents' => DB::table('workforce_presence_incidents')->where('company_id', $companyId)->whereIn('status', PresenceIncident::OPEN)->count()];
        }

        $status = ! $installed['ok'] ? 'not_installed' : (! $executed['ok'] ? 'not_running' : ($active !== null && $active['status'] !== 'active' ? $active['status'] : 'active'));

        return ['status' => $status, 'installed' => $installed, 'executed' => $executed, 'company' => $active];
    }
}
