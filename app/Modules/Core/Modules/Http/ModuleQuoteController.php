<?php

namespace App\Modules\Core\Modules\Http;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\TaxResolver;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ModuleQuoteController
{
    /**
     * GET /api/modules/quote?keys[]=m1&keys[]=m2
     *
     * Returns a read-only pricing quote for the selected modules.
     * Requires auth + company context.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        $validated = $request->validate([
            'keys' => ['required', 'array', 'min:1'],
            'keys.*' => ['required', 'string'],
            'effective_at' => ['nullable', 'date'], // MF-3A : the terms of an activation on a chosen date
        ]);

        // COM-FIX-01 (CF2) — a module that cannot be sold gets no quote (no price, no consent hash) : refused as such
        // R2 : a quote includes the requirements — a non-sellable one (not already active) refuses the quote too
        foreach ($validated['keys'] as $key) {
            if (($sale = ModuleCommercialPolicy::saleRefusal($company, $key)) !== null) {
                $label = fn (string $k) => \App\Core\Modules\ModuleActivationEngine::label($k);
                $message = $sale['module'] === $key ? __('modules.activation.not_commercialisable', ['module' => $label($key)])
                    : __('modules.activation.dependency_not_commercialisable', ['module' => $label($key), 'required' => $label($sale['module'])]);

                return response()->json(['message' => $message, 'reason' => $sale['reason'], 'missing' => [$sale['module']]], 422);
            }
        }

        try {
            $quote = ModuleQuoteCalculator::quoteForCompany($company, $validated['keys']);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        // ADR-340: Enrich quote with tax info for UX coherence
        $policy = PlatformBillingPolicy::instance();
        $taxRateBps = TaxResolver::resolveRateBps($company);
        $subtotal = $quote->total;
        $taxAmount = TaxResolver::compute($subtotal, $taxRateBps);
        $totalTtc = $policy->tax_mode === 'inclusive' ? $subtotal : $subtotal + $taxAmount;

        // ADR-341: Check if modules are already invoiced or in grace period
        $alreadyInvoiced = false;
        $gracePeriod = false;
        foreach ($validated['keys'] as $key) {
            $addon = CompanyAddonSubscription::where('company_id', $company->id)
                ->where('module_key', $key)
                ->first();

            if ($addon && $addon->deactivated_at && $addon->deactivated_at->gt(now())) {
                $gracePeriod = true;
            }

            $invoiced = Invoice::whereHas('lines', fn ($q) => $q->where('module_key', $key))
                ->where('company_id', $company->id)
                ->where('period_start', '<=', now())
                ->where('period_end', '>=', now())
                ->whereNotIn('status', ['void'])
                ->exists();

            if ($invoiced) {
                $alreadyInvoiced = true;
            }
        }

        // ADR-952 : what is invoiced NOW — the add-on follows the subscription's due date, prorated by days unless
        // Platform « Prorata = aucun » (then the full amount, said as such) ; the renewal then bills the monthly price
        $sub = \App\Core\Billing\Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
        [, $chargedUntil, $chargedNowHt] = \App\Core\Billing\Listeners\AddonBillingListener::alignedPeriod($sub, $sub?->interval ?? ($policy->default_billing_interval ?? 'monthly'), $subtotal);
        $chargedNowTtc = $policy->tax_mode === 'inclusive' ? $chargedNowHt : $chargedNowHt + TaxResolver::compute($chargedNowHt, $taxRateBps);

        return response()->json(array_merge($quote->toArray(), [
            'charged_now_ttc' => $chargedNowTtc,
            'charged_until' => $chargedUntil,
            'prorated' => $chargedNowHt !== $subtotal,
            'subtotal' => $subtotal,
            'tax_rate_bps' => $taxRateBps,
            'tax_amount' => $taxAmount,
            'total_ttc' => $totalTtc,
            'tax_mode' => $policy->tax_mode ?? 'exclusive',
            // MF-3A — the consent the activation of the requested module (first key) will require : its terms and their hash
            // (null when it costs nothing) ; sent back with the activation, recomputed and compared under the spend lock
            'terms' => $terms = \App\Core\Billing\SpendIntents\ModuleSpendQuote::terms($company, $validated['keys'][0],
                isset($validated['effective_at']) ? \Carbon\CarbonImmutable::parse($validated['effective_at']) : null),
            'quote_hash' => $terms['hash'] ?? null,
            'already_invoiced' => $alreadyInvoiced,
            'grace_period' => $gracePeriod,
            // ADR-951 / 952 : what blocks a PAID activation, said in the purchase dialog (the enable call refuses the same)
            // Billing Lot 6a : decided on what the activation WILL invoice (paid requires, prorata, interval, tax mode)
            ...(function () use ($company, $validated) {
                $exposure = \App\Core\Billing\DeferredPaymentPolicy::moduleActivationExposure($company, $validated['keys']);
                if ($exposure <= 0) {
                    return ['billing_identity_missing' => [], 'payment_blocked' => false, 'payment' => null];
                }
                $refusal = \App\Core\Billing\PaidActivationGate::refusal($company, $exposure);
                $d = \App\Core\Billing\DeferredPaymentPolicy::evaluate($company, $exposure);

                // Billing Lot 6b : not deferrable and not covered by the wallet → the immediate settlement, on THIS quote
                $spend = count($validated['keys']) === 1 ? \App\Core\Billing\SpendIntents\ModuleSpendQuote::for($company, $validated['keys'][0]) : null;
                $immediate = ! $d['allowed'] && $spend !== null && ! in_array($d['reason'], \App\Core\Billing\DeferredPaymentPolicy::HARD_BLOCKS, true)
                    && \App\Core\Billing\SpendIntents\SpendIntentService::immediateSettlementAvailable();

                return ['billing_identity_missing' => $refusal['missing'] ?? [], 'payment_blocked' => $refusal !== null && $refusal['code'] !== 'billing_identity_required' && ! $immediate,
                    'payment' => ['amount_ttc' => $exposure, 'allowed' => $d['allowed'], 'settlement' => $d['settlement'], 'reason' => $d['reason'],
                        'due_at' => $d['deferred'] ? now()->addDays($d['due_days'])->toDateString() : null,
                        'immediate_available' => $immediate, 'quote_hash' => $immediate ? $spend['hash'] : null,
                        'immediate_amount_ttc' => $immediate ? $spend['total'] : null, 'immediate_modules' => $immediate ? $spend['modules'] : null,
                        // ADR-964.2 — shown before acceptance : the wallet part and the card part of the immediate settlement
                        'immediate_wallet_amount' => $immediate ? $spend['wallet_amount'] : null, 'immediate_card_amount' => $immediate ? $spend['card_amount'] : null]];
            })(),
        ]));
    }
}
