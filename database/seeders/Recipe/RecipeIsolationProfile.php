<?php

namespace Database\Seeders\Recipe;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainGate;
use App\Core\Models\Company;
use App\Core\Modules\ModuleActivationEngine;
use App\Modules\Platform\Jobdomains\JobdomainRoles;

/**
 * R0 — the companies of the isolation probes (audit842-isolation, two-company journeys) :
 *   « Sec Recette » : owner sec-owner@, a limited member sec-member@ (non-administrative role « collab », workforce.view
 *   only) who has an HR record ;
 *   « Beta Services » : another trade (beta-services), its owner ownerb@ who is also its employee.
 */
class RecipeIsolationProfile extends RecipeProfile
{
    protected function seed(): void
    {
        // ── Sec Recette ──
        $sec = Company::updateOrCreate(['slug' => 'sec-recette'],
            ['name' => 'Sec Recette', 'plan_key' => 'pro', 'market_key' => 'FR', 'jobdomain_key' => 'logistique', 'legal_status_key' => 'sas']);
        $this->owner($sec, $this->user('sec-owner@test.test', 'Sam', 'Owner'));
        JobdomainGate::assignToCompany($sec, 'logistique');
        $this->enable($sec, ['workforce']);
        $collab = $this->companyRole($sec, 'collab', 'Collaborateur', false, ['workforce.view']);
        $member = $this->user('sec-member@test.test', 'Mia', 'Member');
        $this->member($sec, $member, $collab);
        $this->activeContract($this->employee($sec, $member, '2024-01-01'), 'cdi', 35, '2024-01-01');

        // ── Beta Services (another trade) ──
        if (! Jobdomain::where('key', 'beta-services')->exists()) {
            Jobdomain::create(['key' => 'beta-services', 'label' => 'Beta Services', 'is_active' => true,
                'default_modules' => ['workforce', 'workforce_planning', 'workforce_payroll']]);
        }
        app(JobdomainRoles::class)->backfill(Jobdomain::where('key', 'beta-services')->firstOrFail());
        $beta = Company::updateOrCreate(['slug' => 'beta-services-e2e'],
            ['name' => 'Beta Services', 'plan_key' => 'pro', 'market_key' => 'FR', 'jobdomain_key' => 'beta-services', 'status' => 'active']);
        $ownerB = $this->user('ownerb@leezr.test', 'Owner', 'Beta');
        $this->owner($beta, $ownerB);
        $this->enable($beta, ['workforce', 'workforce_planning', 'workforce_payroll']);
        $this->activeContract($this->employee($beta, $ownerB, '2024-01-01'), 'cdi', 35, '2024-01-01');
    }

    /** @param list<string> $keys */
    private function enable(Company $company, array $keys): void
    {
        foreach ($keys as $key) {
            if (! ModuleActivationEngine::hasAnyReason($company, $key)) {
                $result = ModuleActivationEngine::enable($company, $key);
                if (! ($result['success'] ?? true)) {
                    throw new \RuntimeException("{$company->slug} : module {$key} refused — ".json_encode($result['data'] ?? []));
                }
            }
        }
    }
}
