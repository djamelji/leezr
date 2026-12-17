<?php

namespace App\Console\Commands;

use App\Console\Concerns\HasCorrelationId;
use App\Core\Billing\BillingCoupon;
use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Subscription;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Plans\Plan;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Auto-renew expired subscriptions — ADR-223.
 *
 * Pipeline:
 *   1. Find subscriptions with current_period_end <= now() (active/trialing, is_current=1)
 *   2. Create renewal invoice (inside transaction)
 *   3. Attempt off-session Stripe payment (outside transaction)
 *   4. On success: extend subscription period (inside transaction)
 *   5. On failure: invoice stays open → dunning will handle retries
 *
 * Designed for daily scheduling. Idempotent: safe to run multiple times.
 * The query current_period_end <= now() guarantees catch-up if cron runs late.
 */
class BillingRenewCommand extends Command implements Isolatable
{
    use HasCorrelationId;

    protected $signature = 'billing:renew {--dry-run} {--async} {--ids= : Comma-separated subscription IDs (used by queue jobs)}';

    protected $description = 'Auto-renew subscriptions that have reached their period end';

    public function handle(): int
    {
        $this->initCorrelationId();
        // ADR-828 — checked before anything is recorded : a refused --async run touches nothing
        if ($this->option('async') && \App\Core\Billing\BillingAsyncGate::refuse($this, 'billing:renew', 'billing')) {
            return self::FAILURE;
        }
        BillingJobHeartbeat::start('billing:renew');

        $dryRun = $this->option('dry-run');

        if ($this->option('async')) {
            return $this->handleAsync();
        }

        $stats = ['eligible' => 0, 'renewed' => 0, 'invoiced' => 0, 'failed' => 0, 'skipped' => 0, 'cancelled' => 0, 'deferred' => 0];

        // Phase 0: Handle subscriptions marked for cancellation at period end
        $this->processCancellations($dryRun, $stats);

        $query = Subscription::whereIn('status', ['active', 'trialing'])
            ->where('is_current', 1)
            ->where('current_period_end', '<=', now())
            ->where(fn ($q) => $q->where('cancel_at_period_end', false)->orWhereNull('cancel_at_period_end'))
            ->with(['company', 'company.market']);

        // ADR-318: Filter by specific IDs when called from queue job
        if ($ids = $this->option('ids')) {
            $idList = array_map('intval', explode(',', $ids));
            $query->whereIn('id', $idList);
        }

        $stats['eligible'] = $query->count();
        $this->info("Found {$stats['eligible']} subscription(s) eligible for renewal.");
        Log::channel('billing')->info('billing:renew started', ['eligible' => $stats['eligible']]);

        if ($dryRun) {
            $query->chunkById(50, function ($batch) {
                foreach ($batch as $sub) {
                    $this->line("  [DRY-RUN] Company #{$sub->company_id} — plan={$sub->plan_key} interval={$sub->interval} expired={$sub->current_period_end}");
                }
            });

            return self::SUCCESS;
        }

        $query->chunkById(50, function ($batch) use (&$stats) {
            foreach ($batch as $subscription) {
                try {
                    $result = $this->renewSubscription($subscription);

                    if ($result === 'renewed') {
                        $stats['renewed']++;
                    } elseif ($result === 'invoiced') {
                        $stats['invoiced']++;
                    } elseif ($result === 'deferred') {
                        $stats['deferred']++;
                    } else {
                        $stats['skipped']++;
                    }
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::channel('billing')->error('[billing:renew] Failed to renew subscription', [
                        'subscription_id' => $subscription->id,
                        'company_id' => $subscription->company_id,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error("  Failed: subscription #{$subscription->id} — {$e->getMessage()}");
                }
            }
        });

        $this->info("Cancelled (end of period): {$stats['cancelled']}");
        $this->info("Renewed: {$stats['renewed']}");
        $this->info("Invoiced (payment pending): {$stats['invoiced']}");
        $this->info("Deferred (prolonged delay — manual review): {$stats['deferred']}");
        $this->info("Failed: {$stats['failed']}");
        $this->info("Skipped: {$stats['skipped']}");

        Log::channel('billing')->info('billing:renew finished', $stats);

        BillingJobHeartbeat::finish('billing:renew', $stats['failed'] > 0 ? 'failed' : 'ok', $stats);

        return self::SUCCESS;
    }

    private function handleAsync(): int
    {
        $this->info('Dispatching renewal jobs to queue...');

        $dispatched = 0;

        Subscription::whereIn('status', ['active', 'trialing'])
            ->where('is_current', 1)
            ->where('current_period_end', '<=', now())
            ->where(fn ($q) => $q->where('cancel_at_period_end', false)->orWhereNull('cancel_at_period_end'))
            ->select('id')
            ->chunkById(50, function ($batch) use (&$dispatched) {
                \App\Jobs\Billing\RenewSubscriptionBatchJob::dispatch($batch->pluck('id'));
                $dispatched++;
            });

        $this->info("Dispatched {$dispatched} batch job(s) to 'billing' queue.");

        BillingJobHeartbeat::finish('billing:renew', 'dispatched', ['batches' => $dispatched]);

        return self::SUCCESS;
    }

    /**
     * Renew a single subscription.
     *
     * @return string 'renewed' | 'invoiced' | 'deferred' | 'skipped'
     */
    private function renewSubscription(Subscription $subscription): string
    {
        $company = $subscription->company;
        $plan = Plan::where('key', $subscription->plan_key)->first();

        if (! $plan) {
            $this->warn("  Skipped: subscription #{$subscription->id} — plan '{$subscription->plan_key}' not found.");

            return 'skipped';
        }

        // ADR-962.94 — a deferred plan change due now is applied FIRST : this renewal bills the NEW offer at its price from
        // the old period end (a downgrade is never billed at the old price ; no free period). On failure nothing is billed
        // this run (the old offer is not renewed behind the company's back) and the next run retries.
        try {
            // ADR-964.1 (D) — a scheduled upgrade whose supplement cannot be deferred is held (awaiting its payment) : the
            // current offer renews at its contractual price ; unpaid held changes expire at the following renewal
            \App\Core\Billing\ScheduledUpgradeGate::beforeRenewal($company, $subscription);
            if (\App\Core\Billing\PlanChangeExecutor::executeDueFor($company)) {
                $subscription->refresh();
                $plan = Plan::where('key', $subscription->plan_key)->first() ?? $plan;
            }
        } catch (\Throwable $e) {
            app(\App\Core\Audit\AuditLogger::class)->logPlatform('subscription.plan_change_failed', 'subscription', (string) $subscription->id, [
                'actorType' => 'system', 'severity' => 'warning',
                'metadata' => ['company_id' => $company->id, 'error' => mb_substr($e->getMessage(), 0, 300)],
            ]);
            $this->line("  Deferred (scheduled plan change failed — retried next run): subscription #{$subscription->id}");

            return 'deferred';
        }

        // ADR-588: apply a SCHEDULED tariff migration whose effective date has arrived (explicit,
        // previously authorized + audited). This re-snapshots the contracted price at renewal.
        $scheduled = $subscription->metadata['scheduled_price_migration'] ?? null;
        $decision = \App\Core\Billing\RenewalQuote::migration($subscription, now()); // ADR-962.94 : the rule shared with the projection
        // ADR-962.88 — an INCREASE never applies before the company was notified : the renewal retries the notification
        // and, when it goes out now, the notice restarts from it (this renewal keeps the current price).
        if ($decision['action'] === 'hold') {
            $notified = \App\Modules\Platform\Plans\UseCases\MigrateSubscriptionPriceUseCase::notify($subscription, 'scheduled');
            $subscription->refresh();
            $meta = $subscription->metadata ?? [];
            if ($notified) {
                $meta['scheduled_price_migration']['effective_at'] = \App\Modules\Platform\Plans\UseCases\MigrateSubscriptionPriceUseCase::effectiveAt(
                    (int) $subscription->plan_price_cents, (int) $scheduled['new_price_cents'], now(), now())->toIso8601String();
                $subscription->forceFill(['metadata' => $meta])->saveQuietly();
            }
            app(\App\Core\Audit\AuditLogger::class)->logPlatform('subscription.price_migration_held', 'subscription', (string) $subscription->id, [
                'actorType' => 'system', 'severity' => 'warning',
                'metadata' => ['company_id' => $company->id, 'reason' => $notified ? 'notified_late_notice_restarted' : 'not_notified', 'to_cents' => (int) $scheduled['new_price_cents'],
                    'effective_at' => $meta['scheduled_price_migration']['effective_at'] ?? $scheduled['effective_at']],
            ]);
        }
        if ($decision['action'] === 'apply') {
            $meta = $subscription->metadata ?? [];
            unset($meta['scheduled_price_migration']);
            $subscription->plan_price_cents = (int) $decision['new_price_cents'];
            $subscription->plan_price_source = 'migrated'; // ADR-593: scheduled migration is explicit → reliable
            $subscription->metadata = $meta;
            $subscription->save();
        }

        $interval = $subscription->interval ?? 'monthly';

        // ADR-593: the current CATALOG price is NEVER proof of the contracted price. Bill only when the
        // snapshot has a reliable provenance (subscribed / plan_change / migrated / reconstructed /
        // admin_confirmed). Otherwise (provisional or missing) classify the subscription for tariff
        // review and DEFER — no invoice, no blind billing. Administrative confirmation re-enables it.
        // ADR-962.49 (F1) — except when the subscription's OWN billing history proves the snapshot (full-period
        // finalized invoices, one plan line each, all equal to it) : then it is promoted to `reconstructed`, audited
        // with its evidence, and billed normally — no human approval for an established, unchanged contract.
        if (! $subscription->hasReliableContractedPrice()
            && \App\Core\Billing\ContractedPriceEvidence::promote($subscription, 'billing:renew')) {
            $subscription->refresh();
        }

        if (! $subscription->hasReliableContractedPrice()) {
            $meta = $subscription->metadata ?? [];
            $meta['pricing_review_required'] = true;
            $meta['pricing_review_reason'] = \App\Core\Billing\ContractedPriceEvidence::evaluate($subscription)['reason'];
            $meta['pricing_review_at'] = now()->toIso8601String();
            $subscription->update(['metadata' => $meta]);
            \Illuminate\Support\Facades\Log::channel('billing')->warning('[billing:renew] deferred — contracted price not reliably verified', [
                'subscription_id' => $subscription->id, 'company_id' => $company->id, 'source' => $subscription->plan_price_source,
            ]);
            app(\App\Core\Audit\AuditLogger::class)->logPlatform('subscription.renewal_deferred_pricing_review', 'subscription', (string) $subscription->id, [
                'severity' => 'warning',
                'metadata' => ['company_id' => $company->id, 'reason' => $meta['pricing_review_reason'], 'source' => $subscription->plan_price_source],
            ]);
            $this->line("  Deferred (tariff review — unverified contracted price): company #{$company->id} — subscription #{$subscription->id}");

            return 'deferred';
        }

        // ADR-587: honour the reliable CONTRACTED price snapshot — a public price change must NOT
        // alter the amount billed to an existing subscriber.
        // ADR-962.94 : next period and its price (ADR-632 bounds, monthly anchor → prorated transition period) come from
        // the rule shared with the « next due » projection.
        ['start' => $newPeriodStart, 'end' => $newPeriodEnd, 'price_cents' => $price] = \App\Core\Billing\RenewalQuote::nextPeriod($subscription, (int) $subscription->plan_price_cents, $interval);

        // Free plans: extend period directly, no invoice needed.
        // ANO-001: a free plan carries NO money, so there is nothing to bill retroactively —
        // catch it all the way up to a FUTURE period in a single run (otherwise a free sub that
        // fell months behind would advance only one month/run and keep showing a past renewal
        // date for days). Bounded loop as a runaway guard.
        if ($price <= 0) {
            $guard = 0;
            while ($newPeriodEnd->isPast() && $guard < 120) {
                $newPeriodStart = $newPeriodEnd->copy();
                $newPeriodEnd = $interval === 'yearly'
                    ? $newPeriodEnd->copy()->addYear()
                    : $newPeriodEnd->copy()->addMonth();
                $guard++;
            }
            $this->extendPeriod($subscription, $newPeriodStart, $newPeriodEnd);
            $this->line("  Renewed (free): company #{$company->id} — {$subscription->plan_key} → {$newPeriodEnd->toDateString()}");

            return 'renewed';
        }

        // ANO-001 / ADR-575 — ANTI-CASCADE for PAID plans.
        // The due period is [current_period_end → newPeriodEnd] (one interval). If newPeriodEnd is
        // ALREADY fully in the past, the subscription is in PROLONGED delay (≥ 2 periods elapsed
        // unbilled): the first due period is entirely over. We MUST NOT auto-bill a retroactive
        // cascade (one invoice per elapsed month). Defer for a distinct, traceable manual procedure
        // (service actually provided = ops decides to bill/credit/waive). No invoice, no period
        // advance. Decision is taken BEFORE any provider resolution (abstraction preserved).
        // Normal renewal and technical delay (cron late but still within the first due period →
        // newPeriodEnd ≥ now) fall through and are billed exactly once (idempotent).
        if ($newPeriodEnd->isPast()) {
            $subscription->update([
                'metadata' => array_merge($subscription->metadata ?? [], [
                    'renewal_review_required' => true,
                    'renewal_deferred_at' => now()->toIso8601String(),
                    'renewal_deferred_period_end' => $subscription->current_period_end->toDateString(),
                ]),
            ]);

            Log::channel('billing')->warning('[billing:renew] Prolonged delay — renewal deferred for manual review (no retroactive cascade)', [
                'subscription_id' => $subscription->id,
                'company_id' => $company->id,
                'current_period_end' => $subscription->current_period_end->toDateString(),
                'first_due_period_end' => $newPeriodEnd->toDateString(),
            ]);

            $this->line("  Deferred (prolonged delay): company #{$company->id} — period ended {$subscription->current_period_end->toDateString()} → manual review (no retroactive billing)");

            return 'deferred';
        }

        // Phase 1: Create renewal invoice (inside transaction)
        $invoice = DB::transaction(function () use ($company, $subscription, $plan, $price, $newPeriodStart, $newPeriodEnd) {
            // Billing audit lot 3 — persistent uniqueness : the subscription row is locked (concurrent runs queue up
            // here), then the period's renewal key is checked ; the UNIQUE index on renewal_key is the last guard.
            Subscription::whereKey($subscription->id)->lockForUpdate()->first();
            $key = Invoice::renewalKey($subscription->id, $newPeriodStart->toDateString(), $newPeriodEnd->toDateString());

            // Idempotency: check if renewal invoice already exists for this period
            $existing = Invoice::where('renewal_key', $key)->first()
                ?? Invoice::where('subscription_id', $subscription->id)
                    ->whereDate('period_start', $newPeriodStart->toDateString())
                    ->whereDate('period_end', $newPeriodEnd->toDateString())
                    ->whereNotIn('status', ['void'])
                    // ADR-964.5 — only a RENEWAL (it bills the plan) stands for this period's renewal : a module invoice of
                    // the same subscription and dates (activated as the period ended) must never let the period advance
                    // without billing the offer (free month found by the final recipe's race)
                    ->whereHas('lines', fn ($q) => $q->where('type', 'plan'))
                    ->first();

            if ($existing) {
                return $existing;
            }

            $invoice = InvoiceIssuer::createDraft(
                $company,
                $subscription->id,
                $newPeriodStart->toDateString(),
                $newPeriodEnd->toDateString(),
            );
            $invoice->forceFill(['renewal_key' => $key])->save();

            // ADR-962.94 — the recurring lines (plan + add-ons at their period price, ADR-224 / ADR-952) are composed by
            // RenewalQuote::lines, the composition the next-due projection prices : one composition, written here.
            $renewalLines = \App\Core\Billing\RenewalQuote::lines($company, $subscription->plan_key, $subscription->interval ?? 'monthly', $price);
            $alreadyBilled = [];
            foreach ($renewalLines as $line) {
                // ADR-964.5 — an add-on already billed over this new period (activated after the old period ended, before
                // this run : its activation invoice is a full period from that day) is not billed a second time
                if ($line->moduleKey && \App\Core\Billing\Invoice::where('company_id', $company->id)->whereKeyNot($invoice->id)
                    ->whereNotIn('status', ['void', 'draft'])
                    ->where('period_start', '<', $newPeriodEnd)->where('period_end', '>', $newPeriodStart)
                    ->whereHas('lines', fn ($q) => $q->where('module_key', $line->moduleKey))->exists()) {
                    $alreadyBilled[] = $line->moduleKey;

                    continue;
                }
                InvoiceIssuer::addLine($invoice, $line->type, $line->description, $line->unitAmount, $line->quantity, moduleKey: $line->moduleKey, metadata: $line->metadata);
            }
            // BILL-SEAT-01 (Q8) — the per-seat marks restart on the new period from the count this renewal billed
            \App\Core\Billing\SeatBilling::recordRenewal($company, $newPeriodStart, $renewalLines, $alreadyBilled);

            // ADR-320: Apply coupon discount if subscription has an active coupon
            if ($subscription->coupon_id) {
                $coupon = BillingCoupon::find($subscription->coupon_id);

                if ($coupon && $coupon->isUsable()) {
                    InvoiceIssuer::applyCoupon($invoice, $coupon, $company);

                    // Decrement months remaining (null = unlimited)
                    if ($subscription->coupon_months_remaining !== null) {
                        $remaining = $subscription->coupon_months_remaining - 1;
                        $subscription->update([
                            'coupon_months_remaining' => $remaining,
                            'coupon_id' => $remaining <= 0 ? null : $subscription->coupon_id,
                        ]);
                    }
                } else {
                    // Coupon expired or exhausted — detach
                    $subscription->update(['coupon_id' => null, 'coupon_months_remaining' => null]);
                }
            }

            return InvoiceIssuer::finalize($invoice);
        });

        // If invoice was already paid (wallet credit covered it), extend period
        if ($invoice->status === 'paid') {
            $this->extendPeriod($subscription, $newPeriodStart, $newPeriodEnd);
            // ADR-962.50 — say how it was actually settled : a payment (e.g. collected by a recovery retry) or the wallet
            $paidBy = \App\Core\Billing\Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->exists() ? 'payment' : 'wallet';
            $this->line("  Renewed ({$paidBy}): company #{$company->id} — {$subscription->plan_key}");

            return 'renewed';
        }

        // ADR-328 S2: Check if debit was scheduled (SEPA preferred_debit_day)
        $scheduledDebit = \App\Core\Billing\ScheduledDebit::where('invoice_id', $invoice->id)
            ->pending()
            ->first();

        if ($scheduledDebit) {
            $this->extendPeriod($subscription, $newPeriodStart, $newPeriodEnd);
            $this->line("  Scheduled SEPA debit: company #{$company->id} — debit on {$scheduledDebit->debit_date->toDateString()}");

            return 'invoiced';
        }

        // Phase 2: Attempt provider payment (ADR-333 — via InvoiceAutoChargeService)
        $chargeResult = \App\Core\Billing\InvoiceAutoChargeService::attempt($invoice, $subscription);

        if ($chargeResult === 'paid') {
            $this->extendPeriod($subscription, $newPeriodStart, $newPeriodEnd);
            $this->line("  Renewed (provider): company #{$company->id} — {$subscription->plan_key}");

            return 'renewed';
        }

        // Payment failed or no provider — invoice stays open, dunning will handle retries
        $this->line("  Invoiced: company #{$company->id} — invoice #{$invoice->id} awaiting payment ({$chargeResult})");

        return 'invoiced';
    }

    /**
     * Extend subscription period after successful payment.
     */
    private function extendPeriod(Subscription $subscription, $newStart, $newEnd): void
    {
        $wasTrialing = $subscription->status === 'trialing';

        DB::transaction(function () use ($subscription, $newStart, $newEnd) {
            $sub = Subscription::where('id', $subscription->id)->lockForUpdate()->first();

            // Convert trialing → active on first renewal
            $status = $sub->status === 'trialing' ? 'active' : $sub->status;

            $sub->update([
                'status' => $status,
                'current_period_start' => $newStart,
                'current_period_end' => $newEnd,
                'trial_ends_at' => null,
            ]);
        });

        // ADR-286: Notify owner that trial has converted to active
        if ($wasTrialing) {
            $company = $subscription->company;
            $owner = $company?->owner();

            if ($owner) {
                NotificationDispatcher::send(
                    topicKey: 'billing.trial_converted',
                    recipients: [$owner],
                    payload: ['plan_name' => $subscription->plan_key, 'company_name' => $company->name],
                    company: $company,
                    mailNotification: new \App\Notifications\Billing\TrialConverted($subscription),
                );
            }
        }
    }

    /**
     * Cancel subscriptions that are marked cancel_at_period_end and have reached their period end.
     */
    private function processCancellations(bool $dryRun, array &$stats): void
    {
        $toCancel = Subscription::whereIn('status', ['active', 'trialing'])
            ->where('is_current', 1)
            ->where('cancel_at_period_end', true)
            ->where('current_period_end', '<=', now())
            ->with('company')
            ->get();

        if ($toCancel->isEmpty()) {
            return;
        }

        $this->info("Found {$toCancel->count()} subscription(s) marked for cancellation at period end.");

        foreach ($toCancel as $subscription) {
            if ($dryRun) {
                $this->line("  [DRY-RUN] Cancel: company #{$subscription->company_id} — plan={$subscription->plan_key}");
                $stats['cancelled']++;

                continue;
            }

            // ADR-964.1 (B) — never while a spend of this company is in flight or paid but not yet fulfilled (a payment is
            // never abandoned) : the reconciliation settles it first, the next run cancels
            if (\App\Core\Billing\SpendIntents\BillingSpendIntent::where('company_id', $subscription->company_id)
                ->whereIn('status', array_merge(\App\Core\Billing\SpendIntents\BillingSpendIntent::OPEN, ['paid']))->exists()) {
                $stats['skipped']++;
                $this->line("  Cancellation postponed (payment in flight): company #{$subscription->company_id}");

                continue;
            }

            try {
                DB::transaction(function () use ($subscription) {
                    $sub = Subscription::where('id', $subscription->id)->lockForUpdate()->first();

                    if (! $sub || $sub->status === 'cancelled') {
                        return;
                    }

                    \App\Core\Billing\SubscriptionLifecycle::because('end_of_period', fn () => $sub->update([ // ADR-968.2
                        'status' => 'cancelled',
                        'is_current' => null,
                        'cancel_at_period_end' => false,
                    ]));

                    // Deactivate active addons
                    CompanyAddonSubscription::where('company_id', $sub->company_id)
                        ->active()
                        ->update(['deactivated_at' => now()]);

                    // ADR-964.1 (B) — a plan change scheduled or awaiting its payment dies with the subscription
                    \App\Core\Billing\PlanChangeIntent::where('company_id', $sub->company_id)
                        ->whereIn('status', ['scheduled', \App\Core\Billing\ScheduledUpgradeGate::AWAITING])
                        ->update(['status' => 'cancelled']);
                });

                $stats['cancelled']++;
                $this->line("  Cancelled: company #{$subscription->company_id} — {$subscription->plan_key}");

                // P4-a — the contract has ended : its recovery window opens (a failure here is caught up by company-closures:run)
                try {
                    \App\Core\Billing\Closure\ContractClosureService::openFor($subscription->fresh());
                } catch (\Throwable $e) {
                    Log::channel('billing')->error('[billing:renew] closure not opened, left to the daily catch-up', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
                }

                Log::channel('billing')->info('[billing:renew] Subscription cancelled at period end', [
                    'subscription_id' => $subscription->id,
                    'company_id' => $subscription->company_id,
                    'plan_key' => $subscription->plan_key,
                ]);
            } catch (\Throwable $e) {
                $stats['failed']++;
                Log::channel('billing')->error('[billing:renew] Failed to cancel subscription at period end', [
                    'subscription_id' => $subscription->id,
                    'company_id' => $subscription->company_id,
                    'error' => $e->getMessage(),
                ]);
                $this->error("  Failed to cancel: subscription #{$subscription->id} — {$e->getMessage()}");
            }
        }
    }
}
