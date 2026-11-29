<?php

namespace App\Console\Commands;

use App\Core\Jobdomains\Jobdomain;
use App\Modules\Platform\Jobdomains\JobdomainFunctions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-934.1 — applies a trade's job functions ADDITIVELY (data file) : new preset versions from the published ones,
 * existing functions and pending drafts untouched, smart contracts created as drafts. --dry-run runs everything in a
 * transaction rolled back and reports what would be written. Rejouable : a second run adds nothing.
 */
class JobdomainFunctionsApplyCommand extends Command
{
    protected $signature = 'jobdomains:functions-apply {file : JSON data file (resources/data/jobdomains/…)} {--dry-run}';

    protected $description = 'Apply the job functions of a trade additively (ADR-934.1)';

    public function handle(JobdomainFunctions $functions): int
    {
        $data = json_decode((string) file_get_contents(base_path($this->argument('file'))), true);
        $jd = Jobdomain::where('key', $data['jobdomain'] ?? '')->firstOrFail();
        DB::beginTransaction();
        try {
            $out = $functions->applyAdditive($jd, (array) $data['functions']);
            $this->line(json_encode(['dry_run' => (bool) $this->option('dry-run')] + $out, JSON_UNESCAPED_UNICODE));
            $this->option('dry-run') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
