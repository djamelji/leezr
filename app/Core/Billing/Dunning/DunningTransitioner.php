<?php

namespace App\Core\Billing\Dunning;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\PlanChangeIntent;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * State transition logic for the dunning engine.
 *
 * Handles marking invoices as overdue, applying failure actions
 * (suspend/cancel), and bounded reactivation after payment.
 */
class DunningTransitioner
{
    /**
     * Mark an open invoice as overdue and schedule first retry.
     * Also transitions the subscription to past_due.
     */
    public static function markOverdue(Invoice $invoice, PlatformBillingPolicy $policy): void
    {
        DB::transaction(function () use ($invoice, $policy) {
            $invoice = Invoice::where('id', $invoice->id)->lockForUpdate()->first();

            // Guard: only open invoices
            if ($invoice->status !== 'open') {
                return;
            }

            $retryIntervals = $policy->retry_intervals_days ?? [1, 3, 7];
            $nextRetryDays = $retryIntervals[0] ?? 1;

            $invoice->update([
                'status' => 'overdue',
                'next_retry_at' => now()->addDays($nextRetryDays),
            ]);

            // Transition subscription to past_due. Covers both an active renewal
            // that failed AND a PAID trial whose conversion invoice went unpaid:
            // once there is a collectible overdue invoice, the trial is no longer
            // "free" — it enters dunning like any delinquent subscription. A FREE
            // trial has no invoice, so it is never touched here (expire-trials ends it).
            if ($invoice->subscription_id) {
                // ADR-969.2 — through the model (not a mass update) : the lifecycle journal and the invariant guard see it
                Subscription::where('id', $invoice->subscription_id)
                    ->whereIn('status', ['active', 'trialing'])
                    ->first()?->update(['status' => 'past_due']);
            }

            // ADR-964.1 — the FIRST refusal is told to the owner (before, only the dunning retries were : the company learnt
            // a day later, at the first retry, that its renewal or trial conversion had failed). Once per transition
            // (open → overdue, guarded above), after commit ; the retries keep their own notice (DunningEngine).
            DB::afterCommit(fn () => DunningNotifier::notifyPaymentFailed($invoice->fresh()));
        });
    }

    /**
     * Apply the failure action to a company when max retries are exhausted.
     *
     * suspend: subscription → suspended, company → suspended
     * cancel: subscription → cancelled, scheduled intents → cancelled,
     *         company.plan_key → starter, company → suspended
     *
     * Idempotent: if company is already suspended, no-op.
     */
    public static function applyFailureAction(Company $company, PlatformBillingPolicy $policy): void
    {
        $action = $policy->failure_action;

        // Find the active/past_due subscription (skip trialing — no dunning during trial)
        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'past_due'])
            ->first();

        // Billing Lot 6 D4 — fail safe : an action the dunning does not execute (a legacy downgrade_to_starter / read_only
        // value) suspends, it never leaves an unpaid company with its full service.
        if ($action !== 'suspend' && $action !== 'cancel') {
            \Illuminate\Support\Facades\Log::channel('billing')->warning('[dunning] unexecuted failure_action, suspending instead', [
                'company_id' => $company->id, 'failure_action' => $action,
            ]);
            $action = 'suspend';
        }

        if ($action === 'suspend') {
            // Subscription → suspended
            if ($subscription) {
                $subscription->update(['status' => 'suspended', 'is_current' => null]);
            }

            // Company → suspended (idempotent)
            if ($company->status !== 'suspended') {
                $company->update(['status' => 'suspended', 'suspension_reason' => 'billing']); // ADR-962.92

                // ADR-226: Notify company owner of suspension
                DunningNotifier::notifyAccountSuspended($company);
            }
        } elseif ($action === 'cancel') {
            // Subscription → cancelled
            if ($subscription) {
                \App\Core\Billing\SubscriptionLifecycle::because('dunning', fn () => $subscription->update(['status' => 'cancelled', 'is_current' => null])); // ADR-968.2
            }

            // Cancel all scheduled PlanChangeIntents for this company
            PlanChangeIntent::where('company_id', $company->id)
                ->scheduled()
                ->update(['status' => 'cancelled']);

            // Downgrade company to free tier
            $wasSuspended = $company->status === 'suspended';

            $company->update([
                'plan_key' => 'starter',
                'status' => $company->status !== 'suspended' ? 'suspended' : $company->status,
            ] + ($company->status !== 'suspended' ? ['suspension_reason' => 'billing'] : [])); // ADR-962.92 : a manual suspension keeps its reason

            // ADR-226: Notify company owner of suspension (only if newly suspended)
            if (! $wasSuspended) {
                DunningNotifier::notifyAccountSuspended($company);
            }
        }

        // P0-C (ADR-734): once the company is escalated to suspension, tie addon
        // rights to a valid commercial state — deactivate any still-active addon
        // subscription so an unpaid addon cannot keep granting its paid feature
        // (EntitlementResolver Gate 5 then cuts it). Idempotent on re-run.
        if ($company->status === 'suspended') {
            static::deactivateActiveAddons($company);
        }
    }

    /**
     * ADR-962.91 — the company paid what got it suspended : it gets back exactly what the suspension took.
     *  - its subscription : the one the dunning suspended becomes active and CURRENT again (renewals resume). A period
     *    that elapsed during the suspension is not billed retroactively (no access was given) : it restarts today and
     *    the next renewal bills from today. A period still running is kept.
     *  - the paid add-ons the SUSPENSION cut (deactivation_reason = suspension) — never one the company cancelled. The
     *    company modules were never disabled : nothing to reconfigure, no new add-on invoice.
     * Never when another subscription is current (the company subscribed again meanwhile). Idempotent, audited.
     */
    private static function restoreAfterSuspension(Company $company): void
    {
        $hasCurrent = Subscription::where('company_id', $company->id)->where('is_current', 1)->exists();
        $suspended = $hasCurrent ? null : Subscription::where('company_id', $company->id)->where('status', 'suspended')
            ->orderByDesc('id')->lockForUpdate()->first();

        if ($suspended) {
            $restart = $suspended->current_period_end === null || $suspended->current_period_end->isPast();
            $suspended->update(['status' => 'active', 'is_current' => 1] + ($restart ? ['current_period_start' => now(), 'current_period_end' => now()] : []));
        }

        $restored = CompanyAddonSubscription::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('deactivation_reason', 'suspension')
            ->whereNotNull('deactivated_at')
            ->update(['deactivated_at' => null, 'deactivation_reason' => null]);

        if ($suspended || $restored) {
            app(\App\Core\Audit\AuditLogger::class)->logPlatform('company.restored_after_payment', 'company', (string) $company->id, [
                'actorType' => 'system',
                'metadata' => ['subscription_id' => $suspended?->id, 'period_restarted' => $suspended ? ($restart ?? false) : null, 'addons_restored' => $restored],
            ]);
        }
    }

    /**
     * Deactivate every active addon subscription of a company (P0-C).
     *
     * Explicit company_id filter + withoutGlobalScopes so this is correct
     * whether or not a tenant context is bound (dunning batch runs per-invoice).
     */
    private static function deactivateActiveAddons(Company $company): void
    {
        CompanyAddonSubscription::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->active()
            ->update(['deactivated_at' => now(), 'deactivation_reason' => 'suspension']); // ADR-962.91 : restored when the company pays
    }

    /**
     * Bounded reactivation: when an overdue invoice is paid, check if
     * the subscription and company can be reactivated.
     *
     * Rules:
     *   - Subscription reverts to active if no more overdue invoices for it
     *   - Company reverts to active if suspended and no more overdue/uncollectible invoices
     *   - Uncollectible invoices block reactivation until paid
     */
    public static function checkReactivation(Company $company, ?int $subscriptionId): void
    {
        // Reactivate subscription if no remaining overdue invoices
        if ($subscriptionId) {
            $hasSubscriptionOverdue = Invoice::where('subscription_id', $subscriptionId)
                ->where('status', 'overdue')
                ->exists();

            if (!$hasSubscriptionOverdue) {
                Subscription::where('id', $subscriptionId)
                    ->where('status', 'past_due')
                    ->first()?->update(['status' => 'active']); // ADR-969.2 — through the model (journal : recovered)
            }
        }

        // Reactivate company if suspended and no outstanding invoices
        $company->refresh();

        // ADR-962.92 : a payment lifts only the suspension the dunning put — never a Platform decision (manual)
        if ($company->status === 'suspended' && $company->suspension_reason === 'billing') {
            $hasCompanyOutstanding = Invoice::where('company_id', $company->id)
                ->whereIn('status', ['overdue', 'uncollectible'])
                ->exists();

            if (!$hasCompanyOutstanding) {
                DB::transaction(function () use ($company) {
                    $company->update(['status' => 'active', 'suspension_reason' => null]);
                    static::restoreAfterSuspension($company);
                });
            }
        }
    }
}
