<?php

namespace App\Console\Commands;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Presets\JobdomainPresetLink;
use App\Modules\Platform\Jobdomains\JobdomainFunctions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-934.2 — isolates a trade from the preset families it shares with other trades : its own copy of each shared family
 * (organization, requirements), then the items it had added to a shared requirements family are removed from that family
 * (new published version) — the other trades get back exactly what they had. --dry-run rolls everything back.
 */
class JobdomainFunctionsIsolateCommand extends Command
{
    protected $signature = 'jobdomains:functions-isolate {jobdomain} {--dry-run}';

    protected $description = 'Give a trade its own preset families and clean the families it shared (ADR-934.2)';

    public function handle(JobdomainFunctions $functions): int
    {
        $jd = Jobdomain::where('key', $this->argument('jobdomain'))->firstOrFail();
        DB::beginTransaction();
        try {
            $out = ['dry_run' => (bool) $this->option('dry-run'), 'forked' => [], 'cleaned' => []];
            foreach (['organization', 'requirements'] as $kind) {
                $before = JobdomainPresetLink::where('jobdomain_key', $jd->key)->where('kind', $kind)->value('family_key');
                if ($family = $functions->ownFamily($kind, $jd, null)) {
                    $out['forked'][$kind] = ['from' => $before, 'to' => $family];
                    if ($kind === 'requirements' && ($v = $functions->cleanShared($jd, $before, null))) {
                        $out['cleaned'][$before] = $v;
                    }
                }
            }
            $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));
            $this->option('dry-run') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
