<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Discipline\DisciplineAutomation;
use App\Modules\Workforce\Discipline\DisciplineSettings;
use Illuminate\Console\Command;

/** ADR-962.84 — evaluates the discipline automation rules (also evaluated at each registry change) : resumable, never a duplicate. */
class DisciplineAutomationCommand extends Command
{
    protected $signature = 'workforce:discipline-automation {--company= : one company}';

    protected $description = 'Open the preparatory disciplinary cases due by the enabled automation rules — idempotent (ADR-962.84)';

    public function handle(DisciplineAutomation $automation): int
    {
        $ids = DisciplineSettings::query()->where('automation_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', (int) $id))->pluck('company_id');
        $opened = 0;
        foreach (Company::query()->whereIn('id', $ids)->orderBy('id')->get() as $company) {
            $opened += count($automation->evaluate($company));
        }
        $this->line(json_encode(['companies' => $ids->count(), 'opened' => $opened]));

        return self::SUCCESS;
    }
}
