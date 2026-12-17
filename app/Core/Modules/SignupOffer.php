<?php

namespace App\Core\Modules;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Plans\PlanRegistry;

/**
 * MF-3A (R-004, R-046, R-047) — the offer a company being created can subscribe to, decided by the SAME commercial
 * authority as the company catalogue (ModuleCommercialPolicy, applied to a transient company of the chosen JobDomain and
 * plan) and billed by the SAME rules as the activation (ModuleDependencyResolver closure, AddonBillingListener amounts).
 *
 * Consumers : the public catalogue (what is offered), the registration estimate (what is shown) and the registration
 * itself (what is accepted). A preview, internal or unpriced module is never offered ; a paid requirement is never
 * activated without being shown and chosen.
 */
class SignupOffer
{
    /**
     * Why this module cannot be subscribed at signup, null when it can.
     *
     * @return 'unknown_module'|'not_a_company_addon'|'not_commercialisable'|'not_offered'|'incompatible_jobdomain'|'plan_required'|'not_available_globally'|null
     */
    public static function blockReason(string $jobdomainKey, string $planKey, string $key): ?string
    {
        $company = new Company;
        $company->jobdomain_key = $jobdomainKey;
        if ($reason = ModuleCommercialPolicy::blockReason($company, $key)) {
            return $reason;
        }
        $manifest = ModuleRegistry::definitions()[$key];
        if ($manifest->minPlan !== null && ! PlanRegistry::meetsRequirement($planKey, $manifest->minPlan)) {
            return 'plan_required';
        }
        // BILL-SEAT-01 (P7) — a module whose activation would bring a price that cannot be determined (a metric nobody
        // counts, parameters missing for the plan) is not offered at signup : never started free, never shown as 0 €
        foreach (ModuleDependencyResolver::resolve([$key])['all'] as $k) {
            if (self::monthlyAmount($planKey, $k) === null) {
                return 'pricing_undetermined';
            }
        }

        return ModuleGate::isEnabledGlobally($key) ? null : 'not_available_globally';
    }

    /**
     * Monthly amount the activation of this module bills (cents) — AddonBillingListener's own computation. BILL-SEAT-01 :
     * null when it cannot be determined before the company exists (never read as 0).
     */
    public static function monthlyAmount(string $planKey, string $key): ?int
    {
        $pm = PlatformModule::where('key', $key)->first();

        return $pm && $pm->addon_pricing !== null ? ModuleQuoteCalculator::priceForNewCompany($pm, $planKey)->monthlyCents : 0;
    }

    /** BILL-SEAT-01 — a per-seat module is a contract even at 0 € today : never « started free » with the company */
    private static function perSeat(string $key): bool
    {
        return (PlatformModule::where('key', $key)->first()?->addon_pricing['pricing_model'] ?? null) === 'per_seat';
    }

    /**
     * The modules offered at signup for this JobDomain and plan (its own modules excluded), each with the PAID modules
     * its activation would also activate and bill.
     *
     * @return list<array{key: string, amount: int, paid_requires: list<string>}>
     */
    public static function offered(Jobdomain $jobdomain, string $planKey): array
    {
        $own = $jobdomain->default_modules ?? [];
        $offered = [];
        foreach (ModuleRegistry::forScope('company') as $key => $manifest) {
            // a module of the JobDomain is started with the company only when it costs nothing (ADR-821 : a PAID option
            // the trade recommends is not granted free — it stays an option, offered and consented like any other)
            if (self::blockReason($jobdomain->key, $planKey, $key) !== null) {
                continue;
            }
            $amount = (int) self::monthlyAmount($planKey, $key);
            if (in_array($key, $own, true) && $amount === 0 && ! self::perSeat($key)) {
                continue;
            }
            $offered[] = ['key' => $key, 'amount' => $amount, 'paid_requires' => self::paidRequires($planKey, $key)];
        }

        return $offered;
    }

    /**
     * The paid modules the activation of $key also activates (transitively). Commercial inclusion is decided by the price
     * (the billing rule), never by the JobDomain's recommendation : a priced requirement is always shown and consented.
     *
     * @return list<string>
     */
    public static function paidRequires(string $planKey, string $key): array
    {
        $added = array_keys(ModuleDependencyResolver::resolve([$key])['added']);

        return array_values(array_filter($added, fn ($k) => (self::monthlyAmount($planKey, $k) ?? 1) > 0)); // undetermined : never « included »
    }

    /**
     * Server-side consent at signup : every chosen module must be offered, and every PAID module its activation would add
     * must have been chosen (shown and accepted) too. Null when the selection is acceptable.
     *
     * @param  list<string>  $keys
     * @return array{key: string, reason: string, required_by?: string}|null
     */
    public static function refusal(string $jobdomainKey, string $planKey, array $keys, ?string $marketKey = null): ?array
    {
        foreach ($keys as $key) {
            if ($reason = self::blockReason($jobdomainKey, $planKey, $key)) {
                return ['key' => $key, 'reason' => $reason];
            }
        }
        // the activation engine refuses Workforce on a Market without validated referentials (RC doc 40) : said here,
        // before anything is created, never discovered as a silent refusal
        foreach (ModuleDependencyResolver::resolve($keys)['all'] as $key) {
            if (\App\Core\Workforce\WorkforceMarketReadiness::isWorkforceModule($key) && ! \App\Core\Workforce\WorkforceMarketReadiness::ready($marketKey)) {
                return ['key' => $key, 'reason' => 'market_not_ready'];
            }
        }
        foreach ($keys as $key) {
            foreach (self::paidRequires($planKey, $key) as $required) {
                if (! in_array($required, $keys, true)) {
                    return ['key' => $required, 'reason' => 'paid_requirement_not_chosen', 'required_by' => $key];
                }
            }
        }

        return null;
    }

    /**
     * What the activation of this selection bills each month, one entry per module (requirements included) — the lines of
     * the registration estimate.
     *
     * @param  list<string>  $keys
     * @return array<string, int> module key => monthly amount (cents), only the modules that cost something
     */
    public static function billed(string $planKey, array $keys): array
    {
        $billed = [];
        foreach (ModuleDependencyResolver::resolve($keys)['all'] as $key) {
            $amount = self::monthlyAmount($planKey, $key);
            if ($amount === null) {
                throw new \App\Core\Modules\Pricing\UndeterminedPriceException($key, 'signup'); // BILL-SEAT-01 : never quoted as 0
            }
            if ($amount > 0) {
                $billed[$key] = $amount;
            }
        }

        return $billed;
    }

    /**
     * The registration quote and its fingerprint — the SAME computation for the estimate the screen shows and for the
     * registration that accepts it (PricingEngine::forRegistration, closure of the chosen options included).
     *
     * @param  list<string>  $addonKeys
     * @return array{breakdown: \App\Core\Billing\DTOs\PriceBreakdown, hash: string}
     */
    public static function quote(string $jobdomainKey, string $planKey, string $interval, string $marketKey, array $addonKeys, ?\App\Core\Billing\BillingCoupon $coupon, string $locale = 'fr-FR'): array
    {
        $keys = array_values(array_unique($addonKeys));
        sort($keys);
        $breakdown = \App\Core\Billing\PricingEngine::forRegistration($planKey, $interval, $marketKey, $coupon, $keys, $locale);
        $seats = self::seatTerms($planKey, $keys);
        // BILL-SEAT-01 (P13) — the per-seat terms are part of what is accepted : shown with the estimate, in its fingerprint
        $context = ['jobdomain' => $jobdomainKey, 'plan' => $planKey, 'interval' => $interval, 'market' => $marketKey, 'options' => $keys]
            + ($seats !== [] ? ['seats' => $seats] : []);

        return ['breakdown' => $breakdown, 'hash' => $breakdown->fingerprint($context), 'seat_terms' => $seats];
    }

    /**
     * BILL-SEAT-01 (P13) — the per-seat terms of the selection (requirements included) : included units and unit price of
     * the plan, the contract the activation records. A new company counts 0 : nothing billed today, these terms afterwards.
     *
     * @param  list<string>  $keys
     * @return array<string, array{metric: string, included: int, unit_cents: int}>
     */
    public static function seatTerms(string $planKey, array $keys): array
    {
        $terms = [];
        foreach (ModuleDependencyResolver::resolve($keys)['all'] as $key) {
            $pm = PlatformModule::where('key', $key)->first();
            $price = $pm ? \App\Core\Modules\Pricing\ModuleQuoteCalculator::priceForNewCompany($pm, $planKey) : null;
            if ($price && $price->isPerSeat() && $price->isDetermined()) {
                $terms[$key] = ['metric' => (string) $price->metric, 'included' => (int) $price->included, 'unit_cents' => (int) $price->unitCents];
            }
        }
        ksort($terms);

        return $terms;
    }

    /** The refusal said to the person, naming the option (and the one that needs it). */
    public static function refusalMessage(array $refusal): string
    {
        $key = match ($refusal['reason']) {
            'plan_required', 'market_not_ready', 'paid_requirement_not_chosen' => $refusal['reason'],
            default => 'unavailable',
        };

        return __('modules.signup.'.$key, ['module' => ModuleActivationEngine::label($refusal['key']),
            'required_by' => isset($refusal['required_by']) ? ModuleActivationEngine::label($refusal['required_by']) : '']);
    }
}
