<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Presence\PresenceEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * ADR-903 — SIMULATION of a reconstruction of past presence incidents : what the engine WOULD create for a period
 * before the activation day, per nature. Read only : nothing is written, no history is reinterpreted.
 */
class WorkforceSimulatePresenceHistoryCommand extends Command
{
    protected $signature = 'workforce:simulate-presence-history {--company= : company id} {--from= : Y-m-d} {--to= : Y-m-d}';

    protected $description = 'Dry run: presence incidents the engine would reconstruct for a past period (no write)';

    public function handle(): int
    {
        $company = Company::query()->findOrFail((int) $this->option('company'));
        $to = CarbonImmutable::parse($this->option('to') ?: now()->subDay()->toDateString());
        $from = CarbonImmutable::parse($this->option('from') ?: $to->subDays(30)->toDateString());
        $byType = [];
        $days = 0;
        $blocking = 0;
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $days++;
            $r = PresenceEvaluator::day((int) $company->id, $d->toDateString(), null, $d->addDays(2)->endOfDay());
            foreach ($r['employees'] as $e) {
                foreach ($e['facts'] as $f) {
                    $byType[$f['type']] = ($byType[$f['type']] ?? 0) + 1;
                    $blocking += $f['blocks_timesheet'] ? 1 : 0;
                }
            }
        }
        ksort($byType);
        $this->info(json_encode(['company' => $company->id, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days,
            'would_create' => $byType, 'would_block_timesheets' => $blocking, 'written' => 0]));

        return self::SUCCESS;
    }
}
