<?php

namespace App\Console\Commands;

use App\Core\Modules\ModuleLifecycle;
use Illuminate\Console\Command;

/** P3-a — executes the module activations and deactivations that fall due, each re-checked (ModuleLifecycle). */
class ModulesExecuteDueCommand extends Command
{
    protected $signature = 'modules:execute-due {--company= : one company only}';

    protected $description = 'Execute the scheduled module activations and deactivations that fall due (re-checked, idempotent)';

    public function handle(): int
    {
        $counts = ModuleLifecycle::executeDue($this->option('company') ? (int) $this->option('company') : null);
        $this->info(collect($counts)->map(fn ($n, $s) => "{$s}={$n}")->implode(' ') ?: 'nothing due');

        return self::SUCCESS;
    }
}
