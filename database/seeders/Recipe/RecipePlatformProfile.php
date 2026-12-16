<?php

namespace Database\Seeders\Recipe;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Modules\PlatformModule;
use App\Modules\Platform\Jobdomains\JobdomainFunctions;
use App\Modules\Platform\Jobdomains\JobdomainRoles;
use App\Modules\Platform\Jobdomains\UseCases\CreateJobdomainData;
use App\Modules\Platform\Jobdomains\UseCases\CreateJobdomainUseCase;

/**
 * R0 — Platform side of the reference journeys :
 *   - the logistics trade's job functions (organization preset, published through JobdomainFunctions) and their smart
 *     contract drafts (contract_logistique_<function> : Platform's cariste template is opened by the document editor) ;
 *   - a second, fictitious trade « restauration_fiction » created as Platform creates one (CreateJobdomainUseCase) ;
 *   - the « Rôles du métier » of every trade proposed from what exists (JobdomainRoles::backfill — empty on a fresh seed) ;
 *   - the Platform modules the Device Manager and Live Cockpit journeys use, enabled.
 */
class RecipePlatformProfile extends RecipeProfile
{
    /** the logistics functions of the reference journeys (title, access role proposed by Platform, staff group) */
    public const LOGISTICS_FUNCTIONS = [
        ['key' => 'ops_manager', 'title' => "Responsable d'exploitation", 'department_key' => 'exploitation', 'level' => 'manager'],
        ['key' => 'chauffeur_livreur', 'title' => 'Chauffeur-livreur', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'activities' => ['driving'], 'access_role' => 'driver', 'staff_group' => 'roulant'],
        ['key' => 'chauffeur_poids_lourd', 'title' => 'Chauffeur poids lourd', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'activities' => ['driving'], 'access_role' => 'driver', 'staff_group' => 'roulant'],
        ['key' => 'preparateur_commandes', 'title' => 'Préparateur de commandes', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'staff_group' => 'sedentaire'],
        ['key' => 'cariste', 'title' => 'Cariste', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'staff_group' => 'sedentaire'],
    ];

    public const LOGISTICS_DEPARTMENTS = [
        ['key' => 'direction', 'name' => 'Direction', 'parent_key' => null, 'sort_order' => 0],
        ['key' => 'exploitation', 'name' => 'Exploitation', 'parent_key' => 'direction', 'sort_order' => 1],
    ];

    protected function seed(): void
    {
        $functions = app(JobdomainFunctions::class);
        $logistics = Jobdomain::where('key', 'logistique')->firstOrFail();
        $current = array_column($functions->show($logistics)['functions'], 'key');
        if (array_diff(array_column(self::LOGISTICS_FUNCTIONS, 'key'), $current) !== []) {
            $functions->store($logistics, self::LOGISTICS_FUNCTIONS, self::LOGISTICS_DEPARTMENTS, null);
            $functions->publish($logistics, null);
        }
        foreach (self::LOGISTICS_FUNCTIONS as $f) {
            $functions->contractTemplate($logistics, $f['key'], $f['title'], null); // a draft per function, created once
        }

        if (! Jobdomain::where('key', 'restauration_fiction')->exists()) {
            app(CreateJobdomainUseCase::class)->execute(new CreateJobdomainData(
                key: 'restauration_fiction', label: 'Restauration (fiction)', defaultModules: ['workforce'], sector: 'Hôtellerie-restauration',
            ));
        }

        $roles = app(JobdomainRoles::class);
        foreach (Jobdomain::orderBy('id')->get() as $jd) {
            $roles->backfill($jd);
        }

        PlatformModule::whereIn('key', ['platform.devices', 'platform.live_cockpit'])->update(['is_enabled_globally' => true]);
    }
}
