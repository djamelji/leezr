<?php

namespace App\Console\Commands;

use App\Modules\Platform\Markets\Rules\RuleAutoValidator;
use Illuminate\Console\Command;

/** ADR-960 — validates by machine-checked evidence the rule versions of a Market and of its conventions ; --simulate writes nothing. */
class RulesAutoValidateCommand extends Command
{
    protected $signature = 'rules:auto-validate {--market=FR} {--simulate : evaluate only, nothing written} {--details : list each rule}';

    protected $description = 'Automatic validation of rule versions on machine-checked evidence (ADR-960)';

    public function handle(RuleAutoValidator $validator): int
    {
        $simulate = (bool) $this->option('simulate');
        if (! $simulate && ! RuleAutoValidator::enabled()) {
            $this->error('Automatic application is off here (REGULATORY_AUTO_APPLY) : run with --simulate.');

            return self::FAILURE;
        }
        $r = $validator->runAll((string) $this->option('market'), $simulate);
        $all = collect([['market', $r['market']]])->merge(collect($r['conventions'])->map(fn ($c, $id) => ['convention #'.$id, $c]));
        foreach ($all as [$label, $res]) {
            $this->line(sprintf('%-18s validated %3d · exceptions %3d · skipped %3d', $label, count($res['validated']), count($res['exceptions']), $res['skipped']));
            if ($this->option('details')) {
                foreach ($res['validated'] as $l) {
                    $this->line('   ✔ '.$l['rule'].' '.$l['from']);
                }
                foreach ($res['exceptions'] as $l) {
                    $this->line('   ✘ '.$l['rule'].' '.$l['from'].' — '.implode(', ', $l['failed']).($l['details'] ? ' ('.implode(' ; ', $l['details']).')' : ''));
                }
            }
        }
        $this->info(($simulate ? 'Simulation' : 'Applied').' : '.$all->sum(fn ($x) => count($x[1]['validated'])).' validated, '.$all->sum(fn ($x) => count($x[1]['exceptions'])).' exceptions.');

        return self::SUCCESS;
    }
}
