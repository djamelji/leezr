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
            // Lot 6b step 2 — a DIFFERENT pending subscription about to be replaced : no card payment may be moving on it
            $replaced = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                ->where(fn ($q) => $q->where('plan_key', '!=', $plan->key)->orWhere('interval', '!=', $interval))->value('id');
            if ($replaced) {
                SpendIntents\SpendIntentService::releaseSubscriptionSpends($company, (int) $replaced);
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
     * The price of $subscription's CURRENT period (its period set) — THE computation of a first period, shared by this
     * settlement (internal / null engines) and the immediate card settlement (Lot 6b, kind subscription_period) :
     * PricingEngine::forCurrentPeriod (contracted plan price, active add-ons, coupon, tax — the renewal's computation),
     * minus what is ALREADY invoiced : an add-on is billed only for the days of the period that no invoice covers yet
     * (the UNION of its invoiced intervals — a gap between two invoiced periods stays billable), dropped if every day is
     * covered — never billed twice. An invoice void or fully credited (issued credit notes ≥ its amount) covers nothing ;
     * a partial credit note cannot be attributed to a line and leaves the coverage (never billed twice in doubt).
     * The coupon is computed again on the adjusted lines.
     */
    public static function breakdown(Company $company, Subscription $subscription): DTOs\PriceBreakdown
    {
        $base = PricingEngine::forCurrentPeriod($subscription, $company, $company->market?->locale ?? 'fr-FR');
        $start = \Carbon\CarbonImmutable::instance($subscription->current_period_start)->startOfDay();
        $end = \Carbon\CarbonImmutable::instance($subscription->current_period_end)->startOfDay();
        $days = max(1, $start->diffInDays($end));

        $lines = [];
        foreach ($base->lines as $line) {
            if ($line->type === 'discount') {
                continue; // computed again below on the adjusted lines
            }
            if ($line->type === 'addon' && $line->moduleKey) {
                $covered = self::coveredDays($company, $line->moduleKey, $start, $end);
                if ($covered >= $days) {
                    continue; // every day of the period is already invoiced
                }
                if ($covered > 0) {
                    $line = new DTOs\PriceLine(type: 'addon', description: $line->description,
                        unitAmount: (int) round($line->unitAmount * ($days - $covered) / $days), quantity: $line->quantity,
                        moduleKey: $line->moduleKey, metadata: array_merge($line->metadata ?? [], ['already_invoiced_days' => $covered, 'period_days' => $days]));
                }
            }
            $lines[] = $line;
        }

        if ($base->coupon && ($coupon = BillingCoupon::find($base->coupon->id))) {
            $positive = array_sum(array_map(fn (DTOs\PriceLine $l) => max(0, $l->amount), $lines));
            $discount = app(\App\Modules\Core\Billing\Services\CouponService::class)->calculateDiscount($coupon, $positive);
            if ($discount > 0) {
                $old = $base->discountLine();
                $lines[] = new DTOs\PriceLine(type: 'discount', description: $old?->description ?? $coupon->code, unitAmount: -$discount,
                    metadata: $old?->metadata ?? ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
            }
        }

        return new DTOs\PriceBreakdown(lines: $lines, taxRateBps: $base->taxRateBps, taxExemptionReason: $base->taxExemptionReason,
            currency: $base->currency, coupon: $base->coupon);
    }

    /** The invoice lines of a first period (the breakdown's), with the subscription period on the add-on lines. */
    /**
     * ADR-964.1 — registration convergence : the first-period invoice of a `pending_payment` subscription paid with a
     * method registered at signup (SEPA mandate ; card fallback), priced like everywhere (breakdown : contracted price,
     * chosen modules, coupon, tax). One invoice per pending subscription (an open or overdue one is reused : a retry never
     * duplicates it). Never activates : activateOnPayment does, once the payment is proven.
     */
    public static function pendingInvoice(Company $company, Subscription $subscription): ?Invoice
    {
        return DeferredPaymentPolicy::spendLock($company, fn () => DB::transaction(function () use ($company, $subscription) {
            $sub = Subscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            if ($sub->status !== 'pending_payment') {
                return null;
            }
            $existing = Invoice::where('subscription_id', $sub->id)->whereNull('parent_invoice_id')
                ->whereIn('status', ['open', 'overdue'])->whereNotNull('finalized_at')->latest('id')->first();
            if ($existing) {
                return $existing;
            }
            $start = \Carbon\CarbonImmutable::now();
            $priced = clone $sub; // never saved : the period starts when the payment is proven (activateOnPayment)
            $priced->current_period_start = $start;
            $priced->current_period_end = $sub->interval === 'yearly' ? $start->addYear() : $start->addMonth();
            $breakdown = self::breakdown($company, $priced);
            if ($breakdown->total <= 0) {
                return null;
            }
            // the absolute blocks apply to a signup too (e.g. no billing identity : no invoice can be issued)
            $decision = DeferredPaymentPolicy::evaluate($company, $breakdown->total);
            if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
                throw new FirstPeriodRefused($decision);
            }
            $invoice = InvoiceIssuer::createDraft($company, $sub->id, $start->toDateString(), $priced->current_period_end->toDateString());
            self::addLines($invoice, $breakdown, $priced);

            // the coupon is consumed when this invoice is PAID (activateOnPayment) : an abandoned or refused signup payment
            // never uses it up
            return InvoiceIssuer::finalize($invoice, suppressExternalSideEffects: true);
        }));
    }

    /**
     * ADR-964.1 — the first-period invoice of a `pending_payment` subscription is paid (synchronous charge, SEPA webhook) :
     * the subscription becomes active on the invoiced period. Idempotent ; any other invoice changes nothing.
     */
    public static function activateOnPayment(Invoice $invoice): void
    {
        if ($invoice->status !== 'paid' || ! $invoice->subscription_id || $invoice->parent_invoice_id) {
            return;
        }
        DB::transaction(function () use ($invoice) {
            $sub = Subscription::whereKey($invoice->subscription_id)->lockForUpdate()->first();
            if (! $sub || $sub->status !== 'pending_payment') {
                return;
            }
            $start = $invoice->period_start ? \Carbon\Carbon::parse($invoice->period_start) : now();
            $sub->update(['status' => 'active', 'current_period_start' => $start,
                'current_period_end' => $sub->interval === 'yearly' ? $start->copy()->addYear() : $start->copy()->addMonth()]);
            self::consumeCoupon($invoice, $sub);
        });
    }

    /**
     * ADR-964.1 — the coupon discounted on a FIRST-PERIOD invoice (canonical breakdown : a `discount` line carrying its
     * coupon_id) is consumed like a renewal's (BillingRenewCommand) : one usage recorded for this invoice, one month of
     * its duration counted. Before, the first period was discounted without either : a 3-month coupon gave 4 months and
     * its usage limits never applied at signup. Idempotent per invoice (a usage already recorded for it changes nothing).
     */
    public static function consumeCoupon(Invoice $invoice, Subscription $subscription): void
    {
        $line = $invoice->lines()->where('type', 'discount')->get()->first(fn ($l) => isset($l->metadata['coupon_id']));
        if (! $line || \App\Core\Billing\BillingCouponUsage::where('invoice_id', $invoice->id)->exists()) {
            return;
        }
        $coupon = BillingCoupon::find($line->metadata['coupon_id']);
        if (! $coupon) {
            return;
        }
        app(\App\Modules\Core\Billing\Services\CouponService::class)->recordUsage($coupon, $invoice, $invoice->company, abs((int) $line->amount));
        $sub = Subscription::whereKey($subscription->id)->first();
        if ($sub && (int) $sub->coupon_id === (int) $coupon->id && $sub->coupon_months_remaining !== null) {
            $remaining = $sub->coupon_months_remaining - 1;
            $sub->update(['coupon_months_remaining' => $remaining, 'coupon_id' => $remaining <= 0 ? null : $sub->coupon_id]);
        }
    }

    public static function addLines(Invoice $invoice, DTOs\PriceBreakdown $breakdown, Subscription $subscription): void
    {
        foreach ($breakdown->toInvoiceLines() as $line) {
            InvoiceIssuer::addLine($invoice, $line['type'], $line['description'], $line['unitAmount'], $line['quantity'],
                moduleKey: $line['moduleKey'] ?? null,
                periodStart: $line['moduleKey'] ? $subscription->current_period_start->toDateString() : null,
                periodEnd: $line['moduleKey'] ? $subscription->current_period_end->toDateString() : null,
                metadata: $line['metadata'] ?? null);
        }
    }

    /** Days of [$from, $to) already covered by the non-void, not fully credited invoices of $moduleKey (interval union). */
    private static function coveredDays(Company $company, string $moduleKey, \Carbon\CarbonImmutable $from, \Carbon\CarbonImmutable $to): int
    {
        $credited = DB::table('credit_notes')->whereIn('status', ['issued', 'applied'])->whereNotNull('invoice_id')
            ->groupBy('invoice_id')->select('invoice_id', DB::raw('SUM(amount) as credited'));
        $rows = InvoiceLine::query()->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->leftJoinSub($credited, 'cn', 'cn.invoice_id', '=', 'invoices.id')
            ->where('invoices.company_id', $company->id)->where('invoice_lines.module_key', $moduleKey)
            ->whereNotNull('invoices.finalized_at')->whereNotIn('invoices.status', ['void', 'voided'])
            ->where(fn ($q) => $q->whereNull('cn.credited')->orWhereColumn('cn.credited', '<', 'invoices.amount'))
            ->get([DB::raw('COALESCE(invoice_lines.period_start, invoices.period_start) as s'), DB::raw('COALESCE(invoice_lines.period_end, invoices.period_end) as e')]);

        $intervals = $rows->filter(fn ($r) => $r->s && $r->e)
            ->map(fn ($r) => [max($from, \Carbon\CarbonImmutable::parse($r->s)->startOfDay()), min($to, \Carbon\CarbonImmutable::parse($r->e)->startOfDay())])
            ->filter(fn ($i) => $i[0]->lt($i[1]))->sortBy(fn ($i) => $i[0]->getTimestamp())->values();

        $days = 0;
        $cursor = null;
        foreach ($intervals as [$s, $e]) {
            $s = $cursor && $cursor->gt($s) ? $cursor : $s;
            if ($e->gt($s)) {
                $days += $s->diffInDays($e);
                $cursor = $e;
            }
        }

        return (int) $days;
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

        $breakdown = self::breakdown($company, $subscription);
        if ($breakdown->total <= 0) {
            return null;
        }

        $decision = DeferredPaymentPolicy::evaluate($company, $breakdown->total);
        if (! $decision['allowed']) {
            throw new FirstPeriodRefused($decision);
        }

        $invoice = InvoiceIssuer::createDraft($company, $subscription->id, $start->toDateString(), $subscription->current_period_end->toDateString());
        self::addLines($invoice, $breakdown, $subscription);

        $invoice = InvoiceIssuer::finalize($invoice, suppressExternalSideEffects: true);
        self::consumeCoupon($invoice, $subscription);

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
