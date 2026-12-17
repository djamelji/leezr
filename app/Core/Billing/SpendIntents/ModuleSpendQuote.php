<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\CompanyWallet;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\TaxResolver;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleDependencyResolver;
use App\Modules\Core\Billing\Services\TaxContextResolver;

/**
 * Billing Lot 6b — the canonical quote of a module activation settled immediately : the module and its PAID dependencies
 * not active yet, each line being exactly what AddonBillingListener would invoice (prorata aligned on the subscription,
 * interval, plan-dependent price) ; tax and total computed like InvoiceIssuer::finalize (tax on the subtotal, tax mode).
 * The hash identifies the accepted spend and its financial conditions : any change → a new acceptance.
 */
final class ModuleSpendQuote
{
    /** @return array{module_key: string, modules: list<string>, lines: list<array>, subtotal: int, tax_rate_bps: int, tax_amount: int, total: int, tax_mode: string, currency: string, hash: string}|null */
    public static function for(Company $company, string $moduleKey): ?array
    {
        $keys = ModuleDependencyResolver::resolve([$moduleKey])['all'];
        $active = CompanyModule::where('company_id', $company->id)->whereIn('module_key', $keys)
            ->where('is_enabled_for_company', true)->pluck('module_key')->all();
        $modules = array_values(array_diff($keys, $active));

        $lines = [];
        foreach ($modules as $key) {
            if ($line = AddonBillingListener::activationLine($company, $key)) {
                $lines[] = $line;
            }
        }
        if ($lines === []) {
            return null;
        }

        $policy = PlatformBillingPolicy::instance();
        $subtotal = array_sum(array_column($lines, 'amount'));
        $rate = TaxContextResolver::resolve($company)->taxRateBps;
        $tax = TaxResolver::compute($subtotal, $rate);
        $mode = $policy->tax_mode ?? 'exclusive';
        $total = $mode === 'inclusive' ? $subtotal : $subtotal + $tax;
        $currency = CompanyWallet::where('company_id', $company->id)->value('currency') ?? $company->market?->currency ?? config('billing.default_currency', 'EUR');

        $quote = ['module_key' => $moduleKey, 'modules' => $modules, 'lines' => $lines, 'subtotal' => $subtotal, 'tax_rate_bps' => $rate,
            'tax_amount' => $tax, 'total' => $total, 'tax_mode' => $mode, 'currency' => $currency];
        $quote['hash'] = hash('sha256', json_encode([
            'kind' => 'module_activation', 'company' => $company->id, 'module' => $moduleKey, 'modules' => $modules,
            'lines' => array_map(fn ($l) => [$l['module_key'], $l['amount'], $l['period_start'], $l['period_end']], $lines),
            'rate' => $rate, 'mode' => $mode, 'total' => $total, 'currency' => $currency,
        ]));

        return SpendSplit::apply($company, $quote, 'module_activation', 'module_key', $moduleKey); // ADR-964.2
    }

    /**
     * MF-3A — the financial TERMS a company accepts when it activates a module (now, or on $effectiveAt) : every module of
     * the activation that costs something (the module and its paid requirements not active yet — a shared requirement once,
     * an active or free one never), its recurring price and the billing interval, the immediate charge when there is one
     * (this class's own quote : prorata, period), tax rate and mode, currency, and the effective date. Null when the
     * activation costs nothing (free or included) : no financial confirmation is asked then.
     *
     * The hash is the consent : the quote returns it, the activation recomputes it under the spend lock and refuses any
     * difference — nothing activated, nothing billed.
     *
     * @return array{module_key: string, recurring: array<string, int>, interval: string, immediate_total: ?int, currency: string, tax_rate_bps: int, tax_mode: string, effective_at: ?string, hash: string}|null
     */
    public static function terms(Company $company, string $moduleKey, ?\Carbon\CarbonInterface $effectiveAt = null): ?array
    {
        $keys = ModuleDependencyResolver::resolve([$moduleKey])['all'];
        $active = CompanyModule::where('company_id', $company->id)->whereIn('module_key', $keys)
            ->where('is_enabled_for_company', true)->pluck('module_key')->all();
        $plan = \App\Core\Billing\CompanyEntitlements::planKey($company);
        $recurring = [];
        $seats = [];
        foreach (array_diff($keys, $active) as $key) {
            // an add-on still running until its deactivation date (grace period) is restored at its contracted price, no
            // new commitment (AddonBillingListener ADR-341) : not part of these terms
            $addon = \App\Core\Billing\CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', $key)->first();
            if ($addon?->deactivated_at && $addon->deactivated_at->gt(now())) {
                continue;
            }
            $pm = \App\Core\Modules\PlatformModule::where('key', $key)->first();
            if (! $pm || $pm->addon_pricing === null) {
                continue;
            }
            // BILL-SEAT-01 (P3) — undetermined : refused (exception), never « null = free, no consent » ; a per-seat price
            // is consented even at a legitimate zero today, with its terms (count, included units, unit price) in the hash
            $price = \App\Core\Modules\Pricing\ModuleQuoteCalculator::price($pm, $plan, $company, $effectiveAt ? \Carbon\CarbonImmutable::instance($effectiveAt) : null);
            $monthly = $price->monthlyOrFail($key);
            if ($monthly > 0 || $price->isPerSeat()) {
                $recurring[$key] = $monthly;
            }
            if ($terms = $price->seatTerms()) {
                $seats[$key] = $terms;
            }
        }
        if ($recurring === []) {
            return null;
        }
        ksort($recurring);
        ksort($seats);

        $immediate = $effectiveAt === null ? self::for($company, $moduleKey) : null; // a future date : charged then, from these prices
        $subscription = \App\Core\Billing\Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
        $interval = $subscription?->interval ?? (PlatformBillingPolicy::instance()->default_billing_interval ?? 'monthly');
        $rate = TaxContextResolver::resolve($company)->taxRateBps;
        $mode = PlatformBillingPolicy::instance()->tax_mode ?? 'exclusive';
        $currency = CompanyWallet::where('company_id', $company->id)->value('currency') ?? $company->market?->currency ?? config('billing.default_currency', 'EUR');
        $terms = ['module_key' => $moduleKey, 'recurring' => $recurring, 'interval' => $interval,
            'immediate_total' => $immediate['total'] ?? null, 'currency' => $currency, 'tax_rate_bps' => $rate, 'tax_mode' => $mode,
            'effective_at' => $effectiveAt?->toDateString()] + ($seats ? ['seats' => $seats] : []); // unchanged shape without seats
        $terms['hash'] = hash('sha256', json_encode(($seats ? ['seats' => $seats] : []) + [
            'kind' => 'module_activation_terms', 'company' => $company->id, 'module' => $moduleKey, 'recurring' => $recurring,
            'interval' => $interval, 'rate' => $rate, 'mode' => $mode, 'currency' => $currency, 'effective_at' => $terms['effective_at'],
            'immediate' => $immediate === null ? null : array_map(fn ($l) => [$l['module_key'], $l['amount'], $l['period_start'], $l['period_end']], $immediate['lines']),
            'immediate_total' => $immediate['total'] ?? null,
        ]));

        return $terms;
    }

    /**
     * MF-3A — the consent check of a paid activation : null when the accepted hash matches the terms that apply now (or the
     * activation costs nothing), else the refusal to answer (409), carrying the terms that apply.
     *
     * @return array{message: string, code: string, terms: array}|null
     */
    public static function consentRefusal(Company $company, string $moduleKey, ?string $acceptedHash, ?\Carbon\CarbonInterface $effectiveAt = null): ?array
    {
        $terms = self::terms($company, $moduleKey, $effectiveAt);
        if ($terms === null || ($acceptedHash !== null && hash_equals($terms['hash'], $acceptedHash))) {
            return null;
        }
        $code = $acceptedHash === null ? 'quote_required' : 'quote_changed';

        return ['message' => __('modules.consent.'.$code), 'code' => $code, 'terms' => $terms];
    }
}
