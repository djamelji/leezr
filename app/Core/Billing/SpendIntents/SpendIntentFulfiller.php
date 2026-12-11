<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\Payment;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleDependencyResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Billing Lot 6b — THE convergence point of the synchronous return, the webhook and the reconciliation task
 * (docs/bmad/billing-lot6/02-6b-conception.md §3.2-3.3). Idempotent, re-entrant, order-independent.
 *
 *  - the provider payment is re-read SERVER-SIDE and must belong to this intent (metadata), this company, carry the
 *    accepted amount and currency ;
 *  - phase 1 (one transaction, under the spend lock) : the draft is finalised WITHOUT the wallet (the card paid it all),
 *    one Payment per PaymentIntent (ledger), invoice paid, intent `paid` — definitive whatever happens next ;
 *  - phase 2 : the operation through the existing engines, flagged as prepaid (never invoiced again) → `fulfilled` ;
 *    impossible now (suspension, freeze, scope changed, engine refusal) → stays `paid`, audited as an anomaly,
 *    retried by the task — never a new charge ;
 *  - not succeeded : requires_action / processing / failed are mirrored ; NOTHING is released while money may still
 *    arrive — only a CONFIRMED cancellation expires the intent and drops its draft (no number : no numbering gap).
 */
final class SpendIntentFulfiller
{
    public static function sync(BillingSpendIntent $intent, string $source): BillingSpendIntent
    {
        $intent = $intent->fresh();
        if ($intent->status === 'fulfilled' || in_array($intent->status, ['expired', 'cancelled'], true)) {
            return $intent;
        }
        if ($intent->status === 'paid') {
            return self::execute($intent, $source);
        }
        if ($intent->settlement !== 'card' || ! $intent->provider_payment_id) {
            return $intent;
        }

        try {
            $pi = app(StripePaymentAdapter::class)->retrievePaymentIntent($intent->provider_payment_id);
        } catch (\Throwable $e) {
            Log::channel('billing')->warning('[spend-intent] provider read failed', ['spend_intent_id' => $intent->id, 'error' => $e->getMessage()]);
            $intent->update(['status' => 'uncertain']);

            return $intent->fresh();
        }

        $meta = is_object($pi->metadata ?? null) && method_exists($pi->metadata, 'toArray') ? $pi->metadata->toArray() : (array) ($pi->metadata ?? []);
        if (($meta['spend_intent_id'] ?? null) !== (string) $intent->id || ($meta['company_id'] ?? null) !== (string) $intent->company_id) {
            self::anomaly($intent, 'payment_mismatch', ['source' => $source, 'payment_intent' => $pi->id]);

            return $intent->fresh();
        }

        return match ($pi->status) {
            'succeeded' => self::settle($intent, $pi, $source),
            'processing' => tap($intent)->update(['status' => 'processing', 'failure_reason' => null]),
            'requires_action', 'requires_confirmation' => tap($intent)->update(['status' => 'requires_action', 'failure_reason' => null]),
            'requires_payment_method' => tap($intent)->update(['status' => ($pi->last_payment_error ?? null) ? 'failed' : 'awaiting_payment',
                'failure_reason' => ($pi->last_payment_error ?? null) ? (string) ($pi->last_payment_error->code ?? 'payment_failed') : null]),
            'canceled' => self::release($intent, 'expired'),
            default => $intent,
        };
    }

    /**
     * ADR-964.1 / PP2 — the card a spend was paid with (saved by Stripe : setup_future_usage off_session) becomes a payment
     * method of the company, default when it has none : the renewal never asks for it again. Best effort : a failure here
     * never touches the settled payment.
     */
    private static function rememberCard(int $companyId, ?string $paymentMethodId): void
    {
        if (! $paymentMethodId || \App\Core\Billing\CompanyPaymentProfile::where('company_id', $companyId)->where('provider_key', 'stripe')
            ->where('provider_payment_method_id', $paymentMethodId)->exists()) {
            return;
        }
        try {
            $pm = app(StripePaymentAdapter::class)->retrievePaymentMethod($paymentMethodId);
            if (($pm->type ?? null) !== 'card') {
                return;
            }
            $card = $pm->card;
            // the same physical card typed again gets a NEW Stripe id each time : deduplicated by its fingerprint, as the
            // other saving paths do (InvoiceBatchPayService) — never the same card listed twice
            $fingerprint = $card->fingerprint ?? null;
            if ($fingerprint && \App\Core\Billing\CompanyPaymentProfile::where('company_id', $companyId)->where('provider_key', 'stripe')->get()
                ->contains(fn ($p) => ($p->metadata['fingerprint'] ?? null) === $fingerprint)) {
                return;
            }
            $hasDefault = \App\Core\Billing\CompanyPaymentProfile::where('company_id', $companyId)->where('is_default', true)->exists();
            \App\Core\Billing\CompanyPaymentProfile::create([
                'company_id' => $companyId, 'provider_key' => 'stripe', 'provider_payment_method_id' => $paymentMethodId, 'method_key' => 'card',
                'label' => ucfirst($card->brand ?? 'Card').' •••• '.($card->last4 ?? '****'), 'is_default' => ! $hasDefault,
                'metadata' => ['brand' => $card->brand ?? null, 'last4' => $card->last4 ?? null, 'exp_month' => $card->exp_month ?? null,
                    'exp_year' => $card->exp_year ?? null, 'fingerprint' => $card->fingerprint ?? null, 'country' => $card->country ?? null,
                    'funding' => $card->funding ?? null, 'source' => 'spend_intent'],
            ]);
        } catch (\Throwable $e) {
            Log::channel('billing')->warning('[spend-intent] card not remembered', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    private static function settle(BillingSpendIntent $intent, $pi, string $source): BillingSpendIntent
    {
        $received = (int) ($pi->amount_received ?? $pi->amount);
        if ($received !== SpendSplit::cardAmount($intent) || strtoupper((string) $pi->currency) !== strtoupper($intent->currency)) {
            // money taken on a different amount : never activated silently — Platform reconciliation (Lot 5c)
            self::anomaly($intent, 'amount_mismatch', ['received' => $received, 'currency' => $pi->currency, 'payment_intent' => $pi->id]);

            return $intent->fresh();
        }

        $company = Company::findOrFail($intent->company_id);
        $settledHere = DeferredPaymentPolicy::spendLock($company, function () use ($intent, $pi, $received) {
            return DB::transaction(function () use ($intent, $pi, $received) {
                $locked = BillingSpendIntent::whereKey($intent->id)->lockForUpdate()->first();
                if (in_array($locked->status, ['paid', 'fulfilled'], true)) {
                    return false; // webhook and synchronous return raced : settled once (and journalled once)
                }
                $draft = Invoice::whereKey($locked->draft_invoice_id)->lockForUpdate()->firstOrFail();
                $invoice = $draft->isFinalized() ? $draft : InvoiceIssuer::finalize($draft, suppressExternalSideEffects: true, applyWallet: false);
                Payment::updateOrCreate(['provider_payment_id' => $pi->id], [
                    'invoice_id' => $invoice->id, 'company_id' => $locked->company_id, 'subscription_id' => $invoice->subscription_id,
                    'amount' => $received, 'currency' => $invoice->currency, 'status' => 'succeeded', 'provider' => 'stripe',
                    'metadata' => ['spend_intent_id' => $locked->id],
                ]);
                // ADR-964.2 — the wallet part reserved at acceptance is the invoice's wallet credit (same shape as a renewal
                // paid wallet-first, then by card) : one invoice, two settlements, reconciled
                $invoice->update(['status' => 'paid', 'paid_at' => now(), 'amount_due' => 0, 'provider_payment_id' => $pi->id,
                    'wallet_credit_applied' => (int) $locked->wallet_amount]);
                SpendSplit::attachToInvoice($locked, $invoice->id);
                $locked->update(['status' => 'paid', 'paid_at' => now(), 'invoice_id' => $invoice->id, 'failure_reason' => null]);
                DB::afterCommit(fn () => InvoiceIssuer::dispatchFinalizedEffects($invoice->fresh()));

                return true;
            });
        });
        if ($settledHere) {
            app(AuditLogger::class)->logCompany($intent->company_id, 'billing.spend_intent_paid', 'spend_intent', (string) $intent->id, [
                'metadata' => ['source' => $source, 'amount_ttc' => $received, 'payment_intent' => $pi->id],
            ]);
            self::rememberCard((int) $intent->company_id, is_string($pi->payment_method ?? null) ? $pi->payment_method : ($pi->payment_method->id ?? null));
        }

        return self::execute($intent->fresh(), $source);
    }

    /**
     * A standard activation the WALLET settles (6a decision `wallet`) : through an intent too, so the wallet is
     * consumed BEFORE the activation — if a concurrent finalisation took it meanwhile, nothing is activated (closes the
     * 6a reserve : never an open invoice for a spend whose deferral was not authorised). Call under the spend lock.
     */
    public static function settleByWallet(Company $company, array $quote, ?int $userId): BillingSpendIntent
    {
        $intent = DB::transaction(function () use ($company, $quote, $userId) {
            $intent = SpendIntentService::persist($company, $quote, 'wallet', $userId);
            $invoice = InvoiceIssuer::finalize(Invoice::findOrFail($intent->draft_invoice_id), suppressExternalSideEffects: true);
            if ((int) $invoice->amount_due > 0) {
                throw new SpendIntentRefused('wallet_insufficient', 422); // rolls back the intent, the invoice and the debit
            }
            $intent->update(['status' => 'paid', 'paid_at' => now(), 'invoice_id' => $invoice->id]);
            DB::afterCommit(fn () => InvoiceIssuer::dispatchFinalizedEffects($invoice->fresh()));

            return $intent;
        });

        return self::execute($intent, 'wallet');
    }

    /** Phase 2 — the operation, prepaid. Public for the wallet settlement of a standard activation. */
    public static function execute(BillingSpendIntent $intent, string $source): BillingSpendIntent
    {
        $company = Company::findOrFail($intent->company_id);

        return DeferredPaymentPolicy::spendLock($company, function () use ($intent, $company, $source) {
            // LOCKING read : the caller may run in a transaction whose REPEATABLE READ snapshot predates the lock (the
            // payment webhook does) — a plain read would see 'paid' after the other path fulfilled it and activate twice
            $intent = BillingSpendIntent::whereKey($intent->id)->lockForUpdate()->first();
            if ($intent->status !== 'paid') {
                return $intent;
            }
            $company = Company::whereKey($company->id)->firstOrFail();
            if ($company->status === 'suspended' || $company->financial_freeze) {
                return self::anomaly($intent, $company->status === 'suspended' ? 'company_suspended' : 'financial_freeze', ['source' => $source], keepRetrying: true);
            }
            if ($intent->kind === 'subscription_period') {
                return self::executeSubscriptionPeriod($intent, $company, $source);
            }
            if ($intent->kind === 'plan_change') {
                return self::executePlanChange($intent, $company, $source);
            }

            $requested = $intent->payload['module_key'];
            $prepaid = $intent->payload['modules'];
            $needed = array_diff(ModuleDependencyResolver::resolve([$requested])['all'],
                CompanyModule::where('company_id', $company->id)->where('is_enabled_for_company', true)->pluck('module_key')->all());
            if (array_diff($needed, $prepaid) !== []) {
                // a module to activate that the accepted quote did not cover : never activated on an unpaid charge
                return self::anomaly($intent, 'scope_changed', ['missing' => array_values(array_diff($needed, $prepaid))]);
            }

            // already active : by THIS intent (a crash after the activation, before its status) — proven by the EXPLICIT link
            // its add-on record carries — or by ANOTHER path : then this payment is NOT honoured silently (Platform reconciliation)
            if (CompanyModule::where('company_id', $company->id)->where('module_key', $requested)->where('is_enabled_for_company', true)->exists()) {
                $ours = \App\Core\Billing\CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', $requested)
                    ->where('spend_intent_id', $intent->id)->whereNull('deactivated_at')->exists();
                if (! $ours) {
                    return self::anomaly($intent, 'already_active', ['module' => $requested]);
                }

                return self::fulfilled($intent, $company, [$requested], $source);
            }

            AddonBillingListener::$prepaidBy = array_fill_keys($prepaid, $intent->id);
            try {
                $result = ModuleActivationEngine::enable($company, $requested);
            } finally {
                AddonBillingListener::$prepaidBy = [];
            }
            if (! ($result['success'] ?? false)) {
                return self::anomaly($intent, 'activation_refused', ['engine' => $result['data'] ?? null], keepRetrying: true);
            }

            return self::fulfilled($intent, $company, $result['data']['activated'] ?? [$requested], $source);
        });
    }

    /**
     * Lot 6b step 3 — the prepaid plan change : the SAME subscription must still be current, on the accepted starting
     * offer, interval and PERIOD (a renewal in between would make the accepted proration wrong) ; otherwise nothing is
     * changed and Platform reconciles. Then PlanChangeExecutor applies the ACCEPTED proration on the prepaid invoice :
     * no second proration invoice, no automatic charge. Call under the spend lock.
     */
    private static function executePlanChange(BillingSpendIntent $intent, Company $company, string $source): BillingSpendIntent
    {
        $p = $intent->payload;
        // executed by THIS intent already (a crash after the change, before its status) : proven by its idempotency key
        $done = \App\Core\Billing\PlanChangeIntent::where('idempotency_key', 'spend-intent:'.$intent->id)->where('status', 'executed')->first();
        if ($done) {
            $intent->update(['result' => array_merge($intent->result ?? [], ['plan_change_intent_id' => $done->id])]);

            return self::fulfilled($intent, $company, [], $source);
        }
        $sub = \App\Core\Billing\Subscription::whereKey($p['subscription_id'])->lockForUpdate()->first();
        $samePeriod = $sub && $sub->current_period_start?->toIso8601String() === $p['period_start'] && $sub->current_period_end?->toIso8601String() === $p['period_end'];
        $executorSub = \App\Core\Billing\Subscription::where('company_id', $company->id)->whereIn('status', ['active', 'trialing'])->latest()->value('id');
        if (! $sub || $executorSub !== $sub->id || ! in_array($sub->status, ['active', 'trialing'], true)
            || $sub->plan_key !== $p['from_plan_key'] || ($sub->interval ?? 'monthly') !== $p['from_interval'] || ! $samePeriod) {
            $already = $sub && $sub->plan_key === $p['to_plan_key'] && ($sub->interval ?? 'monthly') === $p['to_interval'];

            return self::anomaly($intent, $already ? 'already_active' : 'subscription_changed', ['subscription_id' => $p['subscription_id']]);
        }

        try {
            $change = \App\Core\Billing\PlanChangeExecutor::schedule(company: $company, toPlanKey: $p['to_plan_key'], toInterval: $p['to_interval'],
                timing: 'immediate', idempotencyKey: 'spend-intent:'.$intent->id, prepaidInvoiceId: $intent->invoice_id, acceptedProration: $p['proration']);
        } catch (\RuntimeException $e) {
            return self::anomaly($intent, 'plan_change_refused', ['error' => $e->getMessage()], keepRetrying: true);
        }
        $intent->update(['result' => array_merge($intent->result ?? [], ['plan_change_intent_id' => $change->id])]);
        \App\Core\Billing\ScheduledUpgradeGate::settled($company, $p['to_plan_key'], $p['to_interval']); // ADR-964.1 (D)

        return self::fulfilled($intent, $company, [], $source);
    }

    /**
     * Lot 6b step 2 — the prepaid first period : the SAME subscription must still be the current one, awaiting its
     * payment, on the accepted plan and interval ; otherwise nothing is activated (never another subscription on this
     * payment) and Platform reconciles. It becomes active on the ACCEPTED period — the one invoiced — and the company's
     * plan follows. Call under the spend lock.
     */
    private static function executeSubscriptionPeriod(BillingSpendIntent $intent, Company $company, string $source): BillingSpendIntent
    {
        $p = $intent->payload;

        return DB::transaction(function () use ($intent, $company, $source, $p) {
            $sub = \App\Core\Billing\Subscription::whereKey($p['subscription_id'])->lockForUpdate()->first();
            if (! $sub || (int) $sub->is_current !== 1 || $sub->plan_key !== $p['plan_key'] || $sub->interval !== $p['interval']) {
                return self::anomaly($intent, 'subscription_changed', ['subscription_id' => $p['subscription_id']]);
            }
            if ($sub->status !== 'pending_payment') {
                // active by another path meanwhile : this payment is not honoured silently
                return self::anomaly($intent, 'already_active', ['subscription_id' => $sub->id, 'subscription_status' => $sub->status]);
            }
            $sub->update(['status' => 'active', 'current_period_start' => \Carbon\CarbonImmutable::parse($p['period_start']),
                'current_period_end' => \Carbon\CarbonImmutable::parse($p['period_end'])]);
            $company->update(['plan_key' => $p['plan_key']]);
            if ($intent->invoice_id && $invoice = \App\Core\Billing\Invoice::find($intent->invoice_id)) {
                \App\Core\Billing\FirstPeriodSettlement::consumeCoupon($invoice, $sub); // ADR-964.1 — counted like a renewal's
            }

            return self::fulfilled($intent, $company, [], $source);
        });
    }

    /**
     * Payment date ≠ date the service is made available : both are kept ; an activation delayed beyond one hour after the
     * payment is raised to Platform (the company paid for a period it did not have — Lot 5c regularisation).
     */
    private static function fulfilled(BillingSpendIntent $intent, Company $company, array $activated, string $source): BillingSpendIntent
    {
        $delay = (int) $intent->paid_at?->diffInMinutes(now());
        $intent->update(['status' => 'fulfilled', 'fulfilled_at' => now(), 'failure_reason' => null,
            'result' => array_merge($intent->result ?? [], ['activated' => array_values($activated), 'delay_minutes' => $delay])]);
        app(AuditLogger::class)->logCompany($company->id, 'billing.spend_intent_fulfilled', 'spend_intent', (string) $intent->id, [
            'metadata' => ['source' => $source, 'kind' => $intent->kind, 'module' => $intent->payload['module_key'] ?? null,
                'subscription_id' => $intent->payload['subscription_id'] ?? null, 'invoice_id' => $intent->invoice_id, 'delay_minutes' => $delay],
        ]);
        if ($delay > 60) {
            app(AuditLogger::class)->logPlatform('billing.spend_intent_late_fulfilment', 'spend_intent', (string) $intent->id, [
                'actorType' => 'system', 'severity' => 'warning',
                'metadata' => ['company_id' => $company->id, 'paid_at' => $intent->paid_at?->toIso8601String(), 'delay_minutes' => $delay],
            ]);
        }

        return $intent->fresh();
    }

    /**
     * ADR-964.2 — the customer gives up the payment (closes the payment window). Only a spend on which NO money can be
     * moving is abandoned : awaiting its card, refused, or waiting for an authentication. The provider payment is
     * cancelled, then the provider's answer decides (sync) : `canceled` confirmed → released (draft dropped, wallet part
     * given back) ; succeeded meanwhile → honoured. Processing, uncertain, paid or settled : nothing is touched.
     * Idempotent (an intent already released stays as it is). The quote expiry remains the safety net.
     */
    public static function abandon(BillingSpendIntent $intent): BillingSpendIntent
    {
        $intent = self::sync($intent, 'abandon');
        if (! in_array($intent->status, ['awaiting_payment', 'failed', 'requires_action'], true)) {
            return $intent;
        }
        if (! $intent->provider_payment_id) {
            return self::release($intent, 'cancelled');
        }
        try {
            app(StripePaymentAdapter::class)->cancelPaymentIntent($intent->provider_payment_id);
        } catch (\Throwable $e) {
            // refused (already succeeding / processing) or unreachable : the re-read below decides, nothing released blindly
            Log::channel('billing')->info('[spend-intent] abandon : provider cancellation refused', ['spend_intent_id' => $intent->id, 'error' => $e->getMessage()]);
        }

        return self::sync($intent, 'abandon');
    }

    /** The provider payment is CONFIRMED cancelled (never on a mere quote expiry) : the draft goes, nothing was taken. */
    public static function release(BillingSpendIntent $intent, string $status): BillingSpendIntent
    {
        DB::transaction(function () use ($intent, $status) {
            $locked = BillingSpendIntent::whereKey($intent->id)->lockForUpdate()->first();
            if (! $locked->isOpen()) {
                return;
            }
            $draft = $locked->draft_invoice_id ? Invoice::find($locked->draft_invoice_id) : null;
            $locked->update(['status' => $status, 'draft_invoice_id' => null]);
            SpendSplit::giveBack($locked); // ADR-964.2 — nothing was taken by the card : the reserved wallet part comes back
            if ($draft && ! $draft->isFinalized()) {
                $draft->lines()->delete();
                $draft->delete();
            }
        });

        return $intent->fresh();
    }

    private static function anomaly(BillingSpendIntent $intent, string $reason, array $data = [], bool $keepRetrying = false): BillingSpendIntent
    {
        $intent->update(['failure_reason' => $reason, 'result' => array_merge($intent->result ?? [], ['anomaly' => $reason] + $data)]);
        app(AuditLogger::class)->logPlatform('billing.spend_intent_anomaly', 'spend_intent', (string) $intent->id, [
            'actorType' => 'system', 'severity' => 'critical',
            'metadata' => ['company_id' => $intent->company_id, 'status' => $intent->status, 'reason' => $reason, 'retrying' => $keepRetrying] + $data,
        ]);

        return $intent->fresh();
    }
}
