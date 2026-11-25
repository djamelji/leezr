<?php

namespace App\Console\Commands;

use App\Console\Recipe\RecipeDatabaseGuard;
use App\Core\Automation\SchedulerHeartbeat;
use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Modules\Workforce\Presence\PresenceDetectionHealth;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * C3.1-UX (ADR-907) — test ONLY the scheduler heartbeat and the presence detection, never through `schedule:run`
 * (which would also fire billing, document reminders, leave consumption, IMAP, webhooks…).
 *
 *  - default = SIMULATION : heartbeat + detection run inside one transaction that is ALWAYS rolled back, without any
 *    notification ; prints what the detection would create, per company and day, then the health levels ;
 *  - `--apply` = real run (heartbeat + detection, notifications only with `--notify`) : allowed on a marked recipe
 *    clone ; anywhere else only with `--confirm-database=<the database the connection is really on>` (an explicit,
 *    distinct GO) ; always refused in production (RecipeDatabaseGuard::authorizeMaintenance).
 *  - a company never detected before starts at `--since` (default : today) — no history is ever replayed before it.
 */
class WorkforcePresenceLocalCheckCommand extends Command
{
    protected $signature = 'workforce:presence-local-check
        {--company= : one company id (default : every active company with Workforce)}
        {--since= : activation day for a company detected for the first time (Y-m-d, default today)}
        {--apply : really write the heartbeat and the detection (guarded)}
        {--notify : with --apply, send the presence notifications}
        {--confirm-database= : with --apply outside a marked clone, the exact live database name}';

    protected $description = 'Heartbeat + presence detection only (simulation by default, never the global scheduler)';

    public function handle(PresenceIncidentDetector $detector, PresenceDetectionHealth $health): int
    {
        $apply = (bool) $this->option('apply');
        if ($this->option('notify') && ! $apply) {
            $this->error('--notify requires --apply.');

            return self::FAILURE;
        }
        if ($apply) {
            $verdict = app(RecipeDatabaseGuard::class)->authorizeMaintenance($this->getName(), $this->option('confirm-database'));
            if (! $verdict['allowed']) {
                $this->error('Refused : '.implode(' ; ', $verdict['reasons']));

                return self::FAILURE;
            }
            $this->line("Mode : APPLY ({$verdict['mode']})");
        } else {
            $this->line('Mode : SIMULATION (rolled back, no notification)');
        }

        $companies = $this->option('company')
            ? Company::query()->whereKey((int) $this->option('company'))->get()
            : Company::query()->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))->get();
        $since = $this->option('since') ?: null;

        DB::beginTransaction();
        try {
            SchedulerHeartbeat::pulse();
            $rows = [];
            foreach ($companies as $company) {
                if (! ModuleGate::isActive($company, 'workforce')) {
                    continue;
                }
                $r = $detector->runCompany($company, null, $apply && $this->option('notify'), $since);
                $rows[] = [$company->id, $r === null ? 'locked' : implode(', ', $r['days']), $r['created'] ?? 0, $r['updated'] ?? 0, $r['closed'] ?? 0, $r['notified'] ?? 0];
            }
            $report = $health->report($this->option('company') ? (int) $this->option('company') : null);
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['company', 'days evaluated', 'created', 'updated', 'closed', 'notified'], $rows);
        $this->line('Health '.($apply ? '' : '(inside the simulation) ').': '.$report['status']);
        $this->line($apply ? 'Written.' : 'Rolled back : nothing kept.');

        return self::SUCCESS;
    }
}
