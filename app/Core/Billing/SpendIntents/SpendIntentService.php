<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\PaymentGatewayManager;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Billing Lot 6b — acceptance of a new spend settled IMMEDIATELY (docs/bmad/billing-lot6/02-6b-conception.md §3.2).
 *
 * Under the company's spend lock : the quote is re-computed canonically and must be the accepted one (else 409
 * quote_changed) ; the intent and its draft invoice (frozen lines, no number) are persisted in ONE transaction ; only
 * then, outside any transaction, the provider payment is created (idempotency key = the intent). A double click finds the
 * open intent of the same quote and returns it (same PaymentIntent). Absolute blocks still apply.
 */
final class SpendIntentService
{
    public static function immediateSettlementAvailable(): bool
    {
        return app(PaymentGatewayManager::class)->getDefaultDriver() === 'stripe';
    }

    /** @return array{intent: BillingSpendIntent, client_secret: ?string, publishable_key: ?string} */
    public static function acceptModuleActivation(Company $company, string $moduleKey, string $quoteHash, ?int $userId): array
    {
        return DeferredPaymentPolicy::spendLock($company, function () use ($company, $moduleKey, $quoteHash, $userId) {
            $company = Company::whereKey($company->id)->firstOrFail();
            // COM-FIX-01 (CF2) — the commercial authority first : a module that cannot be sold is never paid for
            if (($sale = \App\Core\Modules\ModuleCommercialPolicy::saleRefusal($company, $moduleKey)) !== null) {
                throw new SpendIntentRefused($sale['reason'], 422, ['missing' => [$sale['module']]]);
            }
            $quote = ModuleSpendQuote::for($company, $moduleKey);
            if ($quote === null) {
                throw new SpendIntentRefused('nothing_to_settle', 409);
            }
            if (! hash_equals($quote['hash'], $quoteHash)) {
                throw new SpendIntentRefused('quote_changed', 409, ['quote' => $quote]); // never a silent different amount
            }

            $decision = DeferredPaymentPolicy::evaluate($company, $quote['total']);
            if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
                throw new SpendIntentRefused($decision['reason'], 422);
            }
            if ($decision['allowed']) {
                // deferred or covered by the wallet : the standard activation handles it (under the same rules)
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => $decision['settlement']]);
            }
            if (! self::immediateSettlementAvailable()) {
                throw new SpendIntentRefused('immediate_settlement_unavailable', 422);
            }
            if ((int) ($quote['card_amount'] ?? $quote['total']) <= 0) {
                // the wallet (with what this spend already reserved) now covers it all : the wallet settlement applies
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => 'wallet']);
            }

            $intent = BillingSpendIntent::where('company_id', $company->id)->where('kind', 'module_activation')
                ->where('quote_hash', $quote['hash'])->whereIn('status', ['awaiting_payment', 'requires_action', 'failed'])
                ->where('expires_at', '>', now())->latest('id')->first()
                ?? (self::clearOtherSpendsFor($company, 'module_activation', 'module_key', $moduleKey, $quote['hash']) ?? self::persist($company, $quote, 'card', $userId));

            return self::withProviderPayment($company, $intent);
        });
    }

    /**
     * Lot 6b step 2 — immediate card settlement of the first period of the current `pending_payment` subscription. Same
     * acceptance rules as a module : canonical re-pricing under the lock, 6a decision first (deferred / wallet → the
     * standard checkout applies), one payable spend per subscription, intent + draft BEFORE the provider call.
     *
     * @return array{intent: BillingSpendIntent, client_secret: ?string, publishable_key: ?string}
     */
    public static function acceptSubscriptionPeriod(Company $company, string $quoteHash, ?int $userId): array
    {
        return DeferredPaymentPolicy::spendLock($company, function () use ($company, $quoteHash, $userId) {
            $company = Company::whereKey($company->id)->firstOrFail();
            $quote = SubscriptionSpendQuote::for($company);
            if ($quote === null) {
                throw new SpendIntentRefused('nothing_to_settle', 409);
            }
            if (! hash_equals($quote['hash'], $quoteHash)) {
                throw new SpendIntentRefused('quote_changed', 409, ['quote' => $quote]);
            }
            $decision = DeferredPaymentPolicy::evaluate($company, $quote['total']);
            if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
                throw new SpendIntentRefused($decision['reason'], 422);
            }
            if ($decision['allowed']) {
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => $decision['settlement']]);
            }
            if (! self::immediateSettlementAvailable()) {
                throw new SpendIntentRefused('immediate_settlement_unavailable', 422);
            }
            if ((int) ($quote['card_amount'] ?? $quote['total']) <= 0) {
                // the wallet (with what this spend already reserved) now covers it all : the wallet settlement applies
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => 'wallet']);
            }

            $intent = BillingSpendIntent::where('company_id', $company->id)->where('kind', 'subscription_period')
                ->where('quote_hash', $quote['hash'])->whereIn('status', ['awaiting_payment', 'requires_action', 'failed'])
                ->where('expires_at', '>', now())->latest('id')->first()
                ?? (self::clearOtherSpendsFor($company, 'subscription_period', 'subscription_id', $quote['subscription_id'], $quote['hash'])
                    ?? self::persist($company, $quote, 'card', $userId));

            return self::withProviderPayment($company, $intent);
        });
    }

    /** ADR-964.1 (D) — the company's held scheduled upgrade to this target : paid and applied now (timing forced immediate). */
    public static function isAwaitingChange(Company $company, string $toPlanKey, string $toInterval): bool
    {
        $held = \App\Core\Billing\ScheduledUpgradeGate::awaiting($company);

        return $held !== null && $held->to_plan_key === $toPlanKey && $held->interval_to === $toInterval;
    }

    /**
     * Lot 6b step 3 — immediate card settlement of an IMMEDIATE paid plan change. The current offer and its rights stay
     * until the payment is confirmed ; the change is executed by PlanChangeExecutor on the prepaid invoice.
     *
     * @return array{intent: BillingSpendIntent, client_secret: ?string, publishable_key: ?string}
     */
    public static function acceptPlanChange(Company $company, string $toPlanKey, string $toInterval, string $quoteHash, ?int $userId): array
    {
        return DeferredPaymentPolicy::spendLock($company, function () use ($company, $toPlanKey, $toInterval, $quoteHash, $userId) {
            $company = Company::whereKey($company->id)->firstOrFail();
            $quote = PlanChangeSpendQuote::for($company, $toPlanKey, $toInterval, self::isAwaitingChange($company, $toPlanKey, $toInterval));
            if ($quote === null) {
                throw new SpendIntentRefused('nothing_to_settle', 409);
            }
            if (! hash_equals($quote['hash'], $quoteHash)) {
                throw new SpendIntentRefused('quote_changed', 409, ['quote' => $quote]);
            }
            $decision = DeferredPaymentPolicy::evaluate($company, $quote['total']);
            if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
                throw new SpendIntentRefused($decision['reason'], 422);
            }
            if ($decision['allowed']) {
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => $decision['settlement']]);
            }
            if (! self::immediateSettlementAvailable()) {
                throw new SpendIntentRefused('immediate_settlement_unavailable', 422);
            }
            if ((int) ($quote['card_amount'] ?? $quote['total']) <= 0) {
                // the wallet (with what this spend already reserved) now covers it all : the wallet settlement applies
                throw new SpendIntentRefused('immediate_settlement_not_needed', 409, ['settlement' => 'wallet']);
            }

            $intent = BillingSpendIntent::where('company_id', $company->id)->where('kind', 'plan_change')
                ->where('quote_hash', $quote['hash'])->whereIn('status', ['awaiting_payment', 'requires_action', 'failed'])
                ->where('expires_at', '>', now())->latest('id')->first()
                ?? (self::clearOtherSpendsFor($company, 'plan_change', 'subscription_id', $quote['subscription_id'], $quote['hash'])
                    ?? self::persist($company, $quote, 'card', $userId));

            return self::withProviderPayment($company, $intent);
        });
    }

    /**
     * Before a subscription awaiting its payment is REPLACED (another checkout, under the spend lock) : its open
     * first-period spends are cancelled at the provider and released ; if money may be moving on one of them, the
     * replacement is refused (SpendIntentRefused 409) — never a payment for a subscription that no longer exists.
     */
    public static function releaseSubscriptionSpends(Company $company, int $subscriptionId): void
    {
        self::clearOtherSpendsFor($company, 'subscription_period', 'subscription_id', $subscriptionId, '');
    }

    /**
     * ONE payable spend per module at a time : another intent for the same module (other quote, e.g. a price changed)
     * is first CANCELLED at the provider and released ; if money may be moving on it (processing, authentication,
     * paid, or a cancellation the provider refuses), the new acceptance is refused — never two payments for one right.
     */
    private static function clearOtherSpendsFor(Company $company, string $kind, string $payloadKey, string|int $value, string $hash): null
    {
        $others = BillingSpendIntent::where('company_id', $company->id)->where('kind', $kind)
            ->where('payload->'.$payloadKey, $value)->where('quote_hash', '!=', $hash)
            ->whereIn('status', array_merge(BillingSpendIntent::OPEN, ['paid']))->get();
        foreach ($others as $other) {
            $other = SpendIntentFulfiller::sync($other, 'accept');
            if (in_array($other->status, ['awaiting_payment', 'failed', 'uncertain'], true) && $other->provider_payment_id) {
                try {
                    app(StripePaymentAdapter::class)->cancelPaymentIntent($other->provider_payment_id);
                } catch (\Throwable) {
                    // the provider refused (already succeeding / processing) : re-read below decides
                }
                $other = SpendIntentFulfiller::sync($other, 'accept');
            } elseif (in_array($other->status, ['awaiting_payment', 'failed'], true)) {
                $other = SpendIntentFulfiller::release($other, 'cancelled'); // no provider payment was handed out
            }
            if ($other->isOpen() || $other->status === 'paid') {
                throw new SpendIntentRefused('spend_already_in_progress', 409, ['intent' => $other->toClient()]);
            }
        }

        return null;
    }

    /**
     * The intent and its draft invoice, in one transaction, BEFORE any provider call. Public for the wallet settlement
     * of a standard activation (settlement 'wallet').
     */
    public static function persist(Company $company, array $quote, string $settlement, ?int $userId): BillingSpendIntent
    {
        if (($quote['kind'] ?? 'module_activation') === 'subscription_period') {
            return self::persistSubscriptionPeriod($company, $quote, $settlement, $userId);
        }
        if (($quote['kind'] ?? 'module_activation') === 'plan_change') {
            return self::persistPlanChange($company, $quote, $settlement, $userId);
        }

        return DB::transaction(function () use ($company, $quote, $settlement, $userId) {
            $subscription = Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
            [$from, $to] = [min(array_column($quote['lines'], 'period_start')), max(array_column($quote['lines'], 'period_end'))];
            // same document structure as the historical activation (AddonBillingListener, ADR-328 S1) : an ANNEXE of the
            // current period's main invoice when there is one, otherwise a standalone invoice
            $main = $subscription ? \App\Core\Billing\Invoice::where('subscription_id', $subscription->id)->whereNull('parent_invoice_id')
                ->whereNotNull('finalized_at')->where('period_start', '<=', now())->where('period_end', '>=', now())->latest('finalized_at')->first() : null;
            $draft = $main ? InvoiceIssuer::createAnnexeDraft($main, $company, $from, $to) : InvoiceIssuer::createDraft($company, $subscription?->id, $from, $to);
            foreach ($quote['lines'] as $line) {
                InvoiceIssuer::addLine($draft, 'addon', $line['description'], $line['unit_amount'] ?? $line['amount'], $line['quantity'] ?? 1, moduleKey: $line['module_key'],
                    periodStart: $line['period_start'], periodEnd: $line['period_end'], metadata: $line['metadata'] ?? null); // BILL-SEAT-01 : seats readable
            }

            $intent = BillingSpendIntent::create([
                'company_id' => $company->id, 'kind' => 'module_activation',
                'payload' => ['module_key' => $quote['module_key'], 'modules' => $quote['modules']],
                'quote' => collect($quote)->except('hash')->all(), 'quote_hash' => $quote['hash'],
                'amount_ttc' => $quote['total'], 'wallet_amount' => $settlement === 'card' ? (int) ($quote['wallet_amount'] ?? 0) : 0,
                'currency' => $quote['currency'], 'settlement' => $settlement,
                'status' => 'awaiting_payment', 'draft_invoice_id' => $draft->id,
                'provider' => $settlement === 'card' ? 'stripe' : 'wallet', 'user_id' => $userId,
                'idempotency_key' => 'spend:'.Str::uuid(), 'accepted_at' => now(),
                'expires_at' => now()->addMinutes(BillingSpendIntent::QUOTE_VALIDITY_MINUTES),
            ]);
            SpendSplit::reserve($company, $intent); // ADR-964.2 — the wallet part, debited on the locked wallet, or nothing is created

            return $intent;
        });
    }

    /**
     * The prepaid proration draft : built by PlanChangeExecutor::addProrationLines — the invoice the change itself would
     * issue — and checked against the accepted quote (any difference → a new acceptance, never a different amount).
     */
    private static function persistPlanChange(Company $company, array $quote, string $settlement, ?int $userId): BillingSpendIntent
    {
        return DB::transaction(function () use ($company, $quote, $settlement, $userId) {
            $sub = Subscription::findOrFail($quote['subscription_id']);
            $draft = InvoiceIssuer::createDraft($company, $sub->id, $sub->current_period_start?->toDateString(), $sub->current_period_end?->toDateString());
            \App\Core\Billing\PlanChangeExecutor::addProrationLines($draft, $company, $sub, $quote['from_plan_key'], $quote['to_plan_key'], $quote['proration']);
            $subtotal = (int) $draft->lines()->sum('amount');
            $tax = \App\Core\Billing\TaxResolver::compute($subtotal, (int) $draft->tax_rate_bps);
            $total = ($quote['tax_mode'] === 'inclusive') ? $subtotal : $subtotal + $tax;
            if ($total !== (int) $quote['total']) {
                throw new SpendIntentRefused('quote_changed', 409); // rolls the draft back
            }

            $intent = BillingSpendIntent::create([
                'company_id' => $company->id, 'kind' => 'plan_change',
                'payload' => ['subscription_id' => $sub->id, 'from_plan_key' => $quote['from_plan_key'], 'from_interval' => $quote['from_interval'],
                    'to_plan_key' => $quote['to_plan_key'], 'to_interval' => $quote['to_interval'],
                    'period_start' => $quote['period_start'], 'period_end' => $quote['period_end'], 'proration' => $quote['proration']],
                'quote' => collect($quote)->except('hash')->all(), 'quote_hash' => $quote['hash'],
                'amount_ttc' => $quote['total'], 'wallet_amount' => $settlement === 'card' ? (int) ($quote['wallet_amount'] ?? 0) : 0,
                'currency' => $quote['currency'], 'settlement' => $settlement,
                'status' => 'awaiting_payment', 'draft_invoice_id' => $draft->id,
                'provider' => $settlement === 'card' ? 'stripe' : 'wallet', 'user_id' => $userId,
                'idempotency_key' => 'spend:'.Str::uuid(), 'accepted_at' => now(),
                'expires_at' => now()->addMinutes(BillingSpendIntent::QUOTE_VALIDITY_MINUTES),
            ]);
            SpendSplit::reserve($company, $intent); // ADR-964.2 — the wallet part, debited on the locked wallet, or nothing is created

            return $intent;
        });
    }

    /** The first-period draft (the subscription's invoice of the ACCEPTED period, no number) and its intent. */
    private static function persistSubscriptionPeriod(Company $company, array $quote, string $settlement, ?int $userId): BillingSpendIntent
    {
        return DB::transaction(function () use ($company, $quote, $settlement, $userId) {
            $start = \Carbon\CarbonImmutable::parse($quote['period_start']);
            $end = \Carbon\CarbonImmutable::parse($quote['period_end']);
            $draft = InvoiceIssuer::createDraft($company, $quote['subscription_id'], $start->toDateString(), $end->toDateString());
            foreach ($quote['lines'] as $line) {
                InvoiceIssuer::addLine($draft, $line['type'], $line['description'], $line['unit_amount'], $line['quantity'],
                    moduleKey: $line['module_key'],
                    periodStart: $line['module_key'] ? $start->toDateString() : null,
                    periodEnd: $line['module_key'] ? $end->toDateString() : null, metadata: $line['metadata']);
            }

            $intent = BillingSpendIntent::create([
                'company_id' => $company->id, 'kind' => 'subscription_period',
                'payload' => ['subscription_id' => $quote['subscription_id'], 'plan_key' => $quote['plan_key'], 'interval' => $quote['interval'],
                    'period_start' => $quote['period_start'], 'period_end' => $quote['period_end']],
                'quote' => collect($quote)->except('hash')->all(), 'quote_hash' => $quote['hash'],
                'amount_ttc' => $quote['total'], 'wallet_amount' => $settlement === 'card' ? (int) ($quote['wallet_amount'] ?? 0) : 0,
                'currency' => $quote['currency'], 'settlement' => $settlement,
                'status' => 'awaiting_payment', 'draft_invoice_id' => $draft->id,
                'provider' => $settlement === 'card' ? 'stripe' : 'wallet', 'user_id' => $userId,
                'idempotency_key' => 'spend:'.Str::uuid(), 'accepted_at' => now(),
                'expires_at' => now()->addMinutes(BillingSpendIntent::QUOTE_VALIDITY_MINUTES),
            ]);
            SpendSplit::reserve($company, $intent); // ADR-964.2 — the wallet part, debited on the locked wallet, or nothing is created

            return $intent;
        });
    }

    /** @return array{intent: BillingSpendIntent, client_secret: ?string, publishable_key: ?string} */
    private static function withProviderPayment(Company $company, BillingSpendIntent $intent): array
    {
        $adapter = app(StripePaymentAdapter::class);
        try {
            // idempotent per intent (same metadata → same Stripe idempotency key → the same PaymentIntent on a retry)
            $pi = $adapter->createOnSessionPaymentIntent(SpendSplit::cardAmount($intent), $intent->currency, $company, [
                'type' => 'spend_intent', 'spend_intent_id' => (string) $intent->id, 'company_id' => (string) $company->id,
            ]);
        } catch (\Throwable $e) {
            Log::channel('billing')->error('[spend-intent] provider payment creation failed', ['spend_intent_id' => $intent->id, 'error' => $e->getMessage()]);
            throw new SpendIntentRefused('provider_unavailable', 503, ['intent' => $intent->toClient()]);
        }
        if ($intent->provider_payment_id !== $pi->id) {
            $intent->update(['provider_payment_id' => $pi->id]);
        }

        return ['intent' => $intent->fresh(), 'client_secret' => $pi->client_secret, 'publishable_key' => $adapter->publishableKey()];
    }
}
