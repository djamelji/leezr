<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Roles\CompanyRoleSpace;
use Illuminate\Console\Command;

/**
 * MF-5 — gives every job without one its MAIN access (trade recommendation, else what most of its people hold).
 * Descriptive only : no membership, no permission changes. --dry-run lists without writing.
 */
class LinkJobAccessCommand extends Command
{
    protected $signature = 'roles:link-jobs {--company= : one company id} {--dry-run}';

    protected $description = 'MF-5 — link each job to its main access (changes nobody\'s access)';

    public function handle(): int
    {
        $q = Company::query()->orderBy('id');
        if ($this->option('company')) {
            $q->where('id', (int) $this->option('company'));
        }
        $total = 0;
        foreach ($q->get() as $company) {
            $links = CompanyRoleSpace::linkMissing($company, (bool) $this->option('dry-run'));
            $total += count($links);
            foreach ($links as $l) {
                $this->line("company {$company->id} · job {$l['job_role_id']} → role {$l['company_role_id']} ({$l['source']})");
            }
        }
        $this->info(($this->option('dry-run') ? 'would link ' : 'linked ').$total.' job(s)');

        return self::SUCCESS;
    }
}
