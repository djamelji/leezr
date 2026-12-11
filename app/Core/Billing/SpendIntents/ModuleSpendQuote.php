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
}
