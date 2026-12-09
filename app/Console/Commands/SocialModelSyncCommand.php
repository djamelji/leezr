<?php

namespace App\Console\Commands;

use App\Modules\Platform\Markets\Law\SocialModelSync;
use App\Modules\Platform\Markets\Rules\RuleAutoValidator;
use Illuminate\Console\Command;

/** ADR-960.1 — social parameters from the Market's official machine-readable model, then the automatic validation. */
class SocialModelSyncCommand extends Command
{
    protected $signature = 'markets:social-model-sync {--market=FR} {--simulate : read and compare only, nothing written}';

    protected $description = 'Feed the minimum wage, social security ceiling… from the official social model (ADR-960.1)';

    public function handle(SocialModelSync $sync, RuleAutoValidator $validator): int
    {
        $market = (string) $this->option('market');
        $r = $sync->run($market, (bool) $this->option('simulate'));
        if (isset($r['error'])) {
            $this->error($r['error']);

            return self::FAILURE;
        }
        foreach ($r['steps'] as $s) {
            $this->line(sprintf('%-40s %s  %8.2f  %s', $s['rule'], $s['from'], $s['amount'] / 100, $s['outcome']));
        }
        foreach ($r['conflicts'] as $c) {
            $this->warn("conflict {$c['rule']} {$c['from']} : carried {$c['carried']} (human-reviewed) ≠ official {$c['official']}");
        }
        $this->info(sprintf('%s created %d · updated %d · unchanged %d · conflicts %d (sha256 %s)', $r['simulated'] ? 'Simulation :' : 'Applied :', $r['created'], $r['updated'], $r['unchanged'], count($r['conflicts']), substr($r['sha256'], 0, 12)));
        if (! $r['simulated'] && RuleAutoValidator::enabled()) {
            $a = $validator->runMarket($market);
            $this->info('Automatic validation : '.count($a['validated']).' validated, '.count($a['exceptions']).' exceptions.');
        }

        return self::SUCCESS;
    }
}
