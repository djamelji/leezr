<?php

namespace App\Console\Commands;

use App\Core\Modules\ModuleStateRecorder;
use Illuminate\Console\Command;

/** ADR-965.2 — reconciliation : dates the module transitions driven by time or by the platform (events date the others). */
class ModulesRecordStatesCommand extends Command
{
    protected $signature = 'modules:record-states {--company= : one company only}';

    protected $description = 'Record the effective state transitions of company modules (reconciliation, read of ModuleGate only)';

    public function handle(): int
    {
        $n = $this->option('company') ? (ModuleStateRecorder::recordCompany((int) $this->option('company')) > 0 ? 1 : 0) : ModuleStateRecorder::recordAll();
        $this->info("companies={$n}");

        return self::SUCCESS;
    }
}
