<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use App\Core\Plans\Plan;
use Illuminate\Support\Facades\DB;

/**
 * Billing Lot 6a-bis (P1) — a PAID subscription period without a valid trial is a NEW SPEND, whatever the payment
 * engine. Before : the `internal` and `null` engines (PROD resolves `internal`) made a paid plan `active` at once with
 * no invoice, no payment and no deferral authorisation — a company whose subscription had expired or been cancelled
 * (one trial per company) got a paid period for free ; a Platform approval did the same.
 *
 * Now the first period is priced by PricingEngine::forCurrentPeriod (contracted price, add-ons, coupon, tax — the
 * renewal's computation), decided by DeferredPaymentPolicy (deferred if authorised, else the prepaid wallet), invoiced
 * like CheckoutSessionActivator (the wallet is applied at finalisation), all in ONE transaction under the company's
 * spend lock : refused → nothing is activated nor invoiced. Without a way to pay, the company gets a `pending_payment`
 * current subscription (restricted business access, billing reachable — the Stripe engine's state) and an explicit
 * reason ; it resumes the same checkout once the conditions are met. A Platform approval is NOT a payment : it runs the
 * same step. Idempotent : one first invoice per subscription period.
 */
final class FirstPeriodSettlement
{
    /** Is this plan, on this interval, a paid one ? */
    public static function isPaid(?Plan $plan, string $interval): bool
    {
        return PricingEngine::catalogPriceCents($plan, $interval) > 0;
    }

    /**
     * Checkout of a paid plan without trial by an engine that collects nothing itself (internal, null).
     */
    public static function checkout(Company $company, Plan $plan, string $interval, string $provider): CheckoutResult
    {
        return DeferredPaymentPolicy::spendLock($company, function () use ($company, $plan, $interval, $provider) {
            // re-checked UNDER the lock : two simultaneous checkouts both passed the caller's « no running subscription »
            // check — the second one finds the first one's subscription and changes nothing (no cancel, no second invoice).
            // Replacing a running subscription stays the engine's contract (ADR-962.89) ; the Company endpoint refuses it.
            if ($existing = Subscription::reusableForCheckout($company->id, $plan->key, $interval)) {
                return new CheckoutResult(mode: 'internal', message: 'Your subscription is already in place.', subscriptionId: $existing->id);
            }
            try {
                $subscription = DB::transaction(function () use ($company, $plan, $interval, $provider) {
                    $pending = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                        ->where('plan_key', $plan->key)->where('interval', $interval)->lockForUpdate()->first();
                    Subscription::supersedeCurrent($company->id, $pending?->id);
                    $period = ['current_period_start' => now(), 'current_period_end' => $interval === 'yearly' ? now()->addYear() : now()->addMonth()];
                    $subscription = $pending
                        ? tap($pending)->update(['status' => 'active'] + $period)
                        : Subscription::create(['company_id' => $company->id, 'plan_key' => $plan->key, 'interval' => $interval, 'status' => 'active',
                            'provider' => $provider, 'is_current' => 1] + $period);

                    self::settle(Company::whereKey($company->id)->firstOrFail(), $subscription->fresh());
                    $company->update(['plan_key' => $plan->key]);

                    return $subscription;
                });
            } catch (FirstPeriodRefused $refused) {
                $pending = DB::transaction(function () use ($company, $plan, $interval, $provider) {
                    $existing = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                        ->where('plan_key', $plan->key)->where('interval', $interval)->first();
                    if ($existing) {
                        return $existing;
                    }
                    Subscription::supersedeCurrent($company->id);

                    return Subscription::create(['company_id' => $company->id, 'plan_key' => $plan->key, 'interval' => $interval,
                        'status' => 'pending_payment', 'provider' => $provider, 'is_current' => 1]);
                });

                return new CheckoutResult(mode: 'internal', message: __('billing.first_period_refused.'.$refused->decision['reason']),
                    subscriptionId: $pending->id);
            }

            return new CheckoutResult(mode: 'internal', message: "Your plan has been upgraded to {$plan->name}.", subscriptionId: $subscription->id);
        });
    }

    /**
     * Price, decide and invoice the CURRENT period of $subscription (its period already set). Call inside the caller's
     * transaction, under the spend lock. Throws FirstPeriodRefused (the caller's transaction rolls back : nothing is
     * activated nor invoiced). Returns the invoice (null when the period costs nothing).
     */
    public static function settle(Company $company, Subscription $subscription): ?Invoice
    {
        $start = $subscription->current_period_start;
        $existing = Invoice::where('subscription_id', $subscription->id)->whereNull('parent_invoice_id')
            ->whereNotIn('status', ['void'])->whereDate('period_start', $start?->toDateString())->lockForUpdate()->first();
        if ($existing) {
            return $existing; // replay : never a second first invoice for the same period
        }

        $breakdown = PricingEngine::forCurrentPeriod($subscription, $company, $company->market?->locale ?? 'fr-FR');
        if ($breakdown->total <= 0) {
            return null;
        }

        $decision = DeferredPaymentPolicy::evaluate($company, $breakdown->total);
        if (! $decision['allowed']) {
            throw new FirstPeriodRefused($decision);
        }

        $invoice = InvoiceIssuer::createDraft($company, $subscription->id, $start->toDateString(), $subscription->current_period_end->toDateString());
        foreach ($breakdown->toInvoiceLines() as $line) {
            InvoiceIssuer::addLine($invoice, $line['type'], $line['description'], $line['unitAmount'], $line['quantity'],
                moduleKey: $line['moduleKey'] ?? null, metadata: $line['metadata'] ?? null);
        }

        $invoice = InvoiceIssuer::finalize($invoice, suppressExternalSideEffects: true);

        // Not deferred = settled NOW by the wallet : a concurrent finalisation (a renewal) may have consumed it between the
        // decision and this invoice's wallet lock — then nothing is activated (the caller's transaction rolls back the
        // invoice and its wallet debit) and the reason stays the deferral refusal (Billing Lot 6a, wallet concurrency)
        if (! $decision['deferred'] && (int) $invoice->amount_due > 0) {
            throw new FirstPeriodRefused(['allowed' => false, 'settlement' => null] + $decision);
        }

        // notification / SEPA scheduling only once the activation is committed
        \Illuminate\Support\Facades\DB::afterCommit(fn () => InvoiceIssuer::dispatchFinalizedEffects($invoice));

        return $invoice;
    }
}
