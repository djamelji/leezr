<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\PaymentReceived;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-333: Auto-charge an invoice against the company's default payment method.
 *
 * CRITICAL: MUST be called OUTSIDE any DB transaction.
 * Stripe API calls inside a transaction risk charging the provider but rolling back the DB.
 *
 * Pipeline:
 *   1. Guard: invoice must be open with amount_due > 0
 *   2. Guard: skip if SEPA debit already scheduled (deferred collection)
 *   3. Resolve provider adapter from subscription
 *   4. Call adapter->collectInvoice() (Stripe API)
 *   5. On success: record Payment + mark invoice paid (short transaction)
 *   6. On refusal: one Payment row (PaymentIntent id) + DunningTransitioner::markOverdue (ADR-962.48) ;
 *      SCA (requires_action), processing and technical errors stay open
 */
class InvoiceAutoChargeService
{
    /**
     * Attempt immediate payment for a finalized invoice.
     *
     * @return string 'paid'|'scheduled'|'failed'|'requires_action'|'processing'|'skipped'
     */
    public static function attempt(Invoice $invoice, ?Subscription $subscription = null, ?string $paymentMethodId = null, bool $recoveryOnRefusal = true): string
    {
        // ADR-964.5 — ONE automatic collection at a time per invoice (two renewal runs, a renewal and an activation…) :
        // the concurrent attempt neither charges nor records a refusal (it used to tell the customer « paiement échoué »
        // seconds before the other attempt paid). The invoice is read again once the claim is held.
        $lock = \Illuminate\Support\Facades\Cache::lock("billing:autocharge:invoice:{$invoice->id}", 120);
        if (! $lock->get()) {
            Log::channel('billing')->info('[auto-charge] attempt skipped — another collection of this invoice is running', ['invoice_id' => $invoice->id]);

            return 'processing';
        }

        try {
            return static::attemptClaimed($invoice->fresh() ?? $invoice, $subscription, $paymentMethodId, $recoveryOnRefusal);
        } finally {
            $lock->release();
        }
    }

    private static function attemptClaimed(Invoice $invoice, ?Subscription $subscription, ?string $paymentMethodId, bool $recoveryOnRefusal): string
    {
        // Guard: only open invoices with amount_due > 0
        // an explicit method just given by the customer may also settle an invoice a previous refusal left overdue
        if (! in_array($invoice->status, $paymentMethodId ? ['open', 'overdue'] : ['open'], true) || $invoice->amount_due <= 0) {
            return 'skipped';
        }

        // ADR-962.53 — a SEPA payment is already in flight : never a second collection
        if (PaymentInFlight::forInvoice($invoice->id)) {
            return 'processing';
        }

        // Guard: skip if SEPA debit was already scheduled
        $hasScheduledDebit = ScheduledDebit::where('invoice_id', $invoice->id)
            ->pending()
            ->exists();

        if ($hasScheduledDebit) {
            return 'scheduled';
        }

        // Resolve subscription if not provided
        if (! $subscription && $invoice->subscription_id) {
            $subscription = Subscription::find($invoice->subscription_id);
        }

        $company = $invoice->company ?? Company::find($invoice->company_id);

        // ADR-336: Resolve provider from subscription, fallback to company payment profile
        // ADR-964.1 — an explicit method (the one the customer just registered, e.g. at signup) is charged as given
        $provider = $paymentMethodId ? 'stripe' : $subscription?->provider;

        if (! $provider || $provider === 'internal') {
            $defaultProfile = CompanyPaymentProfile::where('company_id', $company->id)
                ->where('is_default', true)
                ->first();

            if (! $defaultProfile) {
                return 'skipped';
            }

            $provider = $defaultProfile->provider_key;
            $paymentMethodId = $defaultProfile->provider_payment_method_id;

            // ADR-962.51 (F2e) — a method known unusable (expired, lost…) or barred for this invoice is never charged :
            // no bank attempt, the invoice enters recovery and the customer is asked for a new method.
            if (! \App\Core\Billing\Dunning\PaymentMethodHealth::usableFor($defaultProfile, $invoice->id)) {
                if ($recoveryOnRefusal) { // ADR-964.5 — same rule as a bank refusal : a deferred invoice waits for its due date
                    \App\Core\Billing\Dunning\DunningTransitioner::markOverdue($invoice, PlatformBillingPolicy::instance());
                }

                return 'failed';
            }
        }

        $adapter = PaymentGatewayManager::adapterFor($provider);

        if (! $adapter) {
            return 'skipped';
        }

        try {
            // ADR-336: Use specific PM when resolved from profile, else default customer charge
            // ADR-962.48 (F2c) — attempt identity « auto » : distinct from every dunning retry (« dunning:N »)
            $result = $paymentMethodId
                ? $adapter->chargeInvoiceWithPaymentMethod($invoice, $paymentMethodId, null, 'auto')
                : $adapter->collectInvoice($invoice, $company, [
                    'auto_charge' => 'true',
                    'subscription_id' => (string) ($subscription->id ?? ''),
                    'attempt' => 'auto',
                ]);

            if ($result['status'] === 'succeeded') {
                \App\Core\Billing\Dunning\PaymentMethodHealth::clearByMethodId($company->id, $paymentMethodId ?? ($result['payment_method_id'] ?? null), 'payment_succeeded');
                DB::transaction(function () use ($invoice, $company, $subscription, $result, $provider) {
                    Payment::updateOrCreate(
                        ['provider_payment_id' => $result['provider_payment_id']],
                        [
                            'company_id' => $company->id,
                            'subscription_id' => $subscription?->id,
                            'invoice_id' => $invoice->id,
                            'amount' => $result['amount'],
                            'currency' => $invoice->currency ?? 'EUR',
                            'status' => 'succeeded',
                            'provider' => $provider,
                        ],
                    );

                    $invoice->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                        'amount_due' => 0,
                    ]);
                });

                // Billing Lot 6 D2 — a collection that succeeds at issuance restores the service through the official
                // bounded reactivation, like the webhook and the wallet paths (it lifts a BILLING suspension only).
                Dunning\DunningTransitioner::checkReactivation($company, $invoice->subscription_id);

                // Notify payment received (outside transaction)
                try {
                    $owner = $company->owner();
                    $freshInvoice = $invoice->fresh();

                    if ($owner) {
                        NotificationDispatcher::send(
                            topicKey: 'billing.payment_received',
                            recipients: [$owner],
                            payload: ['invoice_id' => $freshInvoice->id, 'amount' => $freshInvoice->formatted_total],
                            company: $company,
                            mailNotification: new PaymentReceived($freshInvoice),
                        );
                    }
                } catch (\Throwable $e) {
                    Log::warning('[auto-charge] Failed to send payment notification', [
                        'invoice_id' => $invoice->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                return 'paid';
            }

            $status = $result['status'] ?? 'unknown';

            // ADR-962.48 — still processing (SEPA) : not a failure, the webhook finalizes ; the invoice stays open.
            if ($status === 'processing') {
                PaymentInFlight::record($invoice, $subscription?->id, $provider, $result['provider_payment_id'] ?? null, (int) ($result['amount'] ?? $invoice->amount_due));

                return 'processing';
            }

            // ADR-962.51 (F2e) — what the refusal says about the method (unusable / do not retry for this invoice)
            \App\Core\Billing\Dunning\PaymentMethodHealth::recordDecline($company->id, $paymentMethodId ?? ($result['payment_method_id'] ?? null), $invoice->id,
                $result['code'] ?? null, $result['decline_code'] ?? null, $result['advice_code'] ?? null);

            // ADR-335 / ADR-962.48 (F2b): record the attempt ONCE, under the PaymentIntent id when the provider created one
            static::recordFailedPayment($invoice, $company, $subscription, $provider, $result['error'] ?? $status, $result['provider_payment_id'] ?? null);

            // ADR-962.48 (F2a) — a refused charge enters dunning through the ONE official transition (lock, open-only
            // guard, next_retry_at from the policy, subscription active/trialing → past_due). requires_action (SCA)
            // waits for the customer (no blind retry), a rate limit is retried by the next run : both stay open.
            // a signup refusal (recoveryOnRefusal false) stays open : the customer retries now, no dunning for a company never started
            if ($status === 'failed' && $recoveryOnRefusal) {
                \App\Core\Billing\Dunning\DunningTransitioner::markOverdue($invoice, PlatformBillingPolicy::instance());
            }

            return $status === 'requires_action' ? 'requires_action' : 'failed';
        } catch (\Throwable $e) {
            // ADR-335: Record exception failure
            static::recordFailedPayment($invoice, $company, $subscription, $provider, $e->getMessage());

            Log::warning('[auto-charge] Provider payment failed', [
                'invoice_id' => $invoice->id,
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }

        return 'failed';
    }

    /**
     * ADR-335: Record a failed payment attempt so it's visible on the invoice detail page.
     * Wrapped in try/catch — recording failure must never break the billing flow.
     */
    private static function recordFailedPayment(
        Invoice $invoice,
        Company $company,
        ?Subscription $subscription,
        string $provider,
        string $reason,
        ?string $providerPaymentId = null,
    ): void {
        try {
            $values = [
                'company_id' => $company->id,
                'subscription_id' => $subscription?->id,
                'invoice_id' => $invoice->id,
                'amount' => $invoice->amount_due,
                'currency' => $invoice->currency ?? 'EUR',
                'status' => 'failed',
                'provider' => $provider,
                'metadata' => ['error' => mb_substr($reason, 0, 255)],
            ];

            if ($providerPaymentId) {
                // ADR-962.48 (F2b) — one row per PaymentIntent ; never downgrade a row the webhook already marked succeeded
                $existing = Payment::where('provider_payment_id', $providerPaymentId)->first();
                if ($existing?->status === 'succeeded') {
                    return;
                }
                Payment::updateOrCreate(['provider_payment_id' => $providerPaymentId], $values);

                return;
            }

            Payment::create($values + ['provider_payment_id' => "failed-{$invoice->id}-".now()->timestamp]);
        } catch (\Throwable $e) {
            Log::warning('[auto-charge] Could not record failed payment', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
