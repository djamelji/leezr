<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Modules\PlatformModule;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Plans\Plan;
use App\Core\Plans\PlanRegistry;
use App\Core\Billing\InvoiceLineDescriptor;
use App\Core\Realtime\Contracts\RealtimePublisher;
use App\Core\Realtime\EventEnvelope;
use App\Notifications\Billing\PlanChanged;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Executes plan changes — transactional pipeline.
 *
 * Flow:
 *   1. Schedule: create PlanChangeIntent with proration snapshot
 *   2. Execute: apply the change inside a DB transaction
 *   3. Batch: executeScheduled() for deferred changes (end_of_period, end_of_trial)
 *
 * Invariants:
 *   - Only 1 scheduled intent per company at a time
 *   - Executed intents are immutable
 *   - Idempotency via idempotency_key
 *   - All amounts in cents
 */
class PlanChangeExecutor
{
    /**
     * Schedule a plan change intent.
     *
     * Timing determines when the change takes effect:
     *   - immediate: effective_at = now, executed right away
     *   - end_of_period: effective_at = subscription.current_period_end
     *   - end_of_trial: effective_at = subscription.trial_ends_at
     *
     * @return PlanChangeIntent The scheduled (or already executed) intent
     */
    public static function schedule(
        Company $company,
        string $toPlanKey,
        string $toInterval = 'monthly',
        ?string $timing = null,
        ?string $idempotencyKey = null,
        ?int $prepaidInvoiceId = null,
        ?array $acceptedProration = null,
        ?array $commercial = null, // ADR-964.1 (E) — Platform : ['nature' => commercial|gesture|derogation, 'reason' => string]
    ): PlanChangeIntent {
        // Idempotency check
        if ($idempotencyKey !== null) {
            $existing = PlanChangeIntent::where('idempotency_key', $idempotencyKey)->first();

            if ($existing) {
                return $existing;
            }
        }

        // Get current subscription
        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing'])
            ->latest()
            ->first();

        if (!$subscription) {
            throw new RuntimeException('Company has no active subscription.');
        }

        // Cancel any existing scheduled intent for this company — and a held one awaiting its payment (ADR-964.1 D) : a new
        // request replaces it ; the prepaid settlement of the held change marks it settled instead (ScheduledUpgradeGate)
        PlanChangeIntent::where('company_id', $company->id)
            ->whereIn('status', $prepaidInvoiceId === null ? ['scheduled', ScheduledUpgradeGate::AWAITING] : ['scheduled'])
            ->update(['status' => 'cancelled']);

        // Determine timing from policy if not explicit
        $fromLevel = PlanRegistry::level($subscription->plan_key);
        $toLevel = PlanRegistry::level($toPlanKey);

        if ($timing === null) {
            $policy = PlatformBillingPolicy::instance();
            $timing = $toLevel > $fromLevel
                ? $policy->upgrade_timing
                : $policy->downgrade_timing;
        }

        // Determine effective_at
        $effectiveAt = match ($timing) {
            'immediate' => CarbonImmutable::now(),
            'end_of_period' => $subscription->current_period_end
                ? CarbonImmutable::instance($subscription->current_period_end)
                : throw new RuntimeException('Cannot use end_of_period timing: subscription has no current_period_end.'),
            'end_of_trial' => $subscription->trial_ends_at
                ? CarbonImmutable::instance($subscription->trial_ends_at)
                : throw new RuntimeException('Cannot use end_of_trial timing: subscription has no trial_ends_at.'),
            default => throw new RuntimeException("Unknown timing: {$timing}"),
        };

        // Compute proration snapshot
        $prorationSnapshot = null;

        // ADR-287: Skip proration during trial with continue_trial policy
        $skipProration = $subscription->status === 'trialing'
            && PlatformBillingPolicy::instance()->trial_plan_change_behavior === 'continue_trial';

        if ($timing === 'immediate' && !$skipProration) {
            // Billing Lot 6b step 3 — a change PREPAID by a spend intent applies the proration ACCEPTED (frozen) with it
            $prorationSnapshot = $acceptedProration ?? static::prorationFor($subscription, $toPlanKey, $toInterval);
        }

        $intent = PlanChangeIntent::create([
            'company_id' => $company->id,
            'from_plan_key' => $subscription->plan_key,
            'to_plan_key' => $toPlanKey,
            'interval_from' => $subscription->interval ?? 'monthly',
            'interval_to' => $toInterval,
            'timing' => $timing,
            'effective_at' => $effectiveAt,
            'proration_snapshot' => $prorationSnapshot,
            'status' => 'scheduled',
            'idempotency_key' => $idempotencyKey,
            'commercial_nature' => $commercial['nature'] ?? null,
            'commercial_reason' => $commercial['reason'] ?? null,
        ]);

        // If immediate, execute right away
        if ($timing === 'immediate') {
            $intent = static::execute($intent, $prepaidInvoiceId);

            // ADR-333: Auto-charge proration invoice (OUTSIDE transaction) — none when prepaid (Lot 6b step 3)
            if ($prepaidInvoiceId === null) {
                static::autoChargeLatestInvoice($company);
            }

            return $intent;
        }

        return $intent;
    }

    /**
     * The proration of an IMMEDIATE change of $subscription to $toPlanKey/$toInterval today (ADR-324 effective old price,
     * catalog new price ; ADR-952 « Prorata = aucun » → none). Shared by the change itself and its quote (Lot 6b step 3).
     */
    public static function prorationFor(Subscription $subscription, string $toPlanKey, string $toInterval): ?array
    {
        if (! PlatformBillingPolicy::instance()->prorates() || ! $subscription->current_period_start || ! $subscription->current_period_end) {
            return null;
        }

        return ProrationCalculator::compute(
            oldPriceCents: PricingEngine::effectivePriceCents($subscription),
            newPriceCents: PricingEngine::catalogPriceCents(\App\Core\Plans\Plan::where('key', $toPlanKey)->first(), $toInterval),
            periodStart: CarbonImmutable::instance($subscription->current_period_start),
            periodEnd: CarbonImmutable::instance($subscription->current_period_end),
            changeDate: CarbonImmutable::now(),
        );
    }

    /**
     * The lines of a proration invoice (credit of the old offer, charge of the new one, the subscription's coupon) —
     * THE construction shared by the change and the prepaid draft of its spend intent (Lot 6b step 3).
     */
    public static function addProrationLines(Invoice $invoice, Company $company, Subscription $subscription, string $fromPlanKey, string $toPlanKey, array $proration): void
    {
        $desc = InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR');
        if ($proration['credit'] > 0) {
            InvoiceIssuer::addLine(
                invoice: $invoice,
                type: 'proration',
                description: $desc->prorationCredit(Plan::where('key', $fromPlanKey)->value('name') ?? $fromPlanKey, now(), $subscription->current_period_end, $proration['days_remaining']),
                unitAmount: -$proration['credit'],
                quantity: 1,
            );
        }
        if ($proration['charge'] > 0) {
            InvoiceIssuer::addLine(
                invoice: $invoice,
                type: 'proration',
                description: $desc->prorationCharge(Plan::where('key', $toPlanKey)->value('name') ?? $toPlanKey, now(), $subscription->current_period_end, $proration['days_remaining']),
                unitAmount: $proration['charge'],
                quantity: 1,
            );
        }
        // ADR-324: Apply coupon to proration invoice if active
        if ($subscription->coupon_id) {
            $coupon = BillingCoupon::find($subscription->coupon_id);
            if ($coupon && $coupon->isUsable()) {
                InvoiceIssuer::applyCoupon($invoice, $coupon, $company);
            }
        }
    }

    /**
     * Execute a scheduled plan change intent.
     *
     * Transactional pipeline:
     *   1. Lock subscription
     *   2. Update plan_key + interval
     *   3. If proration has net > 0, create invoice
     *   4. If proration has net < 0, credit wallet
     *   5. Mark intent as executed
     */
    public static function execute(PlanChangeIntent $intent, ?int $prepaidInvoiceId = null): PlanChangeIntent
    {
        if (!$intent->isScheduled()) {
            throw new RuntimeException("Cannot execute intent #{$intent->id}: status is {$intent->status}.");
        }

        $executedIntent = DB::transaction(function () use ($intent, $prepaidInvoiceId) {
            // Re-fetch with lock
            $intent = PlanChangeIntent::where('id', $intent->id)->lockForUpdate()->first();

            if (!$intent->isScheduled()) {
                throw new RuntimeException("Cannot execute intent #{$intent->id}: status is {$intent->status}.");
            }

            // Lock subscription
            $subscription = Subscription::where('company_id', $intent->company_id)
                ->whereIn('status', ['active', 'trialing'])
                ->lockForUpdate()
                ->latest()
                ->first();

            if (!$subscription) {
                throw new RuntimeException("No active subscription for company #{$intent->company_id}.");
            }

            $company = $intent->company;
            $proration = $intent->proration_snapshot;

            // ADR-287: Determine trial plan change behavior
            $isTrialing = $subscription->status === 'trialing';
            $trialBehavior = $isTrialing
                ? PlatformBillingPolicy::instance()->trial_plan_change_behavior
                : null;

            // Resolve locale-aware invoice line descriptions
            $locale = $company->market?->locale ?? 'fr-FR';
            $desc = InvoiceLineDescriptor::resolve($locale);

            // Handle proration financial effects
            // ADR-287: Skip proration during trial with continue_trial policy
            if ($proration && $proration['net'] !== 0 && !($isTrialing && $trialBehavior === 'continue_trial')) {
                if ($proration['net'] > 0 && $prepaidInvoiceId !== null) {
                    // Billing Lot 6b step 3 — already invoiced AND paid by the spend intent : never a second proration invoice
                    $intent->update(['proration_snapshot' => array_merge($proration, ['prepaid_invoice_id' => $prepaidInvoiceId])]);
                } elseif ($proration['net'] > 0) {
                    // Company owes money → create proration invoice
                    $invoice = InvoiceIssuer::createDraft(
                        company: $company,
                        subscriptionId: $subscription->id,
                        periodStart: $subscription->current_period_start?->toDateString(),
                        periodEnd: $subscription->current_period_end?->toDateString(),
                    );
                    static::addProrationLines($invoice, $company, $subscription, $intent->from_plan_key, $intent->to_plan_key, $proration);

                    InvoiceIssuer::finalize($invoice);
                } else {
                    // Company is owed money → credit wallet
                    // ADR-337: Credit must be TTC (include tax) — the company originally
                    // paid TTC, so the refund must also be TTC. Otherwise a round-trip
                    // downgrade+upgrade costs the company the tax difference.
                    $creditHt = abs($proration['net']);
                    $taxRateBps = TaxResolver::resolveRateBps($company);
                    $creditTax = TaxResolver::compute($creditHt, $taxRateBps);
                    $policy = PlatformBillingPolicy::instance();
                    $creditAmount = $policy->tax_mode === 'inclusive'
                        ? $creditHt  // inclusive: subtotal already contains tax
                        : $creditHt + $creditTax;

                    // ADR-335: Rich description with plan names, dates and days
                    $fromName = Plan::where('key', $intent->from_plan_key)->value('name') ?? $intent->from_plan_key;
                    $toName = Plan::where('key', $intent->to_plan_key)->value('name') ?? $intent->to_plan_key;
                    $walletDesc = $desc->walletProrationCredit(
                        $fromName,
                        $toName,
                        now(),
                        $subscription->current_period_end,
                        $proration['days_remaining'] ?? null,
                    );

                    WalletLedger::credit(
                        company: $company,
                        amount: $creditAmount,
                        sourceType: 'plan_change_proration',
                        sourceId: $intent->id,
                        description: $walletDesc,
                        actorType: 'system',
                        idempotencyKey: "plan-change-credit-{$intent->id}",
                    );

                    // ADR-358: Issue credit note document for downgrade proration
                    $cn = CreditNoteIssuer::createDraft(
                        company: $company,
                        amount: $creditAmount,
                        reason: $walletDesc,
                        metadata: [
                            'source' => 'plan_change_proration',
                            'intent_id' => $intent->id,
                            'subscription_id' => $subscription->id,
                            'from_plan' => $intent->from_plan_key,
                            'to_plan' => $intent->to_plan_key,
                        ],
                    );
                    CreditNoteIssuer::issue($cn);
                }
            }

            // Update subscription — ADR-324: transfer coupon
            // ADR-587: an explicit plan change re-snapshots the contracted price to the NEW plan's
            // current published price (price evolution is allowed when the contract explicitly changes).
            $newPlanForSnapshot = Plan::where('key', $intent->to_plan_key)->first();
            $updateData = [
                'plan_key' => $intent->to_plan_key,
                'interval' => $intent->interval_to,
                'plan_price_cents' => $newPlanForSnapshot
                    ? (int) ($intent->interval_to === 'yearly' ? ($newPlanForSnapshot->price_yearly ?? 0) : ($newPlanForSnapshot->price_monthly ?? 0))
                    : null,
                'plan_price_source' => 'plan_change', // ADR-593: explicit, accepted contractual change → reliable
            ];

            if ($subscription->coupon_id) {
                $updateData['coupon_id'] = $subscription->coupon_id;
                $updateData['coupon_months_remaining'] = $subscription->coupon_months_remaining;
            }

            // ADR-287: Handle trialing subscription with immediate timing
            if ($isTrialing && $intent->timing === 'immediate') {
                if ($trialBehavior === 'end_trial') {
                    // End trial: activate subscription, start new billing period
                    $updateData['status'] = 'active';
                    $updateData['trial_ends_at'] = null;
                    $updateData['current_period_start'] = now();
                    $updateData['current_period_end'] = $intent->interval_to === 'yearly'
                        ? now()->addYear()
                        : now()->addMonth();
                }
                // continue_trial: only plan_key/interval change, status & trial_ends_at preserved
            }
            // ADR-962.94 — a DEFERRED change (end_of_period / end_of_trial) is applied by the renewal, right before it bills
            // (BillingRenewCommand) : it changes the offer and its price ONLY. The period and the trial status are left to
            // the renewal, which bills the NEW offer from the old period end and converts the trial — before, the period
            // was reset to now → +1 interval with no invoice (a free period on the new offer).

            // ADR-962.94 — a tariff migration scheduled on the PREVIOUS offer is moot : closed explicitly, never applied to the new one
            $meta = $subscription->metadata ?? [];
            if (isset($meta['scheduled_price_migration'])) {
                $supersededMigration = $meta['scheduled_price_migration'];
                unset($meta['scheduled_price_migration']);
                $updateData['metadata'] = $meta;
            }

            $subscription->update($updateData);
            if (isset($supersededMigration)) {
                app(\App\Core\Audit\AuditLogger::class)->logPlatform('subscription.price_migration_superseded', 'subscription', (string) $subscription->id, [
                    'actorType' => 'system',
                    'metadata' => ['company_id' => $company->id, 'intent_id' => $intent->id, 'from_plan' => $intent->from_plan_key, 'to_plan' => $intent->to_plan_key, 'migration' => $supersededMigration],
                ]);
            }

            // Update company plan_key
            $company->update(['plan_key' => $intent->to_plan_key]);

            // Sync addon intervals when interval or plan changes
            static::syncAddonSubscriptions($company, $intent->to_plan_key, $intent->interval_to);

            // Mark intent as executed
            $intent->update([
                'status' => 'executed',
                'executed_at' => now(),
            ]);

            // ADR-272: Notify company owner about plan change
            try {
                $owner = $company->owner();

                if ($owner) {
                    $plans = PlanRegistry::definitions();
                    $oldName = $plans[$intent->from_plan_key]->name ?? $intent->from_plan_key;
                    $newName = $plans[$intent->to_plan_key]->name ?? $intent->to_plan_key;

                    NotificationDispatcher::send(
                        topicKey: 'billing.plan_changed',
                        recipients: [$owner],
                        payload: ['from_plan' => $oldName, 'to_plan' => $newName],
                        company: $company,
                        mailNotification: new PlanChanged($oldName, $newName),
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('[plan-change] Failed to send plan change notification', [
                    'company_id' => $company->id,
                    'intent_id' => $intent->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return $intent->fresh();
        });

        // ADR-125: publish after successful transaction (non-blocking)
        try {
            app(RealtimePublisher::class)->publish(
                EventEnvelope::domain('plan.changed', $executedIntent->company_id, [
                    'action' => 'plan_changed',
                    'from_plan' => $executedIntent->from_plan_key,
                    'to_plan' => $executedIntent->to_plan_key,
                    'intent_id' => $executedIntent->id,
                ])
            );
        } catch (\Throwable $e) {
            Log::warning('[realtime] plan.changed publish failed (non-blocking)', [
                'intent_id' => $executedIntent->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $executedIntent;
    }

    /**
     * Batch-execute all due scheduled intents.
     * Called by scheduler (e.g., daily cron).
     *
     * @return int Number of intents executed
     */
    /**
     * ADR-962.94 — the deferred change of THIS company due at its renewal, applied by BillingRenewCommand before it bills
     * (same run, same order, no second scheduler). Returns null when none is due, the executed intent otherwise. A failure
     * propagates : the renewal does NOT bill the old offer the company should no longer pay — the intent stays scheduled
     * (the transaction rolled back) and the next run retries it.
     */
    public static function executeDueFor(Company $company): ?PlanChangeIntent
    {
        $intent = PlanChangeIntent::where('company_id', $company->id)->due()->where('timing', '!=', 'immediate')->latest('id')->first();

        return $intent ? static::execute($intent) : null;
    }

    public static function executeScheduled(): int
    {
        $dueIntents = PlanChangeIntent::due()->get();
        $executed = 0;

        foreach ($dueIntents as $intent) {
            try {
                static::execute($intent);
                $executed++;

                // ADR-333: Auto-charge proration invoice (OUTSIDE transaction)
                static::autoChargeLatestInvoice($intent->company);
            } catch (RuntimeException) {
                // Log but don't halt batch — other intents should still execute
                continue;
            }
        }

        return $executed;
    }

    /**
     * Sync active addon subscriptions when plan/interval changes.
     *
     * Recalculates addon amount_cents (MONTHLY price) for the new plan, and the interval.
     * The period price (× 12 in yearly) is computed by its readers, never stored.
     */
    private static function syncAddonSubscriptions(Company $company, string $planKey, string $interval): void
    {
        $activeAddons = CompanyAddonSubscription::where('company_id', $company->id)
            ->active()
            ->get();

        if ($activeAddons->isEmpty()) {
            return;
        }

        foreach ($activeAddons as $addon) {
            $module = PlatformModule::where('key', $addon->module_key)->first();

            if (! $module) {
                continue;
            }

            // Billing Lot 6 D6 — amount_cents is the MONTHLY price (ADR-952) : every reader multiplies it by the months of
            // the period (AddonBillingListener::periodPrice). Storing monthly × 12 here billed a yearly renewal × 144.
            // BILL-SEAT-01 (P10) — never 0 for a price that cannot be determined, never a rewrite of a historical row of a
            // per-seat module (no snapshot, Q12) : the contracted amount is kept. A per-seat contract takes the NEW offer's
            // included units and unit price ; its billed quantity (the period's mark) is kept.
            $price = ModuleQuoteCalculator::price($module, $planKey, $company);
            if (! $price->isDetermined() || ($price->isPerSeat() && ! $addon->isSeatContract())) {
                $addon->update(['interval' => $interval]);
                Log::channel('billing')->warning('Addon amount kept on plan change (price undetermined or historical per-seat row)', [
                    'company_id' => $company->id, 'module_key' => $addon->module_key, 'amount_cents' => (int) $addon->amount_cents,
                    'reason' => $price->reason ?? 'historical_row',
                ]);

                continue;
            }
            $seat = $price->isPerSeat() ? ['included_quantity' => $price->included, 'unit_amount_cents' => $price->unitCents] : [];
            $monthlyAmount = $price->isPerSeat()
                ? max(0, (int) $addon->billed_quantity - (int) $price->included) * (int) $price->unitCents
                : (int) $price->monthlyCents;
            $periodAmount = AddonBillingListener::periodPrice($monthlyAmount, $interval);

            $addon->update([
                'interval' => $interval,
                'amount_cents' => $monthlyAmount,
            ] + $seat);

            Log::channel('billing')->info('Addon synced on plan change', [
                'company_id' => $company->id,
                'module_key' => $addon->module_key,
                'interval' => $interval,
                'amount_cents' => $monthlyAmount,
                'period_amount_cents' => $periodAmount,
            ]);
        }
    }

    /**
     * ADR-333: Auto-charge the most recent open invoice for a company.
     * Must be called OUTSIDE any DB transaction.
     */
    private static function autoChargeLatestInvoice(Company $company): void
    {
        $invoice = Invoice::where('company_id', $company->id)
            ->where('status', 'open')
            ->where('amount_due', '>', 0)
            ->whereNotNull('finalized_at')
            ->latest('id')
            ->first();

        if (! $invoice) {
            return;
        }

        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing'])
            ->latest()
            ->first();

        InvoiceAutoChargeService::attempt($invoice, $subscription);
    }
}
