<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ProfileGrantedModules;
use Illuminate\Console\Command;

/**
 * ADR-962.29 (a) — included business features are ready to use, without an artificial activation step.
 *
 * A NEW company already gets them at creation (VersionedCompanyInitializer::activateModules, ADR-821). This tool applies
 * the SAME rule to EXISTING companies : a module is put in service only when
 *   - the entitlement grants it from the jobdomain (EntitlementResolver source `jobdomain` : never a paid option, ADR-821),
 *   - it is covered at no charge for the company (ModuleDependencyResolver::companyUsageStatus) : INCLUDED in its plan, or
 *     a delivered `preview` module without a price (COM-FIX-01 : « non commercialisable ≠ non utilisable ») ; and every
 *     requirement is already held actively by the company or included in its plan (no premium dependency given away,
 *     nothing bought by cascade),
 *   - the company never decided about it (no `company_modules` row : a module the company switched off stays off) nor
 *     about any of its requirements (a requirement switched off is never switched back on).
 * Activation goes through ModuleActivationEngine::enable (same guards as the UI ; no billing, no purchase).
 * Dry run by default : `--apply` writes. Running it on PROD is the owner's decision.
 */
class ActivateIncludedModulesCommand extends Command
{
    protected $signature = 'modules:activate-included
                            {--company= : Specific company ID}
                            {--apply : Apply the activations (default : dry run)}';

    protected $description = 'Put in service the business modules included in the offer that a company never activated';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if (! $apply) {
            $this->info('[DRY RUN] No changes will be applied (use --apply).');
        }

        $companies = Company::query()->when($this->option('company'), fn ($q, $id) => $q->where('id', $id))->get();
        $total = 0;
        $refused = 0;

        foreach ($companies as $company) {
            $done = [];
            foreach (self::candidates($company) as $key) {
                if (! $apply) {
                    $done[] = $key;

                    continue;
                }
                $res = ModuleActivationEngine::enable($company, $key);
                if ($res['success'] ?? false) {
                    $done[] = $key;
                } else {
                    $refused++;
                    $this->warn("  #{$company->id} {$key} refused : ".($res['data']['reason'] ?? $res['data']['message'] ?? 'unknown'));
                }
            }
            if ($done) {
                $this->line("  {$company->name} (#{$company->id}) : ".($apply ? 'activated ' : 'WOULD activate ').implode(', ', $done));
                $total += count($done);
            }
        }

        $this->info("Done. {$total} module(s) ".($apply ? 'activated' : 'would be activated').", {$refused} refused, across {$companies->count()} company(ies).");

        return Command::SUCCESS;
    }

    /** @return list<string> */
    public static function candidates(Company $company): array
    {
        return ProfileGrantedModules::candidates($company);
    }
}
