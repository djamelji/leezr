<?php

namespace App\Core\Billing\Dunning;

use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\PaymentGatewayManager;
use App\Core\Billing\PaymentMethodResolver;
use App\Core\Billing\WalletLedger;
use Illuminate\Support\Facades\Log;

/**
 * Payment retry logic for the dunning engine.
 *
 * Handles provider payments, wallet payments, and split payments.
 * All methods run with specific transaction assumptions documented inline.
 */
class DunningRetryStrategy
{
    /**
     * Attempt provider-first payment with fallback across saved payment methods.
     *
     * Runs OUTSIDE DB::transaction to avoid holding row locks during API calls.
     * Returns 'provider_attempted' if any method accepted the charge.
     * Returns null if all methods fail → caller falls back to wallet.
     */
    /** @param ?string $attempt ADR-962.52 — attempt identity ; null = the scheduled one (dunning:{retry_count}) */
    public static function attemptProviderPayment(Invoice $invoice, ?string $attempt = null): ?string
    {
        if ($invoice->amount_due <= 0) {
            return null;
        }

        // ADR-336: Resolve payment methods from company profiles (provider-agnostic)
        $methods = PaymentMethodResolver::resolveForCompany($invoice->company);

        if ($methods->isEmpty()) {
            // No saved methods — try subscription provider's default customer charge
            $subscription = $invoice->subscription;

            if (! $subscription || ! $subscription->provider || $subscription->provider === 'internal') {
                return null;
            }

            $adapter = PaymentGatewayManager::adapterFor($subscription->provider);

            if (! $adapter) {
                return null;
            }

            // ADR-962.51 (F2e) — the default method is known unusable / barred for this invoice : no bank attempt
            $default = \App\Core\Billing\CompanyPaymentProfile::where('company_id', $invoice->company_id)->where('is_default', true)->first();
            if ($default && ! PaymentMethodHealth::usableFor($default, $invoice->id)) {
                return null;
            }

            try {
                // ADR-962.48 (F2c) — attempt identity = the retry claimed under lock (DunningEngine::retryIfDue)
                $result = $adapter->collectInvoice($invoice, $invoice->company, ['attempt' => $attempt ?? static::attemptId($invoice)]);
                if (($result['status'] ?? null) === 'failed') {
                    PaymentMethodHealth::recordDecline($invoice->company_id, $result['payment_method_id'] ?? $default?->provider_payment_method_id, $invoice->id,
                        $result['code'] ?? null, $result['decline_code'] ?? null, $result['advice_code'] ?? null);
                }

                // processing (SEPA) is not a refusal : the webhook finalizes, like an accepted charge
                if (($result['status'] ?? null) === 'processing') { // ADR-962.53 — in flight : blocks any other collection
                    \App\Core\Billing\PaymentInFlight::record($invoice, $invoice->subscription_id, $subscription->provider, $result['provider_payment_id'] ?? null, (int) ($result['amount'] ?? $invoice->amount_due));
                }

                return in_array($result['status'], ['succeeded', 'processing'], true) ? 'provider_attempted' : null;
            } catch (\Throwable) {
                return null;
            }
        }

        // Try each payment method in order (default first), resolve adapter per profile provider_key
        foreach ($methods as $method) {
            if (! $method->provider_payment_method_id) {
                continue;
            }

            // ADR-962.51 (F2e) — skipped, not attempted : no bank call on a method known unusable / barred for this invoice
            if (! PaymentMethodHealth::usableFor($method, $invoice->id)) {
                Log::channel('billing')->info('[billing] payment method skipped — flagged', ['invoice_id' => $invoice->id, 'payment_method_id' => $method->provider_payment_method_id]);

                continue;
            }

            $adapter = PaymentGatewayManager::adapterFor($method->provider_key);

            if (! $adapter) {
                continue;
            }

            Log::channel('billing')->info('[billing] fallback payment method attempt', [
                'invoice_id' => $invoice->id,
                'company_id' => $invoice->company_id,
                'payment_method_id' => $method->provider_payment_method_id,
                'method_key' => $method->method_key,
                'provider_key' => $method->provider_key,
                'is_default' => $method->is_default,
            ]);

            try {
                $result = $adapter->chargeInvoiceWithPaymentMethod(
                    $invoice,
                    $method->provider_payment_method_id,
                    null,
                    $attempt ?? static::attemptId($invoice),
                );

                // ADR-962.48 — processing (SEPA) is not a refusal : never charge the next method on top of it
                if ($result['status'] === 'processing') { // ADR-962.53 — in flight : blocks any other collection
                    \App\Core\Billing\PaymentInFlight::record($invoice, $invoice->subscription_id, $method->provider_key, $result['provider_payment_id'] ?? null, (int) ($result['amount'] ?? $invoice->amount_due));
                }
                if (in_array($result['status'], ['succeeded', 'processing'], true)) {
                    return 'provider_attempted';
                }

                Log::channel('billing')->info('[billing] payment attempt failed', [
                    'invoice_id' => $invoice->id,
                    'payment_method_id' => $method->provider_payment_method_id,
                    'method_key' => $method->method_key,
                    'error' => $result['error'] ?? 'unknown',
                ]);
                PaymentMethodHealth::recordDecline($invoice->company_id, $method->provider_payment_method_id, $invoice->id,
                    $result['code'] ?? null, $result['decline_code'] ?? null, $result['advice_code'] ?? null);
            } catch (\Throwable $e) {
                Log::channel('billing')->info('[billing] payment attempt failed', [
                    'invoice_id' => $invoice->id,
                    'payment_method_id' => $method->provider_payment_method_id,
                    'method_key' => $method->method_key,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null; // All methods failed → wallet fallback
    }

    /**
     * Attempt to pay the invoice using wallet balance (full-coverage).
     * Returns true if fully paid, false otherwise.
     */
    public static function attemptWalletPayment(Invoice $invoice): bool
    {
        $company = $invoice->company;
        $amountDue = $invoice->amount_due;

        if ($amountDue <= 0) {
            return true;
        }

        $walletBalance = WalletLedger::balance($company);

        if ($walletBalance >= $amountDue) {
            WalletLedger::debit(
                company: $company,
                amount: $amountDue,
                sourceType: 'dunning_payment',
                sourceId: $invoice->id,
                description: "Dunning retry payment for invoice {$invoice->number}",
                actorType: 'system',
                idempotencyKey: "dunning-retry-{$invoice->id}-{$invoice->retry_count}",
            );

            return true;
        }

        return false;
    }

    /**
     * ADR-265: Attempt split payment — wallet partial + provider remainder.
     *
     * Runs OUTSIDE transaction to avoid holding row locks during Stripe API calls.
     * Only attempted when wallet has partial balance (0 < balance < amount_due).
     *
     * @return array{wallet_amount: int, provider_payment_id: string, provider_amount: int}|null
     */
    public static function attemptSplitPayment(Invoice $invoice): ?array
    {
        $company = $invoice->company;
        $amountDue = $invoice->amount_due;

        if ($amountDue <= 0) {
            return null;
        }

        $walletBalance = WalletLedger::balance($company);

        // No partial balance, or wallet covers full amount (handled by attemptWalletPayment)
        if ($walletBalance <= 0 || $walletBalance >= $amountDue) {
            return null;
        }

        $remainder = $amountDue - $walletBalance;

        // ADR-336: Resolve payment methods from company profiles (provider-agnostic)
        $methods = PaymentMethodResolver::resolveForCompany($company);

        foreach ($methods as $method) {
            if (! $method->provider_payment_method_id || ! PaymentMethodHealth::usableFor($method, $invoice->id)) {
                continue; // ADR-962.51 (F2e) — never a flagged method
            }

            $adapter = PaymentGatewayManager::adapterFor($method->provider_key);

            if (! $adapter) {
                continue;
            }

            Log::channel('billing')->info('[billing] split payment attempt', [
                'invoice_id' => $invoice->id,
                'company_id' => $company->id,
                'wallet_amount' => $walletBalance,
                'provider_remainder' => $remainder,
                'payment_method_id' => $method->provider_payment_method_id,
                'provider_key' => $method->provider_key,
            ]);

            try {
                $result = $adapter->chargeInvoiceWithPaymentMethod(
                    $invoice,
                    $method->provider_payment_method_id,
                    $remainder,
                    static::attemptId($invoice), // the amount is part of the key : a split remainder is its own operation
                );

                if ($result['status'] === 'succeeded') {
                    return [
                        'wallet_amount' => $walletBalance,
                        'provider_payment_id' => $result['provider_payment_id'],
                        'provider_amount' => $remainder,
                        'provider_key' => $method->provider_key,
                    ];
                }

                Log::channel('billing')->info('[billing] split payment provider failed', [
                    'invoice_id' => $invoice->id,
                    'payment_method_id' => $method->provider_payment_method_id,
                    'error' => $result['error'] ?? 'unknown',
                ]);
            } catch (\Throwable $e) {
                Log::channel('billing')->info('[billing] split payment provider failed', [
                    'invoice_id' => $invoice->id,
                    'payment_method_id' => $method->provider_payment_method_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null; // All methods failed
    }

    /**
     * ADR-265: Finalize a split payment — debit wallet + record provider payment + mark paid.
     *
     * Called INSIDE transaction with invoice locked.
     * Returns true if split payment finalized, false if wallet debit failed.
     */
    public static function finalizeSplitPayment(Invoice $invoice, array $splitResult, int $newRetryCount): bool
    {
        // Record provider payment first (it already happened — must not lose it)
        $payment = Payment::updateOrCreate(
            ['provider_payment_id' => $splitResult['provider_payment_id']],
            [
                'company_id' => $invoice->company_id,
                'subscription_id' => $invoice->subscription_id,
                'invoice_id' => $invoice->id,
                'amount' => $splitResult['provider_amount'],
                'currency' => $invoice->currency ?? 'EUR',
                'status' => 'succeeded',
                'provider' => $splitResult['provider_key'] ?? $invoice->subscription?->provider ?? 'stripe',
            ],
        );

        // ADR-MF3B-C (P0) — settlement is COMPUTED on the locked invoice, never assumed : the card share received is
        // taken off what is due, the wallet pays at most what is then left (never more than computed outside the lock),
        // and the invoice is « paid » only when nothing is left. wallet_credit_applied grows by exactly what the wallet
        // paid, so the Invoice hook posts the receivable reduction (ADR-969.4) — the card share is posted by the Payment
        // hook. Idempotent : a re-run finds the invoice no longer overdue (DunningEngine guard) and the wallet debit and the
        // Payment carry their own idempotency keys.
        $due = (int) $invoice->amount_due;
        // the webhook may have confirmed the card share first : it already took it off what is due — never twice
        $cardAlreadyCounted = ! $payment->wasRecentlyCreated;
        $remaining = $cardAlreadyCounted ? $due : max(0, $due - (int) $splitResult['provider_amount']);
        $walletPart = min((int) $splitResult['wallet_amount'], $remaining);

        if ($walletPart > 0) {
            try {
                WalletLedger::debit(
                    company: $invoice->company,
                    amount: $walletPart,
                    sourceType: 'dunning_split_payment',
                    sourceId: $invoice->id,
                    description: "Split payment (wallet portion) for invoice {$invoice->number}",
                    actorType: 'system',
                    idempotencyKey: "dunning-split-{$invoice->id}-{$invoice->retry_count}",
                );
            } catch (\Throwable $e) {
                Log::channel('billing')->error('[billing] Split payment wallet debit failed after provider charged', [
                    'invoice_id' => $invoice->id,
                    'wallet_amount' => $walletPart,
                    'provider_amount' => $splitResult['provider_amount'],
                    'provider_payment_id' => $splitResult['provider_payment_id'],
                    'error' => $e->getMessage(),
                ]);

                // the card share IS received : what is due says so ; the invoice stays overdue for admin review
                $invoice->update(['amount_due' => $remaining]);

                return false;
            }
        }

        $remaining -= $walletPart;

        if ($remaining > 0) {
            // not settled (what was due changed between the charge and the lock) : record what was received, never « paid »
            $invoice->update([
                'amount_due' => $remaining,
                'wallet_credit_applied' => (int) $invoice->wallet_credit_applied + $walletPart,
            ]);
            Log::channel('billing')->warning('[billing] Split payment did not settle the invoice', [
                'invoice_id' => $invoice->id, 'due_at_lock' => $due, 'remaining' => $remaining,
            ]);

            return false;
        }

        $invoice->update([
            'status' => 'paid',
            'paid_at' => now(),
            'amount_due' => 0,
            'wallet_credit_applied' => (int) $invoice->wallet_credit_applied + $walletPart,
            'retry_count' => $newRetryCount,
            'next_retry_at' => null,
        ]);

        DunningTransitioner::checkReactivation($invoice->company, $invoice->subscription_id);

        Log::channel('billing')->info('[billing] Split payment succeeded', [
            'invoice_id' => $invoice->id,
            'wallet_amount' => $walletPart,
            'provider_amount' => $splitResult['provider_amount'],
        ]);

        return true;
    }


    /** ADR-962.48 (F2c) — identity of the dunning attempt : the retry_count claimed (and persisted) for this due date. */
    public static function attemptId(\App\Core\Billing\Invoice $invoice): string
    {
        return 'dunning:'.(int) $invoice->retry_count;
    }
}
