<?php

namespace App\Core\Billing;

use App\Core\Billing\DTOs\CouponInfo;
use App\Core\Billing\DTOs\PriceBreakdown;
use App\Core\Billing\DTOs\PriceLine;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Models\Company;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\Plan;
use App\Modules\Core\Billing\Services\CouponService;
use App\Modules\Core\Billing\Services\TaxContextResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * ADR-962.94 — THE rules of the next renewal, in one place, read by the renewal itself (BillingRenewCommand) and by every
 * « next due » display (NextDueReadService → Company and Platform). Pure : it never writes, applies a migration,
 * consumes a coupon, reserves wallet, creates an invoice or sends anything. The renewal re-decides under lock with the
 * same functions and does the writes.
 *
 * Rules (as the renewal applies them) :
 *  - a deferred plan change due at the renewal is applied first : new offer, its published price, its interval — a tariff
 *    migration of the previous offer is moot ;
 *  - otherwise a scheduled tariff migration whose date has come applies ; an INCREASE not yet notified is held ;
 *  - a price that is not proven defers the renewal (tariff review) unless the subscription's own history proves it ;
 *  - next period from the current end (ADR-632 bounds), monthly anchor day → transition period prorated on 30 days ;
 *  - a renewal whose first due period is already over is deferred (no retroactive cascade) ; a free offer bills nothing ;
 *  - active add-ons at their period price, the coupon while usable, tax as the invoice computes it, wallet first.
 */
final class RenewalQuote
{
    /**
     * Tariff migration decision at the renewal date.
     *
     * @return array{action: 'none'|'apply'|'hold', new_price_cents: ?int, effective_at: ?string}
     */
    public static function migration(Subscription $sub, CarbonInterface $at): array
    {
        $m = $sub->metadata['scheduled_price_migration'] ?? null;
        if (! $m || ! isset($m['new_price_cents'], $m['effective_at'])) {
            return ['action' => 'none', 'new_price_cents' => null, 'effective_at' => null];
        }
        $out = ['new_price_cents' => (int) $m['new_price_cents'], 'effective_at' => (string) $m['effective_at']];
        if (Carbon::parse($m['effective_at'])->gt($at)) {
            return ['action' => 'none'] + $out;
        }
        $increase = (int) $m['new_price_cents'] > (int) ($m['from_cents'] ?? $sub->plan_price_cents);

        return ['action' => $increase && empty($m['notified_at']) ? 'hold' : 'apply'] + $out; // ADR-962.88
    }

    /**
     * The period the renewal bills and its price (a monthly anchor day makes a transition period, prorated).
     *
     * @return array{start: Carbon, end: Carbon, price_cents: int}
     */
    public static function nextPeriod(Subscription $sub, int $priceCents, ?string $interval = null): array
    {
        $interval ??= $sub->interval ?? 'monthly';
        $standardPeriodDays = $interval === 'yearly' ? 365 : 30;

        // Billing audit lot 3 — ADR-632 convention : a legacy inclusive end (23:59:59) ends at the NEXT midnight.
        $bounds = PeriodBounds::fromLegacy($sub->current_period_start ?? $sub->current_period_end, $sub->current_period_end);
        $start = $bounds->resolved && $bounds->endExclusive
            ? $sub->current_period_end->copy()->setTimestamp($bounds->endExclusive->getTimestamp())
            : $sub->current_period_end->copy();
        $anchorDay = $sub->billing_anchor_day;

        if ($anchorDay && $interval === 'monthly') {
            $candidate = $start->copy();
            if ($anchorDay > $candidate->day) {
                $candidate = $candidate->copy()->day(min($anchorDay, $candidate->daysInMonth));
            } else {
                $candidate = $candidate->copy()->addMonthNoOverflow();
                $candidate = $candidate->day(min($anchorDay, $candidate->daysInMonth));
            }
            $end = $candidate;
            $periodDays = $start->diffInDays($end);
            if ($periodDays !== $standardPeriodDays && $priceCents > 0) {
                $priceCents = (int) floor($priceCents * $periodDays / $standardPeriodDays);
            }
        } else {
            $end = $interval === 'yearly' ? $start->copy()->addYear() : $start->copy()->addMonth();
        }

        return ['start' => Carbon::instance($start), 'end' => Carbon::instance($end), 'price_cents' => $priceCents];
    }

    /** The deferred plan change that will be applied at this subscription's next renewal, if any. */
    public static function dueChange(Subscription $sub): ?PlanChangeIntent
    {
        if ($sub->current_period_end === null) {
            return null;
        }

        return PlanChangeIntent::where('company_id', $sub->company_id)->scheduled()->where('timing', '!=', 'immediate')
            ->where('effective_at', '<=', Carbon::parse($sub->current_period_end)->max(now()))->latest('id')->first();
    }

    /**
     * What the next renewal of this subscription would bill, computed now. Never writes.
     *
     * @return array<string, mixed>
     */
    public static function for(Subscription $sub, ?Company $company = null): array
    {
        $company ??= Company::findOrFail($sub->company_id);
        $base = [
            'subscription_id' => $sub->id, 'due_date' => optional($sub->current_period_end)->toIso8601String(),
            'renewal_overdue' => $sub->current_period_end !== null && $sub->current_period_end->isPast(),
            'plan_change' => null, 'price_migration' => null, 'deferred_reason' => null, 'bills' => false,
        ];

        if (! in_array($sub->status, ['active', 'trialing'], true) || ! $sub->is_current || $sub->current_period_end === null) {
            return $base + ['kind' => 'none'];
        }
        if ($sub->cancel_at_period_end) {
            return $base + ['kind' => 'ends'];
        }

        $planKey = $sub->plan_key;
        $interval = $sub->interval ?? 'monthly';
        $change = self::dueChange($sub);
        $at = Carbon::parse($sub->current_period_end)->max(now());

        if ($change) {
            // the change is applied first : new offer at its published price (PlanChangeExecutor snapshot rule)
            $planKey = $change->to_plan_key;
            $interval = $change->interval_to ?? $interval;
            $price = PricingEngine::catalogPriceCents(Plan::where('key', $planKey)->first(), $interval) ?? 0;
            $base['plan_change'] = ['intent_id' => $change->id, 'from_plan' => $change->from_plan_key, 'to_plan' => $planKey,
                'interval' => $interval, 'effective_at' => optional($change->effective_at)->toIso8601String()];
        } else {
            $decision = self::migration($sub, $at);
            $price = $decision['action'] === 'apply' ? $decision['new_price_cents'] : (int) $sub->plan_price_cents;
            if ($decision['action'] !== 'none') {
                $base['price_migration'] = $decision;
            }
            $proven = $sub->hasReliableContractedPrice() || ($decision['action'] === 'apply')
                || ContractedPriceEvidence::evaluate($sub)['proven'];
            if (! $proven) {
                $deferred = 'pricing_review';
                $price = $sub->contractedPlanPriceCents() ?? 0; // shown as the amount under review, never billed as is
            }
        }

        $period = self::nextPeriod($sub, (int) $price, $interval);
        $base += ['plan_key' => $planKey, 'interval' => $interval,
            'period_start' => $period['start']->toIso8601String(), 'period_end' => $period['end']->toIso8601String()];

        if ($period['price_cents'] <= 0 && ! isset($deferred)) {
            return $base + ['kind' => 'free'];
        }
        // the renewal will NOT bill as is (tariff review, prolonged delay, renewal review) : the amount is still computed,
        // flagged bills = false with the reason — never presented as a planned charge
        $deferred ??= match (true) {
            $period['end']->isPast() => 'prolonged_delay',
            (bool) data_get($sub->metadata, 'renewal_review_required', false) => 'renewal_review_required',
            default => null,
        };

        $breakdown = self::breakdown($sub, $company, $planKey, $interval, $period['price_cents']);
        $walletBalance = WalletLedger::balance($company);
        $wallet = WalletLedger::applicableCredit($company, $breakdown->total); // the rule finalize() debits with

        return array_merge($base, [
            'kind' => $deferred ? 'deferred' : ($sub->status === 'trialing' ? 'trial_conversion' : 'renewal'),
            'bills' => $deferred === null,
            'deferred_reason' => $deferred,
            'breakdown' => $breakdown,
            'wallet_balance' => $walletBalance,
            'estimated_wallet_credit' => $wallet,
            'estimated_amount_due' => $breakdown->total - $wallet,
        ]);
    }

    /**
     * The recurring lines of the renewal invoice — plan (renewal wording) and every active add-on at its PERIOD price. The
     * renewal WRITES exactly these lines (BillingRenewCommand) ; the projection prices them. Single composition.
     *
     * @return list<PriceLine>
     */
    public static function lines(Company $company, string $planKey, string $interval, int $planCents): array
    {
        $desc = InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR');
        $plan = Plan::where('key', $planKey)->first();
        $lines = [new PriceLine(type: 'plan', description: $desc->planRenewal($plan->name ?? $planKey), unitAmount: $planCents)];

        $addons = CompanyAddonSubscription::where('company_id', $company->id)->active()->get();
        $names = $addons->isEmpty() ? collect() : PlatformModule::whereIn('key', $addons->pluck('module_key'))->pluck('name', 'key');
        foreach ($addons as $addon) {
            $description = $desc->addon($names[$addon->module_key] ?? $addon->module_key);
            // BILL-SEAT-01 (Q8) — a per-seat contract is recounted on the renewal date : seats above the included units ×
            // the contractual unit price of the period (no line when none is above) ; a historical row bills as before
            if ($addon->isSeatContract()) {
                if ($line = SeatBilling::renewalLine($addon, $company, $interval, $description)) {
                    $lines[] = $line;
                }

                continue;
            }
            $lines[] = new PriceLine(type: 'addon', description: $description,
                unitAmount: AddonBillingListener::periodPrice((int) $addon->amount_cents, $interval), moduleKey: $addon->module_key);
        }

        return $lines;
    }

    /**
     * Lines + coupon + tax, as the renewal invoice will total them : the coupon discount comes from the primitive
     * InvoiceIssuer::applyCoupon uses (CouponService::calculateDiscount on the positive lines), the tax from TaxResolver
     * through PriceBreakdown, as InvoiceIssuer::finalize computes it.
     */
    private static function breakdown(Subscription $sub, Company $company, string $planKey, string $interval, int $planCents): PriceBreakdown
    {
        $desc = InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR');
        $lines = self::lines($company, $planKey, $interval, $planCents);

        $couponInfo = null;
        $coupon = $sub->coupon_id ? ($sub->relationLoaded('coupon') ? $sub->coupon : BillingCoupon::find($sub->coupon_id)) : null;
        if ($coupon && $coupon->isUsable()) {
            $positive = CouponScope::eligibleSubtotal($coupon, $lines); // BILL-SEAT-01 (Q13)
            $discount = app(CouponService::class)->calculateDiscount($coupon, $positive);
            if ($discount > 0) {
                $lines[] = new PriceLine(type: 'discount', description: $desc->coupon($coupon->code), unitAmount: -$discount,
                    metadata: ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
                $couponInfo = new CouponInfo(id: $coupon->id, code: $coupon->code, type: $coupon->type, value: $coupon->value,
                    discount: $discount, monthsRemaining: $sub->coupon_months_remaining);
            }
        }

        $tax = TaxContextResolver::resolve($company);

        return new PriceBreakdown(lines: $lines, taxRateBps: $tax->taxRateBps, taxExemptionReason: $tax->exemptionReason,
            currency: self::currency($company), coupon: $couponInfo);
    }

    /** The invoice currency (the wallet's — InvoiceIssuer::createDraft), read WITHOUT creating the wallet. */
    private static function currency(Company $company): string
    {
        return CompanyWallet::where('company_id', $company->id)->value('currency')
            ?? $company->market?->currency ?? config('billing.default_currency', 'EUR');
    }
}
