<?php

namespace App\Core\Modules;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyEntitlements;
use App\Core\Models\Company;

/**
 * Read model that builds the full module catalog for a company.
 * Combines platform_modules + company_modules + capabilities + entitlements into a single list.
 *
 * ADR-163: Adds display_state (from ModuleDisplayStateResolver), filters out
 * incompatible jobdomain modules and SYSTEM-state modules from the catalog.
 */
class ModuleCatalogReadModel
{
    /**
     * COM-FIX-01 (CF1, ADR-986 §2.4) — the commercial fields of a catalogue entry : catalogue price, pricing / purchase mode,
     * purchasability, category (premium = priced), paid subscription and its frozen amount — and (Tenant Guardian R1) every
     * offer / plan / upsell hint : the plan it needs or would unlock, the entitlement source and reason, whether it is
     * included in the offer, presentable, recommended, featured, its commercial status. Served only to the commercial audience
     * (ModuleCommercialPolicy::viewsCommercialData) ; null for everyone else, decided by the server.
     */
    public const COMMERCIAL_FIELDS = ['addon_pricing', 'pricing_mode', 'purchasable', 'purchase_mode', 'category',
        'is_subscribed', 'contracted_amount_cents', 'subscribed_interval',
        'presentable', 'min_plan', 'upgrade_target_plan', 'is_entitled', 'entitlement_source', 'entitlement_reason',
        'is_included', 'recommended_for_jobdomain', 'is_featured', 'commercial_status',
        'list_price']; // R2.4 — the server's indicative price is commercial data too

    /**
     * R1 — the display state an employee may read : active, or not active (`inactive`, reason withheld). The commercial states
     * (included / available / locked_plan / locked_addon / contact_sales) are never told to a non-commercial viewer ; the
     * regulatory unavailability (market_not_ready, not commercial) is kept.
     */
    public const NEUTRAL_INACTIVE = 'inactive';

    /**
     * The catalogue as THIS member of THIS company may read it : activation states for every member (the application gates
     * its features on them), commercial data only for modules.manage / billing.manage (ADR-986 §12 « Voir un prix »).
     */
    public static function forViewer(Company $company, ?\App\Core\Models\User $user): array
    {
        $modules = static::forCompany($company);

        return ModuleCommercialPolicy::viewsCommercialData($user, $company) ? $modules : static::withoutCommercialData($modules);
    }

    /** Every commercial field nulled (graceful absence : the keys stay, the values are gone). */
    public static function withoutCommercialData(array $modules): array
    {
        $blank = array_fill_keys(self::COMMERCIAL_FIELDS, null);

        return array_map(fn (array $m) => array_merge($m, $blank, ['display_state' => match (true) {
            (bool) ($m['is_active'] ?? false) => ModuleDisplayState::ACTIVE->value,
            ($m['display_state'] ?? null) === ModuleDisplayState::MARKET_NOT_READY->value => ModuleDisplayState::MARKET_NOT_READY->value,
            default => self::NEUTRAL_INACTIVE,
        }]), $modules);
    }

    /**
     * Get the full module catalog for a company.
     * Returns all visible, jobdomain-compatible modules with their display state.
     */
    public static function forCompany(Company $company): array
    {
        $companyModuleKeys = array_keys(ModuleRegistry::forScope('company'));
        $setupSvc = new \App\Core\Modules\Setup\ModuleSetupService($company); // ADR-803

        $platformModules = PlatformModule::whereIn('key', $companyModuleKeys)
            ->orderBy('sort_order')
            ->get();

        $companyModules = CompanyModule::where('company_id', $company->id)
            ->get()
            ->keyBy('module_key');

        $activationReasons = CompanyModuleActivationReason::where('company_id', $company->id)
            ->get(['module_key', 'reason', 'source_module_key'])
            ->groupBy('module_key');

        $entitlements = EntitlementResolver::allForCompany($company);

        // ADR-621 (LOT 6d): the PAID addon subscriptions actually contracted (distinct from technical
        // activation and from contractual entitlement). Carries the FROZEN snapshot price (ADR-220).
        $addonSubs = CompanyAddonSubscription::where('company_id', $company->id)->active()->get()->keyBy('module_key');

        $lifecycle = ModuleLifecycle::pendingFor($company); // P3-a
        $historyModules = ModuleHistoryAccess::declaredModules();

        // ADR-167a: jobdomain is always present — structural invariant
        $jobdomain = $company->jobdomain;
        $companyPlan = CompanyEntitlements::planKey($company);
        $currency = self::currencyFor($company); // R2.4 — read only, never creates a wallet

        // ADR-208: Compute reverse dependency map (in-memory, no DB query)
        $dependentsMap = [];

        foreach (ModuleRegistry::forScope('company') as $k => $m) {
            foreach ($m->requires as $req) {
                $dependentsMap[$req][] = $k;
            }
        }

        return $platformModules
            ->sortBy(fn (PlatformModule $pm) => $pm->sort_order_override ?? $pm->sort_order)
            ->values()
            ->map(function (PlatformModule $pm) use ($company, $companyModules, $activationReasons, $entitlements, $jobdomain, $companyPlan, $currency, $dependentsMap, $addonSubs, $setupSvc, $lifecycle, $historyModules) {
                $cm = $companyModules->get($pm->key);
                $capabilities = ModuleRegistry::capabilities($pm->key);
                $manifest = ModuleRegistry::definitions()[$pm->key] ?? null;
                $entitlement = $entitlements[$pm->key] ?? ['entitled' => false, 'source' => null, 'reason' => 'unknown_module'];

                if (! $manifest) {
                    return null;
                }

                // Logistics Only (ADR-818) — un module non livré (« en préparation ») n'est plus exposé au
                // catalogue d'une société qui ne l'a pas : aucun « bientôt disponible ». Une société qui l'a déjà
                // (activation ou abonnement historique) le garde visible : rien n'est désactivé rétroactivement.
                // COM-FIX-01 (R3) : « l'a déjà » = un droit d'usage détenu (ModuleCommercialPolicy::holdsRight : actif, données
                // d'un usage passé, abonnement actif, octroi du profil métier) — désactivé, il reste listé, réactivable, avec
                // son historique archivé.
                // Un module NON LIVRÉ (aucune capacité réelle : suivi, flotte, analytique) n'est exposé que s'il est déjà en place
                // (ADR-818) : un octroi du profil métier ne fait pas apparaître une coquille vide.
                $heldOffSale = ! ModuleCommercialPolicy::sellableStatus($pm->key)
                    && (($cm?->is_enabled_for_company) || $addonSubs->has($pm->key)
                        || (ModuleCommercialPolicy::declaresRealCapability($pm->key) && ModuleCommercialPolicy::holdsRight($company, $pm->key)));
                if (! ModuleCommercialPolicy::sellableStatus($pm->key) && ! $heldOffSale) {
                    return null;
                }

                // ADR-163/204: Exclude modules incompatible with company's jobdomain
                // ADR-167a: jobdomain is always present — no null check
                // ADR-203: DB override takes priority over manifest
                $compatibleJobdomains = $pm->compatible_jobdomains_override ?? $manifest->compatibleJobdomains;
                if ($compatibleJobdomains !== null) {
                    if (! in_array($jobdomain->key, $compatibleJobdomains, true)) {
                        return null;
                    }
                }

                // ADR-209: Use ModuleGate (checks entitlement + activation reason)
                // instead of raw DB flag which can be stale
                $isActive = ModuleGate::isActive($company, $pm->key);

                $type = $manifest->type;
                $minPlan = $pm->min_plan_override ?? $manifest->minPlan;

                // ADR-163: Compute display state
                $displayState = ModuleDisplayStateResolver::resolve(
                    $manifest, $pm, $entitlement, $isActive, $jobdomain, $companyPlan,
                );

                // ADR-163: SYSTEM modules are never exposed to the frontend
                if ($displayState === ModuleDisplayState::SYSTEM) {
                    return null;
                }
                // G.1 (ADR-909) — a Workforce module on a Market without validated referentials is UNAVAILABLE for a regulatory
                // reason (not commercial, not « requested ») unless it is effectively active already
                if (! $isActive && \App\Core\Workforce\WorkforceMarketReadiness::isWorkforceModule($pm->key) && ! \App\Core\Workforce\WorkforceMarketReadiness::ready($company->market_key ?? null)) {
                    $displayState = ModuleDisplayState::MARKET_NOT_READY;
                }

                // ADR-732 (P0-A) — autorité commerciale unique : un module non commercialisable n'expose
                // AUCUN prix commandable (addon_pricing/purchase_mode neutralisés) et porte son statut
                // (« preview » → « En préparation »). Les abonnements déjà contractés restent visibles
                // (is_subscribed) — aucune révocation.
                $commercialStatus = ModuleCommercialPolicy::statusFor($pm->key);
                $purchasable = ModuleCommercialPolicy::isPurchasable($company, $pm->key);
                // Neutralisation du prix commandable UNIQUEMENT pour les statuts non vendables (preview/
                // internal/demo/deprecated). Un module 'available' non self-service (contact_sales) garde
                // son CTA et son mode d'achat — seul le prix « acheter maintenant » est retiré aux non-vendables.
                $sellableStatus = in_array($commercialStatus, ModuleCommercialPolicy::SELLABLE_STATUSES, true);

                return [
                    'key' => $pm->key,
                    'name' => $pm->display_name_override ?? $pm->name,
                    'description' => $pm->description_override ?? $pm->description,
                    'is_enabled_globally' => $pm->is_enabled_globally,
                    'is_enabled_for_company' => $cm?->is_enabled_for_company ?? false,
                    'is_active' => $isActive,
                    // P3-a — the scheduled activation / deactivation (null : none) ; the state stays derived from the reasons
                    'lifecycle' => $lifecycle[$pm->key] ?? null,
                    // P3-b — active | archived (deactivated after being used : its data are kept) | never_used ; and whether
                    // its history can be consulted read-only (the module declares historical reads)
                    'lifecycle_state' => $state = ($isActive ? ModuleLifecycle::ACTIVE : (ModuleLifecycle::retainsData($company, $pm->key) ? ModuleLifecycle::ARCHIVED : ModuleLifecycle::NEVER_USED)),
                    'to_regularise' => $isActive ? ModuleLifecycle::toRegularise($company, $pm->key) : null, // P3-d
                    'history_readable' => $state === ModuleLifecycle::ARCHIVED && in_array($pm->key, $historyModules, true),
                    // G.1 (ADR-909) — three distinct states : REQUESTED (configuration row), ACTIVE (effective activation), and
                    // REGULATORY unavailability (a Workforce module on a Market without validated referentials) — never merged
                    'activation_state' => $isActive ? 'active' : ($displayState === ModuleDisplayState::MARKET_NOT_READY ? 'market_not_ready'
                        : (($cm?->is_enabled_for_company ?? false) ? 'requested_not_effective' : 'inactive')),
                    'capabilities' => $capabilities?->toArray() ?? [],
                    'type' => $type,
                    'domain' => $manifest->domain, // R2.4 — functional domain (presentation only)
                    // owner's rule — what may be presented as an offer (never the Leezr base) : the SAME authority as the public pages
                    'presentable' => ModuleCommercialPolicy::presentable($pm->key, $company->jobdomain_key),
                    'category' => self::deriveCategory($type, $pm->addon_pricing !== null, $minPlan, $manifest->compatibleJobdomains),
                    'settings_panels' => $capabilities?->settingsPanels ?? [],
                    'is_entitled' => $entitlement['entitled'],
                    'entitlement_source' => $entitlement['source'],
                    'entitlement_reason' => $entitlement['reason'],
                    'requires' => $manifest->requires,
                    // ADR-820 : proposé par le profil métier (jamais activé ni acheté pour autant)
                    'recommended_for_jobdomain' => in_array($pm->key, (array) ($jobdomain->recommended_modules ?? []), true),
                    // Logistics Only : « requis par » ne nomme jamais un module non livré absent de la société.
                    'dependents' => array_values(array_filter($dependentsMap[$pm->key] ?? [], fn ($d) => in_array(ModuleCommercialPolicy::statusFor($d), ModuleCommercialPolicy::SELLABLE_STATUSES, true)
                        || ($companyModules->get($d)?->is_enabled_for_company)
                        || (ModuleCommercialPolicy::declaresRealCapability($d) && ModuleCommercialPolicy::holdsRight($company, $d)))),
                    // R3 — a module off sale the company holds a right to, not active, that it may put back in service itself
                    // (the activation engine accepts it : same holdsRight, entitlement granted) — never an offer, never a price
                    // (a priced module off sale is never re-activated : ADR-732, saleRefusal says so — it stays « in preparation »)
                    'reactivatable' => $heldOffSale && ! $isActive && $entitlement['entitled'] && ModuleCommercialPolicy::saleRefusal($company, $pm->key) === null,
                    'min_plan' => $minPlan,
                    'commercial_status' => $commercialStatus,
                    'purchasable' => $purchasable,
                    'pricing_mode' => $sellableStatus ? $pm->effectivePricingModeFor($company) : 'unavailable',
                    'addon_pricing' => $sellableStatus ? $pm->addon_pricing : null,
                    // R2.4 (Q2) — THE indicative monthly price, computed by the server (ModuleQuoteCalculator::price, the same authority as
                    // the quote and the invoice) ; null when the module is not purchasable or its price is undetermined (never « free »)
                    'list_price' => $purchasable ? self::listPrice($pm, $companyPlan, $company, $currency) : null,
                    'icon_type' => $pm->icon_type ?? $manifest->iconType ?? 'tabler',
                    'icon_name' => $pm->icon_name ?? $manifest->iconRef ?? 'tabler-puzzle',
                    'activation_reasons' => ($activationReasons->get($pm->key) ?? collect())
                        ->map(fn ($r) => [
                            'reason' => $r->reason,
                            'source_module_key' => $r->source_module_key,
                        ])
                        ->values()
                        ->all(),

                    // ADR-163: Display state engine fields
                    'display_state' => $displayState->value,
                    'upgrade_target_plan' => $displayState === ModuleDisplayState::LOCKED_PLAN ? $minPlan : null,
                    'purchase_mode' => $sellableStatus ? self::derivePurchaseMode($displayState) : null,
                    'is_featured' => $manifest->marketplace['featured'] ?? false,
                    'is_included' => $displayState === ModuleDisplayState::INCLUDED,

                    // ADR-621 (LOT 6d): paid-subscription truth, distinct from activation/entitlement.
                    // is_subscribed = a real paid CompanyAddonSubscription exists; contracted_amount_cents
                    // is its FROZEN snapshot price (HT) — NOT the current catalog price.
                    'is_subscribed' => $addonSubs->has($pm->key),
                    'contracted_amount_cents' => $addonSubs->get($pm->key)?->amount_cents,
                    'subscribed_interval' => $addonSubs->get($pm->key)?->interval,

                    // ADR-803 — guided-configuration state (null = module without setup contract, historical path).
                    'setup_status' => $setupSvc->status($pm->key),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private static function deriveCategory(string $type, bool $hasAddonPricing, ?string $minPlan, ?array $compatibleJobdomains): string
    {
        if ($type === 'core') {
            return 'core';
        }
        if ($hasAddonPricing && $minPlan !== null) {
            return 'premium';
        }
        if ($compatibleJobdomains !== null) {
            return 'industry';
        }

        return 'addon';
    }

    /**
     * R2.4 (Q2) — the indicative monthly price HT of a purchasable module, from THE price authority (ModuleQuoteCalculator::price :
     * flat, plan_flat, per seat counted for this company). An undetermined price is null — never a 0 read as « free ». The
     * exact amount charged (prorata, tax) stays the quote's (GET /modules/quote).
     *
     * @return array{amount_cents: int, currency: string, interval: string, tax: string, model: string, included: ?int, unit_cents: ?int, counted: ?int}|null
     */
    public static function listPrice(PlatformModule $pm, string $planKey, Company $company, string $currency): ?array
    {
        try {
            $price = \App\Core\Modules\Pricing\ModuleQuoteCalculator::price($pm, $planKey, $company);
        } catch (\Throwable) {
            return null; // a metric that cannot be counted : undetermined, the catalogue never invents an amount
        }
        if (! $price->isDetermined()) {
            return null;
        }
        $seat = $price->seatTerms();

        return [
            'amount_cents' => (int) $price->monthlyCents,
            'currency' => $currency,
            'interval' => 'month',
            'tax' => 'excl',
            'model' => $price->model,
            'included' => $seat['included'] ?? null,
            'unit_cents' => $seat['unit_cents'] ?? null,
            'counted' => $seat['counted'] ?? null,
        ];
    }

    /** R2.4 — the company's billing currency, read without side effect (the wallet's, else the market's, else the default). */
    public static function currencyFor(Company $company): string
    {
        return \App\Core\Billing\CompanyWallet::where('company_id', $company->id)->value('currency')
            ?? $company->market?->currency
            ?? config('billing.default_currency', 'EUR');
    }

    /**
     * R2.4 (ChatGPT Q3) — « En préparation » : modules that are preview (not commercialisable), that Platform chose to show
     * (`show_as_upcoming`, editorial control) and that are relevant to the company's JobDomain, which the company does not
     * already list. Presentation only : key, name, domain, icon — NO price, NO purchase mode, NO action.
     *
     * @return list<array{key: string, name: string, domain: ?string, icon_type: string, icon_name: string}>
     */
    public static function upcoming(Company $company, array $listedKeys = []): array
    {
        $definitions = ModuleRegistry::forScope('company');

        return PlatformModule::whereIn('key', array_keys($definitions))
            ->where('show_as_upcoming', true)
            ->orderBy('sort_order')
            ->get()
            ->filter(function (PlatformModule $pm) use ($definitions, $company, $listedKeys) {
                $manifest = $definitions[$pm->key];
                $compatible = $pm->compatible_jobdomains_override ?? $manifest->compatibleJobdomains;

                return $manifest->type !== 'core' && ! $manifest->hidden
                    && ModuleCommercialPolicy::statusFor($pm->key) === 'preview'
                    && ! in_array($pm->key, $listedKeys, true)
                    && ($compatible === null || in_array($company->jobdomain_key, $compatible, true));
            })
            ->map(fn (PlatformModule $pm) => [
                'key' => $pm->key,
                'name' => $pm->display_name_override ?? $pm->name,
                'domain' => $definitions[$pm->key]->domain,
                'icon_type' => $pm->icon_type ?? $definitions[$pm->key]->iconType,
                'icon_name' => $pm->icon_name ?? $definitions[$pm->key]->iconRef,
            ])
            ->values()
            ->all();
    }

    private static function derivePurchaseMode(ModuleDisplayState $state): ?string
    {
        return match ($state) {
            ModuleDisplayState::LOCKED_PLAN => 'plan',
            ModuleDisplayState::LOCKED_ADDON => 'addon',
            ModuleDisplayState::CONTACT_SALES => 'sales',
            default => null,
        };
    }

    /**
     * Get only active modules for a company (for frontend consumption).
     */
    public static function activeForCompany(Company $company): array
    {
        return array_values(array_filter(
            static::forCompany($company),
            fn (array $module) => $module['is_active'],
        ));
    }
}
