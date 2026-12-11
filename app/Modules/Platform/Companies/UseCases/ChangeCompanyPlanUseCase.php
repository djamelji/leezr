<?php

namespace App\Modules\Platform\Companies\UseCases;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlanChangeIntent;
use App\Core\Billing\PlanChangeTimingResolver;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Validation\ValidationException;

/**
 * ADR-837 (Leezr 4.2 M1, UXP-01) — a Platform operator changes a company's plan from the company record, after a
 * preview. SAME engine and rules as the company self-service (PlanChangeTimingResolver + PlanChangeExecutor) :
 *  - the billing interval is KEPT unless the operator explicitly chooses another one (never silently monthly) ;
 *  - the timing is the policy timing — the one the preview displayed (no forced « immediate ») ;
 *  - trials, proration, modules and limits stay with the billing engine ;
 *  - requested / executed are written to the company audit log (billing timeline) AND the platform audit log.
 *
 * ADR-964.1 (E) — the operator states the NATURE of an intervention, with a mandatory reason (journalled with the actor
 * and the financial impact), for the supplement an immediate upgrade costs now :
 *  - commercial : the normal financial conditions, exactly as the self-service (deferral / wallet, else refused : the
 *    company pays it from its own Billing page) ;
 *  - gesture    : the supplement of THIS change is offered once (no proration invoice) ; the recurring price stays the
 *    new offer's normal price — never a permanent advantage ;
 *  - derogation : deferral authorised for this operation only : the proration invoice is issued as usual (due date,
 *    automatic charge attempt) even when the policy would not defer it.
 * Absolute blocks (billing identity, suspension, freeze, overdue) still apply to commercial and derogation.
 */
final class ChangeCompanyPlanUseCase
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** The interval the change keeps when the operator does not choose one : the current subscription's. */
    public static function currentInterval(Company $company): ?string
    {
        return self::subscription($company)?->interval ?? null;
    }

    public const NATURES = ['commercial', 'gesture', 'derogation'];

    public function execute(Company $company, string $toPlanKey, ?string $toInterval, ?string $idempotencyKey = null,
        string $nature = 'commercial', ?string $reason = null): PlanChangeIntent
    {
        return \App\Core\Billing\DeferredPaymentPolicy::spendLock($company,
            fn () => $this->executeLocked(Company::whereKey($company->id)->firstOrFail(), $toPlanKey, $toInterval, $idempotencyKey, $nature, $reason));
    }

    private function executeLocked(Company $company, string $toPlanKey, ?string $toInterval, ?string $idempotencyKey, string $nature, ?string $reason): PlanChangeIntent
    {
        $subscription = self::subscription($company);
        if (! $subscription) {
            throw ValidationException::withMessages(['plan_key' => ['No active subscription for this company.']]);
        }
        $toInterval ??= $subscription->interval ?? 'monthly';
        if ($subscription->plan_key === $toPlanKey && ($subscription->interval ?? 'monthly') === $toInterval) {
            throw ValidationException::withMessages(['plan_key' => ['Already on this plan and interval.']]);
        }

        $timing = PlanChangeTimingResolver::resolve($subscription, $toPlanKey, $toInterval, PlatformBillingPolicy::instance())['timing'];
        if ($nature === 'gesture' && $timing !== 'immediate') {
            // ADR-964.1 (D/E) — a scheduled change costs nothing now : there is no supplement to offer (the renewal bills
            // the new offer at its price) ; a payment exception for it is a derogation
            throw ValidationException::withMessages(['nature' => [__('billing.platform_plan_change.gesture_scheduled')]]);
        }
        [$accepted, $impact] = $this->financialTerms($company, $subscription, $toPlanKey, $toInterval, $timing, $nature);
        $context = [
            'from_plan' => $subscription->plan_key, 'to_plan' => $toPlanKey,
            'from_interval' => $subscription->interval ?? 'monthly', 'to_interval' => $toInterval,
            'timing' => $timing, 'source' => 'platform',
            'nature' => $nature, 'reason' => $reason, 'financial_impact' => $impact,
        ];
        $this->audit->logCompany($company->id, AuditAction::PLAN_CHANGE_REQUESTED, 'subscription', (string) $subscription->id, ['metadata' => $context]);
        $this->audit->logPlatform(AuditAction::PLAN_CHANGE_REQUESTED, 'company', (string) $company->id, [
            'metadata' => $context,
            'diffBefore' => ['plan_key' => $subscription->plan_key, 'interval' => $subscription->interval ?? 'monthly'],
            'diffAfter' => ['plan_key' => $toPlanKey, 'interval' => $toInterval],
        ]);

        $intent = PlanChangeExecutor::schedule(
            company: $company,
            toPlanKey: $toPlanKey,
            toInterval: $toInterval,
            timing: $timing,
            idempotencyKey: $idempotencyKey ?? "admin-plan-change-{$company->id}-{$toPlanKey}-{$toInterval}-".now()->timestamp,
            acceptedProration: $accepted,
            commercial: ['nature' => $nature, 'reason' => $reason],
        );

        if ($intent->isExecuted()) {
            $executed = $context + ['proration' => $intent->proration_snapshot];
            $this->audit->logCompany($company->id, AuditAction::PLAN_CHANGE_EXECUTED, 'plan_change_intent', (string) $intent->id, ['metadata' => $executed]);
            $this->audit->logPlatform(AuditAction::PLAN_CHANGE_EXECUTED, 'company', (string) $company->id, ['metadata' => $executed]);
        }

        return $intent;
    }

    /**
     * ADR-964.1 (E) — what the change costs NOW and who bears it. Returns [the proration to apply (null = computed by the
     * executor), the financial impact journalled]. Refuses (422) a commercial change the company could not pay.
     *
     * @return array{0: ?array, 1: array<string, mixed>}
     */
    private function financialTerms(Company $company, Subscription $subscription, string $toPlanKey, string $toInterval, string $timing, string $nature): array
    {
        $quote = $timing === 'immediate' ? \App\Core\Billing\SpendIntents\PlanChangeSpendQuote::for($company, $toPlanKey, $toInterval) : null;
        if ($quote === null) {
            return [null, ['supplement_ttc' => 0, 'currency' => null, 'borne_by' => 'none']]; // nothing to pay now
        }
        $impact = ['supplement_ttc' => $quote['total'], 'currency' => $quote['currency']];
        if ($nature === 'gesture') {
            $p = $quote['proration'];

            return [array_merge($p, ['credit' => 0, 'charge' => 0, 'net' => 0, 'offered' => ['credit' => $p['credit'], 'charge' => $p['charge'], 'net' => $p['net']]]),
                $impact + ['borne_by' => 'platform_offered']];
        }
        $decision = \App\Core\Billing\DeferredPaymentPolicy::evaluate($company, $quote['total']);
        if (in_array($decision['reason'], \App\Core\Billing\DeferredPaymentPolicy::HARD_BLOCKS, true)) {
            throw ValidationException::withMessages(['plan_key' => [__('billing.first_period_refused.'.$decision['reason'])]]);
        }
        if ($nature === 'commercial' && ! $decision['allowed']) {
            throw ValidationException::withMessages(['nature' => [__('billing.platform_plan_change.payment_required', [
                'amount' => number_format($quote['total'] / 100, 2, ',', ' ').' '.$quote['currency']])]]);
        }

        return [null, $impact + ['borne_by' => 'company', 'settlement' => $nature === 'derogation' && ! $decision['allowed'] ? 'derogation_deferred' : $decision['settlement']]];
    }

    private static function subscription(Company $company): ?Subscription
    {
        return Subscription::where('company_id', $company->id)->whereIn('status', ['active', 'trialing'])->latest()->first();
    }
}
