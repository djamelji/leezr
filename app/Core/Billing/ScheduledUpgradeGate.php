<?php

namespace App\Core\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\SpendIntents\BillingSpendIntent;
use App\Core\Models\Company;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Plans\Plan;
use App\Notifications\Billing\PlanChangePaymentRequired;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * ADR-964.1 (D) — a SCHEDULED upgrade (end of period / end of trial) is a new spend : the deferred-payment policy is
 * applied, at the renewal, to the SUPPLEMENT it generates (new period price − contracted price of the current offer),
 * never to the whole subscription. Called by the renewal BEFORE PlanChangeExecutor::executeDueFor :
 *  - deferrable (or the wallet covers it), or a Platform derogation → the upgrade applies, renewal at the new price ;
 *  - otherwise → the upgrade is NOT applied : the current offer renews at its contractual price, the change waits for
 *    its payment (`awaiting_payment`) and the company is notified. It pays the supplement from Billing (spend intent
 *    plan_change, timing forced immediate, prorata of the EFFECTIVE period, amount accepted) or cancels it.
 *  - an unpaid change expires at the following renewal (never while a payment of it is in flight or uncertain).
 */
final class ScheduledUpgradeGate
{
    public const AWAITING = 'awaiting_payment';

    public static function beforeRenewal(Company $company, Subscription $subscription): void
    {
        DeferredPaymentPolicy::spendLock($company, function () use ($company, $subscription) {
            self::expireAwaiting($company);

            $intent = PlanChangeIntent::where('company_id', $company->id)->due()->where('timing', '!=', 'immediate')->latest('id')->first();
            if (! $intent || $intent->commercial_nature === 'derogation') {
                return; // nothing due, or Platform authorised the deferral of this operation
            }
            $supplementHt = self::supplement($subscription, $intent);
            if ($supplementHt <= 0) {
                return; // a downgrade or a change that costs nothing more : not a spend
            }
            $fresh = Company::whereKey($company->id)->firstOrFail();
            $ttc = DeferredPaymentPolicy::ttc($fresh, $supplementHt);
            $decision = DeferredPaymentPolicy::evaluate($fresh, $ttc);
            if ($decision['allowed']) {
                return;
            }

            $expiresAt = self::nextRenewalAfter($subscription);
            $intent->update(['status' => self::AWAITING, 'proration_snapshot' => ['awaiting_payment' => [
                'supplement_ht' => $supplementHt, 'supplement_ttc' => $ttc, 'currency' => $decision['outstanding']['currency'] ?? null,
                'reason' => $decision['reason'], 'held_at' => now()->toIso8601String(), 'expires_at' => $expiresAt?->toIso8601String(),
            ]]]);
            app(AuditLogger::class)->logCompany($company->id, 'subscription.plan_change_awaiting_payment', 'plan_change_intent', (string) $intent->id, [
                'actorType' => 'system', 'severity' => 'warning',
                'metadata' => ['from_plan' => $intent->from_plan_key, 'to_plan' => $intent->to_plan_key, 'supplement_ttc' => $ttc, 'reason' => $decision['reason']],
            ]);
            self::notify($company, $intent, 'held', $ttc, $expiresAt);
        });
    }

    /** New period price of the target − contracted price of the current offer (cents HT, the interval of the target). */
    public static function supplement(Subscription $subscription, PlanChangeIntent $intent): int
    {
        $plan = Plan::where('key', $intent->to_plan_key)->first();
        if (! $plan) {
            return 0;
        }
        $new = (int) ($intent->interval_to === 'yearly' ? ($plan->price_yearly ?? 0) : ($plan->price_monthly ?? 0));
        $current = (int) ($subscription->contractedPlanPriceCents() ?? 0);
        if (($subscription->interval ?? 'monthly') !== $intent->interval_to) {
            // an interval change compares like with like : the current offer for the target interval
            $currentPlan = Plan::where('key', $subscription->plan_key)->first();
            $current = (int) ($intent->interval_to === 'yearly' ? ($currentPlan?->price_yearly ?? 0) : ($currentPlan?->price_monthly ?? 0));
        }

        return max(0, $new - $current);
    }

    /** The awaiting change of the company, if any (the one it may pay or cancel). */
    public static function awaiting(Company $company): ?PlanChangeIntent
    {
        return PlanChangeIntent::where('company_id', $company->id)->where('status', self::AWAITING)->latest('id')->first();
    }

    /** Settled by its spend intent : the change was applied (immediately) — call under the spend lock. */
    public static function settled(Company $company, string $toPlanKey, string $toInterval): void
    {
        PlanChangeIntent::where('company_id', $company->id)->where('status', self::AWAITING)
            ->where('to_plan_key', $toPlanKey)->where('interval_to', $toInterval)->update(['status' => 'settled']);
    }

    /**
     * Expire the unpaid awaiting changes whose deadline (the following renewal) is reached — never while a payment of a
     * plan change is in flight or paid but not yet fulfilled : the reconciliation settles it first.
     */
    private static function expireAwaiting(Company $company): void
    {
        $inFlight = BillingSpendIntent::where('company_id', $company->id)->where('kind', 'plan_change')
            ->whereIn('status', array_merge(BillingSpendIntent::OPEN, ['paid']))->exists();
        foreach (PlanChangeIntent::where('company_id', $company->id)->where('status', self::AWAITING)->get() as $intent) {
            $until = $intent->proration_snapshot['awaiting_payment']['expires_at'] ?? null;
            if ($until === null || CarbonImmutable::parse($until)->isFuture()) {
                continue;
            }
            if ($inFlight) {
                Log::channel('billing')->info('[scheduled-upgrade] expiry postponed : a plan change payment is in flight', ['intent_id' => $intent->id]);

                continue;
            }
            $intent->update(['status' => 'expired']);
            app(AuditLogger::class)->logCompany($company->id, 'subscription.plan_change_expired', 'plan_change_intent', (string) $intent->id, [
                'actorType' => 'system', 'metadata' => ['from_plan' => $intent->from_plan_key, 'to_plan' => $intent->to_plan_key],
            ]);
            self::notify($company, $intent, 'expired', null, null);
        }
    }

    /** The renewal that FOLLOWS the one being processed : the period being renewed into ends then. */
    private static function nextRenewalAfter(Subscription $subscription): ?CarbonImmutable
    {
        $end = $subscription->current_period_end ? CarbonImmutable::instance($subscription->current_period_end) : null;

        return $end ? (($subscription->interval ?? 'monthly') === 'yearly' ? $end->addYear() : $end->addMonth()) : null;
    }

    private static function notify(Company $company, PlanChangeIntent $intent, string $mode, ?int $ttc, ?CarbonImmutable $until): void
    {
        try {
            $owner = $company->owner();
            if (! $owner) {
                return;
            }
            $plan = Plan::where('key', $intent->to_plan_key)->value('name') ?? $intent->to_plan_key;
            $amount = $ttc !== null ? number_format($ttc / 100, 2, ',', ' ').' '.(WalletLedger::ensureWallet($company)->currency) : null;
            $date = $until?->locale('fr')->isoFormat('D MMMM YYYY');
            NotificationDispatcher::send(
                topicKey: 'billing.plan_change_payment_required',
                recipients: [$owner],
                payload: ['plan_name' => $plan, 'amount' => $amount, 'date' => $date, 'mode' => $mode],
                company: $company,
                mailNotification: new PlanChangePaymentRequired($mode, $plan, $amount, $date),
            );
        } catch (\Throwable $e) {
            Log::channel('billing')->warning('[scheduled-upgrade] notification failed', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
        }
    }
}
