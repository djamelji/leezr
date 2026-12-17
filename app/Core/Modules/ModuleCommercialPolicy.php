<?php

namespace App\Core\Modules;

use App\Core\Models\Company;

/**
 * ADR-732 (P0-A) — AUTORITÉ SERVEUR UNIQUE de commercialisation des modules.
 *
 * Un module n'est proposable à l'achat / à l'activation payante QUE si cette autorité le déclare
 * commercialisable. Un prix (`addon_pricing` en base) ne suffit JAMAIS. La décision repose sur la
 * DÉCLARATION de statut du manifeste (`commercialStatus`), maintenable et vérifiable — pas sur une
 * heuristique (nombre de routes/menus). Un module d'infrastructure sans frontend reste légitime ;
 * un module « vendable » sans statut commercialisable ne l'est pas.
 *
 * Consommée par : ModuleCatalogReadModel (ne propose pas le prix) + ModuleActivationEngine (refuse
 * l'activation même si le frontend est contourné). NE touche PAS EntitlementResolver → aucune
 * révocation silencieuse des droits/abonnements déjà attribués (ADR-732, garde-fou §6).
 */
class ModuleCommercialPolicy
{
    /** Statuts autorisant la vente. Bêta EXCLU par défaut : vente seulement sur politique explicite (§3). */
    public const SELLABLE_STATUSES = ['available'];

    /** COM-FIX-01 (CF2) — statut d'un addon Company qui ne déclare rien : jamais vendable (fail-safe). */
    public const UNQUALIFIED = 'unqualified';

    /**
     * Statut déclaré du module. COM-FIX-01 (CF2) : un addon Company SANS déclaration vaut 'unqualified' (non vendable) —
     * l'absence de qualification ne rend plus un module vendable. Un module core / platform n'est pas un objet de vente
     * (blockReason le refuse avant le statut) : sans déclaration il reste 'available' (livré), comme avant.
     */
    public static function statusFor(string $key): string
    {
        $m = ModuleRegistry::definitions()[$key] ?? null;
        if (! $m) {
            return self::UNQUALIFIED;
        }

        return $m->commercialStatus ?? (($m->scope === 'company' && $m->type === 'addon') ? self::UNQUALIFIED : 'available');
    }

    /** Le statut déclaré autorise-t-il la vente ? */
    public static function sellableStatus(string $key): bool
    {
        return in_array(self::statusFor($key), self::SELLABLE_STATUSES, true);
    }

    /**
     * COM-FIX-01 (CF2) — refus COMMERCIAL d'une activation (achat, devis, règlement, activation programmée), null si permis.
     * Disponibilité à la vente ≠ droit d'usage : un addon non commercialisable
     *  - qui porte un prix n'est jamais activé ni facturé (un prix sur un module non qualifié ne vend rien — ADR-732) ;
     *  - sans prix, n'est activable que par une société qui en détient déjà le droit d'usage, au sens EXACT de holdsRight() :
     *    actif aujourd'hui (ligne active ou raison d'activation), données d'un usage passé conservées (archivé), abonnement
     *    actif, ou octroi Platform non commercial (profil métier). « Déjà activé une fois » n'est PAS retenu : une ligne
     *    `company_modules` inactive ne le prouve pas (la réconciliation system:sync en écrit une par module) ; la preuve d'un
     *    usage passé est la donnée conservée. Rien n'est retiré à une société qui l'a.
     */
    public static function activationRefusal(Company $company, string $key): ?string
    {
        $manifest = ModuleRegistry::definitions()[$key] ?? null;
        if (! $manifest || $manifest->scope !== 'company' || $manifest->type === 'core' || self::sellableStatus($key)) {
            return null;
        }
        if (PlatformModule::where('key', $key)->value('addon_pricing') !== null) {
            return 'not_commercialisable';
        }

        return self::holdsRight($company, $key) ? null : 'not_commercialisable';
    }

    /**
     * COM-FIX-01 (Tenant Guardian R2) — the module or one of its (transitive) requirements cannot be sold to this company :
     * an activation / quote / payment brings its requirements along, so a non-sellable requirement that is not already
     * active for the company refuses the whole operation (it would otherwise be activated without any commercial check).
     *
     * @return array{reason: string, module: string}|null
     */
    public static function saleRefusal(Company $company, string $key): ?array
    {
        if (($reason = self::activationRefusal($company, $key)) !== null) {
            return ['reason' => $reason, 'module' => $key];
        }
        foreach (ModuleActivationEngine::collectTransitiveRequires($key) as $req) {
            if (! ModuleGate::isActive($company, $req) && self::activationRefusal($company, $req) !== null) {
                return ['reason' => 'dependency_not_commercialisable', 'module' => $req];
            }
        }

        return null;
    }

    /**
     * BILL-SEAT-01 (P4/P9) × COM-FIX-01 — the PRICE side of saleRefusal(), on the same perimeter : the module and every
     * (transitive) requirement the activation would bring along, each only when not active yet (acquired rights untouched).
     * A paid one whose price cannot be determined for this company refuses the activation : an undetermined price is never
     * free. The single canonical price authority is priceDetermined() (ModuleQuoteCalculator::determinable — the same rule
     * as blockReason, the quote and the per-seat contract) ; this method owns the traversal and the PlatformModule lookup.
     *
     * @return array{reason: string, module: string}|null
     */
    public static function pricingRefusal(Company $company, string $key): ?array
    {
        $scope = array_values(array_filter([$key, ...ModuleActivationEngine::collectTransitiveRequires($key)],
            fn (string $k) => ! ModuleGate::isActive($company, $k)));
        $modules = PlatformModule::whereIn('key', $scope)->get()->keyBy('key');
        foreach ($scope as $k) {
            $pm = $modules->get($k);
            if ($pm && $pm->addon_pricing !== null && ! self::priceDetermined($company, $pm)) {
                return ['reason' => 'pricing_undetermined', 'module' => $k];
            }
        }

        return null;
    }

    /**
     * Droit d'usage déjà détenu (jamais un achat) : activé (ligne active ou raison d'activation), données conservées d'un usage
     * passé (module archivé, P3-b), abonnement actif, ou octroi Platform du profil métier. Une ligne `company_modules` inactive
     * seule n'est PAS un droit : la réconciliation des droits en crée pour chaque module (system:sync).
     */
    public static function holdsRight(Company $company, string $key): bool
    {
        return CompanyModule::where('company_id', $company->id)->where('module_key', $key)->where('is_enabled_for_company', true)->exists()
            || CompanyModuleActivationReason::where('company_id', $company->id)->where('module_key', $key)->exists()
            || ModuleLifecycle::retainsData($company, $key)
            || \App\Core\Billing\CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', $key)->active()->exists()
            || in_array(EntitlementResolver::check($company, $key)['source'], ['jobdomain', 'jobdomain_dependency'], true);
    }

    /**
     * COM-FIX-01 (CF1, ADR-986 §2.4 et §12) — qui VOIT les données commerciales (prix catalogue, mode de tarification, montants
     * contractés, offres achetables) : `modules.manage` OU `billing.manage`, dans CETTE société. Un simple membre lit les
     * états d'activation (l'application s'y règle) mais aucun prix. Consulter ≠ configurer ≠ dépenser.
     */
    public static function viewsCommercialData(?\App\Core\Models\User $user, Company $company): bool
    {
        return $user !== null
            && ($user->hasCompanyPermission($company, 'modules.manage') || $user->hasCompanyPermission($company, 'billing.manage'));
    }

    /**
     * Le module est-il proposable à l'achat pour cette company ? Règles cumulatives (toutes requises) :
     *  - manifeste existe, scope 'company', type addon (ni core, ni outillage) ;
     *  - statut déclaré ∈ SELLABLE_STATUSES ;
     *  - commercialement activé en base (is_listed + is_sellable) ;
     *  - prix défini (addon_pricing non nul) ;
     *  - compatible avec le jobdomain de la company.
     */
    public static function isPurchasable(Company $company, string $key): bool
    {
        return self::blockReason($company, $key) === null;
    }

    /** Raison de blocage (pour messages & tests) ; null si réellement proposable. */
    public static function blockReason(Company $company, string $key): ?string
    {
        $manifest = ModuleRegistry::definitions()[$key] ?? null;
        if (! $manifest) {
            return 'unknown_module';
        }
        if ($manifest->scope !== 'company' || $manifest->type === 'core') {
            return 'not_a_company_addon';
        }
        if (! self::sellableStatus($key)) {
            return 'not_commercialisable';
        }

        $pm = PlatformModule::where('key', $key)->first();
        if (! $pm || ! $pm->is_listed || ! $pm->is_sellable || $pm->addon_pricing === null) {
            return 'not_offered';
        }

        $compatible = $pm->compatible_jobdomains_override ?? $manifest->compatibleJobdomains;
        if ($compatible !== null && ! in_array($company->jobdomain_key, $compatible, true)) {
            return 'incompatible_jobdomain';
        }

        // BILL-SEAT-01 (P9) — a price that cannot be determined (for this company : per seat needs an existing company and
        // a registered metric) is not purchasable : one commercial authority for catalogue, signup and activation
        if (! self::priceDetermined($company, $pm)) {
            return 'pricing_undetermined';
        }

        return null;
    }

    /** BILL-SEAT-01 — is the module's price determined for this company (never « free » when it is not) ? */
    public static function priceDetermined(Company $company, PlatformModule $pm): bool
    {
        $plan = $company->exists ? \App\Core\Billing\CompanyEntitlements::planKey($company) : ($company->plan_key ?? 'starter');

        // no count needed ; a company not created yet (signup probe) has a population of 0 by construction
        return \App\Core\Modules\Pricing\ModuleQuoteCalculator::determinable($pm, $plan, $company->exists ? $company : null, newCompany: ! $company->exists);
    }

    /**
     * Retour propriétaire (funnel) — un module peut-il être PRÉSENTÉ à un prospect (landing, tarifs, comparatif, funnel,
     * récapitulatif) ? Le socle Leezr (modules `core` : thème, membres, paramètres, documents de base, centre d'aide…)
     * n'est jamais un argument de vente ; une capacité n'est présentée que si elle est commercialisable ET pertinente
     * pour le métier choisi. Présentation seulement : ni le provisionnement, ni les droits, ni les dépendances ne lisent
     * cette règle.
     */
    public static function presentable(string $key, ?string $jobdomainKey): bool
    {
        $manifest = ModuleRegistry::definitions()[$key] ?? null;
        if (! $manifest || $manifest->scope !== 'company' || $manifest->type === 'core' || $manifest->hidden) {
            return false;
        }
        if (! self::sellableStatus($key)) {
            return false;
        }
        $pm = PlatformModule::where('key', $key)->first();
        $compatible = $pm?->compatible_jobdomains_override ?? $manifest->compatibleJobdomains;

        return $compatible === null || ($jobdomainKey !== null && in_array($jobdomainKey, $compatible, true));
    }

    /**
     * Invariant d'intégrité (utilisé par les tests) : un module déclaré commercialisable DOIT exposer
     * au moins une capacité réelle (route, item de nav, ou permission). Évite qu'une coquille vide soit
     * déclarée 'available'. Ce n'est PAS la garde runtime (qui repose sur le statut) mais un garde-fou CI.
     */
    public static function declaresRealCapability(string $key): bool
    {
        $manifest = ModuleRegistry::definitions()[$key] ?? null;
        if (! $manifest) {
            return false;
        }
        $caps = $manifest->capabilities;

        return ! empty($caps->routeNames) || ! empty($caps->navItems) || ! empty($manifest->permissions);
    }
}
