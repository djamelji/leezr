<?php

namespace Database\Seeders\Recipe;

use App\Core\Billing\Subscription;
use App\Core\Jobdomains\JobdomainGate;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\EntitlementResolver;
use App\Core\Modules\ModuleRegistry;

/**
 * R0 — ADR-982 (P2) company data extraction : the fictitious company « Transports Fictifs 59 » (selected BY NAME by
 * scripts/adr982-p2-fixture.php and the spec), its owner owner59@, a member p2.demandeur@ who may request a custom
 * extraction (data_extract.request + roles), a member recipient59@ with no right (the designated recipient of the
 * exceptional procedure) ; Platform operators p2b.gestion@ (companies) and p2b.except1@ / p2b.except2@ (exceptional
 * export, two operators).
 */
class RecipeP2Profile extends RecipeProfile
{
    public const COMPANY = 'Transports Fictifs 59';

    protected function seed(): void
    {
        $company = Company::updateOrCreate(['slug' => 'transports-fictifs-59'],
            ['name' => self::COMPANY, 'plan_key' => 'pro', 'market_key' => 'FR', 'jobdomain_key' => 'logistique', 'legal_status_key' => 'sas']);
        $this->owner($company, $this->user('owner59@leezr.test', 'Olivia', 'Fictive'));
        JobdomainGate::assignToCompany($company, 'logistique');
        Subscription::updateOrCreate(['company_id' => $company->id, 'plan_key' => 'pro'], [
            'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->endOfMonth(),
        ]);
        Subscription::where('company_id', $company->id)->whereNull('plan_price_cents')->get()
            ->each(fn (Subscription $s) => $s->update(['plan_price_cents' => $s->contractedPlanPriceCents(), 'plan_price_source' => 'subscribed']));
        foreach (array_keys(ModuleRegistry::forScope('company')) as $key) { // as DevSeeder : the entitled modules
            CompanyModule::updateOrCreate(['company_id' => $company->id, 'module_key' => $key],
                ['is_enabled_for_company' => EntitlementResolver::check($company, $key)['entitled']]);
        }

        $requester = $this->companyRole($company, 'p2_p2_demandeur', 'Demandeur P2', true, ['data_extract.request', 'roles.manage', 'roles.view']);
        $recipient = $this->companyRole($company, 'recette59', 'Recette 59', false, []);
        $this->member($company, $this->user('p2.demandeur@recette.test', 'Paul', 'Demandeur'), $requester);
        $this->member($company, $this->user('recipient59@leezr.test', 'Rémi', 'Destinataire'), $recipient);

        $gestion = $this->platformRole('p2b_gestion', 'P2 — gestion des sociétés (recette)', ['manage_companies', 'view_companies']);
        $exceptional = $this->platformRole('p2b_exceptional', 'P2 — export exceptionnel (recette)', ['exceptional_company_export', 'view_companies']);
        $this->platformUser('p2b.gestion@platform.test', 'Gaëlle', 'Gestion', $gestion);
        $this->platformUser('p2b.except1@platform.test', 'Éric', 'Premier', $exceptional);
        $this->platformUser('p2b.except2@platform.test', 'Elsa', 'Second', $exceptional);
    }
}
