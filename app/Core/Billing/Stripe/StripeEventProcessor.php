<?php

namespace App\Core\Billing\Stripe;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\BillingExpectedConfirmation;
use App\Core\Billing\CheckoutSessionActivator;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\CreditNote;
use App\Core\Billing\CreditNoteIssuer;
use App\Core\Billing\DTOs\WebhookHandlingResult;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceBatchPayService;
use App\Core\Billing\LedgerService;
use App\Core\Billing\Payment;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Support\Facades\Log;

/**
 * Processes Stripe webhook events into billing state changes (ADR-138 D3b).
 *
 * Invoice-first: every handler requires a resolved finalized invoice.
 * No Payment row is created without a valid invoice link.
 */
class StripeEventProcessor
{
    private const HANDLED_EVENTS = [
        'checkout.session.completed',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'charge.refunded',
        // ADR-962.97 — a refund's own life cycle (pending → succeeded | failed | canceled)
        'refund.created',
        'refund.updated',
        'refund.failed',
        'charge.refund.updated',
        // ADR-971 — the complete dispute cycle
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
        'charge.dispute.closed',
        'setup_intent.succeeded',
        // billing audit C3 (2026-12-11) — provider-side states of a saved method
        'setup_intent.setup_failed',
        'payment_method.detached',
        'mandate.updated',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function process(array $payload): WebhookHandlingResult
    {
        $eventType = $payload['type'] ?? null;

        Log::channel('billing')->info('Stripe webhook received', [
            'type' => $eventType,
            'id' => $payload['id'] ?? null,
        ]);

        if (! in_array($eventType, self::HANDLED_EVENTS, true)) {
            return new WebhookHandlingResult(handled: false);
        }

        $object = $payload['data']['object'] ?? null;

        if (! $object) {
            return new WebhookHandlingResult(handled: false, error: 'Missing data.object in payload.');
        }

        // ADR-962.56 — one Stripe TEST account serves several Leezr environments (DEV, local clones) : an event is applied
        // only if its Stripe objects belong to THIS environment. Local ids (company_id, invoice_id in metadata) are not
        // proof — another environment may have the same ones. A foreign event is acknowledged and ignored, no write.
        if (! $this->ownedHere($eventType, $object)) {
            Log::channel('billing')->info('Stripe webhook ignored — foreign to this environment', ['type' => $eventType, 'id' => $payload['id'] ?? null]);

            return new WebhookHandlingResult(handled: true, action: 'ignored_foreign_event');
        }

        // ADR-228: Resolve expected confirmation if one matches
        $this->resolveExpectedConfirmation($eventType, $object);

        return match ($eventType) {
            'checkout.session.completed' => $this->handleCheckoutSessionCompleted($object),
            'payment_intent.succeeded' => $this->handlePaymentSucceeded($object),
            'payment_intent.payment_failed' => $this->handlePaymentFailed($object),
            'charge.refunded' => $this->handleChargeRefunded($object),
            'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated' => $this->handleRefundObject($object),
            'charge.dispute.created' => $this->handleDisputeCreated($object, $payload['id'] ?? null, isset($payload['created']) ? (int) $payload['created'] : null),
            'charge.dispute.updated', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated', 'charge.dispute.closed' => $this->handleDisputeEvent($object, $eventType, $payload['id'] ?? null, isset($payload['created']) ? (int) $payload['created'] : null),
            'setup_intent.succeeded' => $this->handleSetupIntentSucceeded($object),
            'setup_intent.setup_failed' => $this->handleSetupIntentFailed($object),
            'payment_method.detached' => $this->handlePaymentMethodDetached($object),
            'mandate.updated' => $this->handleMandateUpdated($object),
        };
    }

    // ── Handlers ─────────────────────────────────────────

    private function handleCheckoutSessionCompleted(array $session): WebhookHandlingResult
    {
        // ADR-229: Delegate to shared activator (triple recovery)
        $result = CheckoutSessionActivator::activateFromStripeSession($session);

        if (! $result->activated && ! $result->idempotent) {
            return new WebhookHandlingResult(handled: false, error: $result->reason);
        }

        $metadata = $session['metadata'] ?? [];
        $subscriptionId = (int) ($metadata['subscription_id'] ?? 0);
        $companyId = (int) ($metadata['company_id'] ?? 0);

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_PAYMENT_SYNCED,
            'subscription',
            (string) $subscriptionId,
            [
                'actorType' => 'system',
                'severity' => 'info',
                'metadata' => [
                    'plan_key' => $metadata['plan_key'] ?? null,
                    'company_id' => $companyId,
                    'action' => $result->reason,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: $result->reason);
    }

    private function handlePaymentSucceeded(array $intent): WebhookHandlingResult
    {
        $intentId = $intent['id'];
        $metadata = $intent['metadata'] ?? [];
        $stripeCustomerId = $intent['customer'] ?? null;

        $companyId = $this->resolveCompanyId($metadata, $stripeCustomerId);
        if (! $companyId) {
            return new WebhookHandlingResult(handled: false, error: 'Cannot resolve company.');
        }

        // Billing Lot 6b — immediate settlement of a new spend : the SAME fulfiller as the synchronous return and the task
        if (($metadata['type'] ?? '') === 'spend_intent') {
            return $this->handleSpendIntent($metadata, $companyId);
        }

        // ADR-258: Batch pay (SEPA async confirmation via webhook)
        if (($metadata['type'] ?? '') === 'invoice_batch_pay') {
            return $this->handleBatchPaySucceeded($intent, $metadata, $companyId);
        }

        $invoice = $this->resolveInvoice($metadata, $companyId);
        if (! $invoice) {
            return new WebhookHandlingResult(handled: false, error: 'Cannot resolve finalized invoice.');
        }

        $amount = $intent['amount_received'] ?? $intent['amount'];
        $currency = strtoupper($intent['currency'] ?? config('billing.default_currency', 'EUR'));
        $subscriptionId = $this->resolveSubscriptionId($invoice, $companyId);

        // ADR-MF3B-C (P0) — a payment counts against what is due ONCE : the first time it becomes « succeeded ». A replayed
        // or re-delivered confirmation of an already succeeded payment never takes it off a second time.
        $firstConfirmation = ! Payment::where('provider_payment_id', $intentId)->where('status', 'succeeded')->exists();

        $payment = Payment::updateOrCreate(
            ['provider_payment_id' => $intentId],
            [
                'company_id' => $companyId,
                'subscription_id' => $subscriptionId,
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'succeeded',
                'provider' => 'stripe',
                'metadata' => [
                    'stripe_customer_id' => $stripeCustomerId,
                    'stripe_payment_method' => $intent['payment_method'] ?? null,
                ],
            ],
        );

        // ADR-962.53 — the SEPA debit in flight for this invoice is settled
        \App\Core\Billing\ScheduledDebit::where('invoice_id', $invoice->id)->where('status', 'processing')
            ->update(['status' => 'collected', 'processed_at' => now(), 'updated_at' => now()]);

        // ADR-962.53 — a late confirmation on an invoice another payment already settled : never silent (a human refunds
        // or credits ; the in-flight guard is there so that it should not happen)
        if ($invoice->status === 'paid' && Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->where('provider_payment_id', '!=', $intentId)->exists()) {
            $this->audit->logPlatform('billing.payment_after_settlement', 'invoice', (string) $invoice->id, [
                'actorType' => 'system', 'severity' => 'critical',
                'metadata' => ['company_id' => $companyId, 'provider_payment_id' => $intentId, 'amount' => $amount],
            ]);
        }

        // Billing audit lot 3 — money collected on a VOID invoice (provider success after the void) : never silent ; the
        // invoice stays void (no reactivation, no second effect) and a human refunds or credits it.
        if ($invoice->status === 'void') {
            $this->audit->logPlatform('billing.payment_after_void', 'invoice', (string) $invoice->id, [
                'actorType' => 'system', 'severity' => 'critical',
                'metadata' => ['company_id' => $companyId, 'provider_payment_id' => $intentId, 'amount' => $amount],
            ]);
        }

        // ADR-MF3B-C (P0) — a payment that does not cover what is due (the card share of a dunning split payment confirmed
        // before the engine finalizes it) is taken off what is due ; the invoice is never « paid » on a partial amount.
        // A replay settles only what was really received : succeeded payments + wallet share cover the invoice total.
        $settles = $firstConfirmation
            ? (int) $amount >= (int) $invoice->amount_due
            : (int) Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->sum('amount') + (int) $invoice->wallet_credit_applied >= (int) $invoice->amount;
        if (in_array($invoice->status, ['open', 'overdue'], true) && ! $settles) {
            if ($firstConfirmation) {
                $invoice->update(['amount_due' => (int) $invoice->amount_due - (int) $amount]);
                $this->audit->logPlatform('billing.partial_payment_received', 'invoice', (string) $invoice->id, [
                    'actorType' => 'system', 'severity' => 'info',
                    'metadata' => ['company_id' => $companyId, 'provider_payment_id' => $intentId, 'amount' => $amount, 'amount_due' => $invoice->amount_due],
                ]);
            }
        }
        // Mark invoice paid (only from open/overdue)
        elseif (in_array($invoice->status, ['open', 'overdue'], true)) {
            $invoice->update([
                'status' => 'paid',
                'paid_at' => now(),
                'amount_due' => 0,
                'next_retry_at' => null, // ADR-962.48 — recovery stops
            ]);

            // ADR-962.48 — a payment collected by the provider (renewal retry, dunning attempt finalized by this webhook)
            // restores the service through the official bounded reactivation, as the wallet path already did :
            // subscription past_due → active when no overdue invoice remains, suspended company → active when nothing is
            // outstanding. Without it a recovered subscription stayed past_due and was never renewed again.
            if ($company = Company::find($companyId)) {
                \App\Core\Billing\Dunning\DunningTransitioner::checkReactivation($company, $invoice->subscription_id);
            }
            \App\Core\Billing\Dunning\PaymentMethodHealth::clearByMethodId($companyId, $intent['payment_method'] ?? null, 'payment_succeeded'); // ADR-962.51
            \App\Core\Billing\FirstPeriodSettlement::activateOnPayment($invoice->fresh()); // ADR-964.1 — registration (SEPA)
        }

        // Ledger: record payment received (ADR-142 D3f)
        try {
            LedgerService::recordPaymentReceived($payment);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[ledger] payment received recording failed', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_PAYMENT_SYNCED,
            'payment',
            (string) $payment->id,
            [
                'actorType' => 'system',
                'severity' => 'info',
                'metadata' => [
                    'provider_payment_id' => $intentId,
                    'invoice_id' => $invoice->id,
                    'amount' => $amount,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'payment_synced');
    }

    private function handlePaymentFailed(array $intent): WebhookHandlingResult
    {
        $intentId = $intent['id'];
        $metadata = $intent['metadata'] ?? [];
        $stripeCustomerId = $intent['customer'] ?? null;

        $companyId = $this->resolveCompanyId($metadata, $stripeCustomerId);
        if (! $companyId) {
            return new WebhookHandlingResult(handled: false, error: 'Cannot resolve company.');
        }

        // Billing Lot 6b — immediate settlement of a new spend : the SAME fulfiller as the synchronous return and the task
        if (($metadata['type'] ?? '') === 'spend_intent') {
            return $this->handleSpendIntent($metadata, $companyId);
        }

        // ADR-258: Batch pay failure (SEPA rejection) — invoices unchanged, dunning handles it
        if (($metadata['type'] ?? '') === 'invoice_batch_pay') {
            return $this->handleBatchPayFailed($intent, $metadata, $companyId);
        }

        $invoice = $this->resolveInvoice($metadata, $companyId);
        if (! $invoice) {
            return new WebhookHandlingResult(handled: false, error: 'Cannot resolve finalized invoice.');
        }

        $amount = $intent['amount'] ?? 0;
        $currency = strtoupper($intent['currency'] ?? config('billing.default_currency', 'EUR'));
        $subscriptionId = $this->resolveSubscriptionId($invoice, $companyId);

        // ADR-962.48 — an out-of-order (late) payment_failed never downgrades a payment already succeeded
        $existingPayment = Payment::where('provider_payment_id', $intentId)->first();
        if ($existingPayment?->status === 'succeeded') {
            return new WebhookHandlingResult(handled: true, action: 'payment_failed_ignored_already_succeeded');
        }

        $payment = Payment::updateOrCreate(
            ['provider_payment_id' => $intentId],
            [
                'company_id' => $companyId,
                'subscription_id' => $subscriptionId,
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'failed',
                'provider' => 'stripe',
                'metadata' => [
                    'stripe_customer_id' => $stripeCustomerId,
                    'failure_code' => $intent['last_payment_error']['code'] ?? null,
                    'failure_message' => $intent['last_payment_error']['message'] ?? null,
                ],
            ],
        );

        // ADR-962.48 (F2a) — the refusal enters dunning through the ONE official transition (row lock, open-only guard —
        // never regresses a paid invoice —, next_retry_at from the policy, subscription active/trialing → past_due).
        // The synchronous path calls the same transition : whichever comes second changes nothing.
        // A charge that needs the customer's authentication (SCA) stays open : no blind retry, the customer pays it.
        $failureCode = $intent['last_payment_error']['code'] ?? null;
        // ADR-962.55 — SEPA : the bank's return reason is on the charge, not in the PaymentIntent error
        $pmId = $intent['payment_method'] ?? ($intent['last_payment_error']['payment_method']['id'] ?? null);
        $isSepa = ($intent['last_payment_error']['payment_method']['type'] ?? null) === 'sepa_debit'
            || ($pmId && \App\Core\Billing\CompanyPaymentProfile::where('provider_payment_method_id', $pmId)->value('method_key') === 'sepa_debit');
        $bankCode = $isSepa ? app(\App\Core\Billing\Adapters\StripePaymentAdapter::class)->chargeFailureCode($intentId) : null;
        if ($bankCode) {
            $payment->update(['metadata' => array_merge($payment->metadata ?? [], ['bank_failure_code' => $bankCode])]);
        }
        // ADR-962.53 — the SEPA debit in flight for this invoice ends as failed (the invoice enters recovery below)
        \App\Core\Billing\ScheduledDebit::where('invoice_id', $invoice->id)->where('status', 'processing')
            ->update(['status' => 'failed', 'failure_reason' => mb_substr((string) ($intent['last_payment_error']['message'] ?? $failureCode ?? 'payment_failed'), 0, 255), 'updated_at' => now()]);
        // ADR-962.51 (F2e) — what the refusal says about the method (idempotent with the synchronous path)
        \App\Core\Billing\Dunning\PaymentMethodHealth::recordDecline($companyId, $pmId, $invoice->id,
            $failureCode, $bankCode ?? ($intent['last_payment_error']['decline_code'] ?? null), $intent['last_payment_error']['advice_code'] ?? null);
        if ($failureCode !== 'authentication_required') {
            \App\Core\Billing\Dunning\DunningTransitioner::markOverdue($invoice, \App\Core\Billing\PlatformBillingPolicy::instance());
        }

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_PAYMENT_FAILED,
            'payment',
            (string) $payment->id,
            [
                'actorType' => 'system',
                'severity' => 'warning',
                'metadata' => [
                    'provider_payment_id' => $intentId,
                    'invoice_id' => $invoice->id,
                    'failure_code' => $intent['last_payment_error']['code'] ?? null,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'payment_failed');
    }

    /** ADR-962.97 — a refund object (refund.* / charge.refund.updated) : its status moves the matching operation. */
    private function handleRefundObject(array $refund): WebhookHandlingResult
    {
        $pi = $refund['payment_intent'] ?? null;
        $payment = $pi ? Payment::where('provider_payment_id', $pi)->first() : null;
        if (! $payment || ! $payment->company_id || empty($refund['id'])) {
            return new WebhookHandlingResult(handled: false, error: 'No matching payment for this refund.');
        }
        $row = app(\App\Core\Billing\PaymentRefundService::class)->syncFromProvider('stripe', $refund, $payment);

        return new WebhookHandlingResult(handled: true, action: 'refund_'.$row->status);
    }

    private function handleChargeRefunded(array $charge): WebhookHandlingResult
    {
        $chargeId = $charge['id'];
        $paymentIntentId = $charge['payment_intent'] ?? null;

        if (! $paymentIntentId) {
            return new WebhookHandlingResult(handled: false, error: 'Missing payment_intent on charge.');
        }

        $payment = Payment::where('provider_payment_id', $paymentIntentId)->first();

        if (! $payment || ! $payment->invoice_id || ! $payment->company_id) {
            return new WebhookHandlingResult(handled: false, error: 'No matching payment with invoice.');
        }

        $company = Company::find($payment->company_id);
        if (! $company) {
            return new WebhookHandlingResult(handled: false, error: 'Company not found.');
        }

        // ADR-962.97 — each refund of the charge goes through the single refund life cycle (matched to the Leezr operation
        // that asked for it, or recorded as a refund made at Stripe) ; documents and ledger are produced there, once.
        $service = app(\App\Core\Billing\PaymentRefundService::class);
        $processedCount = 0;
        foreach ($charge['refunds']['data'] ?? [] as $refund) {
            $service->syncFromProvider('stripe', $refund + ['currency' => $charge['currency'] ?? null], $payment);
            $processedCount++;
        }

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_REFUND_SYNCED,
            'payment',
            (string) $payment->id,
            [
                'actorType' => 'system',
                'severity' => 'critical',
                'metadata' => [
                    'provider_charge_id' => $chargeId,
                    'invoice_id' => $payment->invoice_id,
                    'refunds_processed' => $processedCount,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'refund_synced');
    }

    /**
     * Handle charge.dispute.created — log the dispute, notify admin, do NOT change subscription state.
     */
    private function handleDisputeCreated(array $dispute, ?string $eventId = null, ?int $eventCreated = null): WebhookHandlingResult
    {
        \App\Core\Billing\Disputes\DisputeSynchronizer::apply($dispute, 'charge.dispute.created', $eventId, $eventCreated); // ADR-971 — canonical record

        $chargeId = $dispute['charge'] ?? null;
        $paymentIntentId = $dispute['payment_intent'] ?? null;
        $amount = $dispute['amount'] ?? 0;
        $currency = strtoupper($dispute['currency'] ?? config('billing.default_currency', 'EUR'));
        $reason = $dispute['reason'] ?? 'unknown';
        $disputeId = $dispute['id'] ?? null;

        // Resolve company from the payment linked to this charge
        $payment = null;
        $companyId = null;

        if ($paymentIntentId) {
            $payment = Payment::where('provider_payment_id', $paymentIntentId)->first();
            $companyId = $payment?->company_id;
        }

        if (! $companyId && $chargeId) {
            $payment = Payment::where('provider_payment_id', $chargeId)->first();
            $companyId = $payment?->company_id;
        }

        Log::channel('billing')->warning('Stripe dispute created', [
            'dispute_id' => $disputeId,
            'charge_id' => $chargeId,
            'payment_intent_id' => $paymentIntentId,
            'amount' => $amount,
            'currency' => $currency,
            'reason' => $reason,
            'company_id' => $companyId,
        ]);

        // Audit log for platform admins
        $this->audit->logPlatform(
            AuditAction::WEBHOOK_DISPUTE_CREATED,
            'payment',
            (string) ($payment?->id ?? $paymentIntentId ?? $chargeId),
            [
                'severity' => 'critical',
                'metadata' => [
                    'dispute_id' => $disputeId,
                    'charge_id' => $chargeId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'reason' => $reason,
                    'company_id' => $companyId,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'dispute_created');
    }

    /**
     * ADR-971 — updated / funds withdrawn / funds reinstated / closed : the snapshot is applied to the canonical record
     * (DisputeSynchronizer). A closing is audited for Platform ; nothing changes the subscription, the invoice or access.
     */
    private function handleDisputeEvent(array $dispute, string $eventType, ?string $eventId, ?int $eventCreated = null): WebhookHandlingResult
    {
        $r = \App\Core\Billing\Disputes\DisputeSynchronizer::apply($dispute, $eventType, $eventId, $eventCreated);
        $d = $r['dispute'];
        if ($d === null) {
            return new WebhookHandlingResult(handled: true, action: 'dispute_'.$r['reason']);
        }
        if ($eventType === 'charge.dispute.closed' && $r['applied']) {
            $this->audit->logPlatform(AuditAction::WEBHOOK_DISPUTE_CLOSED, 'payment', (string) ($d->payment_id ?? $d->provider_dispute_id), [
                'severity' => $d->outcome === 'lost' ? 'critical' : 'info',
                'metadata' => ['dispute_id' => $d->provider_dispute_id, 'outcome' => $d->outcome, 'amount' => $d->amount, 'currency' => $d->currency, 'company_id' => $d->company_id],
            ]);
        }

        return new WebhookHandlingResult(handled: true, action: 'dispute_'.str_replace('charge.dispute.', '', $eventType));
    }

    /** Billing audit C3 — a failed setup (card or SEPA) is traced for the company ; nothing is saved. */
    private function handleSetupIntentFailed(array $setupIntent): WebhookHandlingResult
    {
        $companyId = $this->resolveCompanyId($setupIntent['metadata'] ?? [], $setupIntent['customer'] ?? null);
        if (! $companyId) {
            return new WebhookHandlingResult(handled: true, action: 'setup_failed_unresolved');
        }
        $error = $setupIntent['last_setup_error'] ?? [];
        $this->audit->logCompany($companyId, 'billing.payment_method_setup_failed', 'setup_intent', (string) ($setupIntent['id'] ?? ''), [
            'actorType' => 'system',
            'metadata' => ['code' => $error['code'] ?? null, 'decline_code' => $error['decline_code'] ?? null, 'type' => ($setupIntent['payment_method_types'][0] ?? null)],
        ]);

        return new WebhookHandlingResult(handled: true, action: 'setup_failed_recorded');
    }

    /** Billing audit C3 — a method detached at Stripe can never be charged again : marked unusable (never deleted). */
    private function handlePaymentMethodDetached(array $paymentMethod): WebhookHandlingResult
    {
        foreach (CompanyPaymentProfile::where('provider_payment_method_id', $paymentMethod['id'] ?? '')->get() as $profile) {
            \App\Core\Billing\Dunning\PaymentMethodHealth::markUnusable($profile, 'detached_at_provider', 'payment_method.detached');
        }

        return new WebhookHandlingResult(handled: true, action: 'payment_method_marked_unusable');
    }

    /** Billing audit C3 — an inactive (revoked / refused) SEPA mandate makes the method unusable ; an active one again lifts that mark. */
    private function handleMandateUpdated(array $mandate): WebhookHandlingResult
    {
        $status = $mandate['status'] ?? null;
        foreach (CompanyPaymentProfile::where('provider_payment_method_id', $mandate['payment_method'] ?? '')->get() as $profile) {
            if ($status === 'inactive') {
                \App\Core\Billing\Dunning\PaymentMethodHealth::markUnusable($profile, 'mandate_inactive', 'mandate.updated');
            } elseif ($status === 'active' && ($profile->metadata['unusable_reason'] ?? null) === 'mandate_inactive') {
                \App\Core\Billing\Dunning\PaymentMethodHealth::clear($profile, 'mandate.updated');
            }
        }

        return new WebhookHandlingResult(handled: true, action: 'mandate_'.($status ?? 'unknown'));
    }

    private function handleSetupIntentSucceeded(array $setupIntent): WebhookHandlingResult
    {
        $paymentMethodId = $setupIntent['payment_method'] ?? null;
        $metadata = $setupIntent['metadata'] ?? [];
        $stripeCustomerId = $setupIntent['customer'] ?? null;

        if (! $paymentMethodId) {
            return new WebhookHandlingResult(handled: false, error: 'Missing payment_method on setup_intent.');
        }

        $companyId = $this->resolveCompanyId($metadata, $stripeCustomerId);

        if (! $companyId) {
            return new WebhookHandlingResult(handled: false, error: 'Cannot resolve company.');
        }

        // Retrieve payment method details from Stripe
        $adapter = app(StripePaymentAdapter::class);
        $pm = $adapter->retrievePaymentMethod($paymentMethodId);

        $type = $pm->type ?? 'card';

        if ($type === 'sepa_debit') {
            $sepa = $pm->sepa_debit;
            $profileMetadata = [
                'type' => 'sepa_debit',
                'bank_code' => $sepa?->bank_code ?? null,
                'country' => $sepa?->country ?? null,
                'last4' => $sepa?->last4 ?? '****',
                'holder_name' => $pm->billing_details?->name ?? null,
                'mandate_reference' => $setupIntent['mandate'] ?? null,
                'mandate_status' => 'active',
            ];
            $methodKey = 'sepa_debit';
            $label = 'SEPA •••• '.($sepa?->last4 ?? '****');
        } else {
            $card = $pm->card ?? null;
            $profileMetadata = [
                'brand' => $card?->brand ?? 'unknown',
                'last4' => $card?->last4 ?? '****',
                'exp_month' => $card?->exp_month,
                'exp_year' => $card?->exp_year,
                'fingerprint' => $card?->fingerprint,
                'country' => $card?->country,
                'funding' => $card?->funding,
            ];
            $methodKey = 'card';
            $label = ucfirst($profileMetadata['brand']).' •••• '.$profileMetadata['last4'];
        }

        // Unset previous default
        CompanyPaymentProfile::where('company_id', $companyId)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        // ADR-962.53 — never overwrite what the synchronous confirmation recorded (mandate acceptance, debit-day data…) :
        // merge. The Stripe mandate is the proof of the customer's online acceptance (SetupIntent succeeded with
        // mandate_data) : it is kept as stripe_mandate_id and, when Leezr had not recorded the acceptance yet (profile
        // created by this webhook only), the acceptance date is recorded now — without it every SEPA collection was
        // refused (« SEPA mandate not accepted ») although the mandate was valid.
        $existingProfile = CompanyPaymentProfile::where('company_id', $companyId)->where('provider_key', 'stripe')->where('provider_payment_method_id', $paymentMethodId)->first();
        $prior = $existingProfile?->metadata ?? [];
        if ($type === 'sepa_debit') {
            $stripeMandate = $profileMetadata['mandate_reference'];
            unset($profileMetadata['mandate_reference']);
            $profileMetadata['stripe_mandate_id'] = $stripeMandate;
            $profileMetadata['mandate_reference'] = $prior['mandate_reference'] ?? $stripeMandate;
            if ($stripeMandate && empty($prior['mandate_accepted_at'])) {
                $profileMetadata['mandate_accepted_at'] = now()->toIso8601String();
            }
        }
        $profileMetadata = array_merge($prior, array_filter($profileMetadata, fn ($v) => $v !== null));

        // Upsert the new payment profile
        CompanyPaymentProfile::updateOrCreate(
            [
                'company_id' => $companyId,
                'provider_key' => 'stripe',
                'provider_payment_method_id' => $paymentMethodId,
            ],
            [
                'method_key' => $methodKey,
                'label' => $label,
                'is_default' => true,
                'metadata' => $profileMetadata,
            ],
        );

        // Set as default on Stripe customer
        if ($stripeCustomerId) {
            $adapter->setDefaultPaymentMethod($stripeCustomerId, $paymentMethodId);
        }

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_SETUP_INTENT_SYNCED,
            'payment_profile',
            (string) $companyId,
            [
                'actorType' => 'system',
                'severity' => 'info',
                'metadata' => [
                    'company_id' => $companyId,
                    'payment_method_id' => $paymentMethodId,
                    'method_key' => $methodKey,
                    'last4' => $profileMetadata['last4'],
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'setup_intent_synced');
    }

    private function handleSpendIntent(array $metadata, int $companyId): WebhookHandlingResult
    {
        $intent = \App\Core\Billing\SpendIntents\BillingSpendIntent::where('company_id', $companyId)->find((int) ($metadata['spend_intent_id'] ?? 0));
        if (! $intent) {
            return new WebhookHandlingResult(handled: false, error: 'Spend intent not found for this company.');
        }
        $intent = \App\Core\Billing\SpendIntents\SpendIntentFulfiller::sync($intent, 'webhook'); // re-reads the PaymentIntent server-side

        return new WebhookHandlingResult(handled: true, action: 'spend_intent_'.$intent->status);
    }

    // ── ADR-258: Batch pay webhook handlers ─────────────

    private function handleBatchPaySucceeded(array $intent, array $metadata, int $companyId): WebhookHandlingResult
    {
        $company = Company::find($companyId);
        if (! $company) {
            return new WebhookHandlingResult(handled: false, error: 'Company not found.');
        }

        try {
            $result = InvoiceBatchPayService::confirmPayment(
                company: $company,
                paymentIntentId: $intent['id'],
            );

            $this->audit->logPlatform(
                AuditAction::WEBHOOK_PAYMENT_SYNCED,
                'payment',
                $intent['id'],
                [
                    'actorType' => 'system',
                    'severity' => 'info',
                    'metadata' => [
                        'type' => 'invoice_batch_pay',
                        'paid_invoice_ids' => $result['paid_invoice_ids'] ?? [],
                        'total_paid' => $result['total_paid'] ?? 0,
                    ],
                ],
            );

            return new WebhookHandlingResult(handled: true, action: 'batch_payment_synced');
        } catch (\Throwable $e) {
            Log::channel('billing')->error('[billing] batch pay webhook processing failed', [
                'payment_intent_id' => $intent['id'],
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return new WebhookHandlingResult(handled: false, error: $e->getMessage());
        }
    }

    private function handleBatchPayFailed(array $intent, array $metadata, int $companyId): WebhookHandlingResult
    {
        $invoiceIds = array_map('intval', explode(',', $metadata['invoice_ids'] ?? ''));

        Log::channel('billing')->warning('[billing] batch payment failed (async method rejected)', [
            'company_id' => $companyId,
            'payment_intent_id' => $intent['id'],
            'invoice_ids' => $invoiceIds,
            'failure_code' => $intent['last_payment_error']['code'] ?? null,
        ]);

        $this->audit->logPlatform(
            AuditAction::WEBHOOK_PAYMENT_FAILED,
            'payment',
            $intent['id'],
            [
                'actorType' => 'system',
                'severity' => 'warning',
                'metadata' => [
                    'type' => 'invoice_batch_pay',
                    'company_id' => $companyId,
                    'invoice_ids' => $invoiceIds,
                    'failure_code' => $intent['last_payment_error']['code'] ?? null,
                ],
            ],
        );

        return new WebhookHandlingResult(handled: true, action: 'batch_payment_failed');
    }

    // ── Resolvers ────────────────────────────────────────

    /**
     * ADR-962.56 — does this event's Stripe object belong to this environment ?
     *  - with a customer (PaymentIntent, SetupIntent, Charge) : the customer must be mapped HERE (CompanyPaymentCustomer),
     *    and to the company named in metadata when there is one ;
     *  - checkout.session.completed : its own activator matches the session Leezr created (unchanged) ;
     *  - refunds / disputes without customer : only act on a PaymentIntent recorded here ;
     *  - anything else without customer : foreign.
     */
    private function ownedHere(string $eventType, array $object): bool
    {
        if ($eventType === 'checkout.session.completed') {
            return true;
        }
        // billing audit C3 — a detached method / an updated mandate is ours only if the method is saved HERE
        if ($eventType === 'payment_method.detached' || $eventType === 'mandate.updated') {
            $pm = $eventType === 'mandate.updated' ? ($object['payment_method'] ?? null) : ($object['id'] ?? null);

            return is_string($pm) && CompanyPaymentProfile::where('provider_payment_method_id', $pm)->exists();
        }
        // an object this environment created and is waiting for / already recorded is ours
        $objectId = $object['id'] ?? null;
        if ($objectId && (\App\Core\Billing\BillingExpectedConfirmation::where('provider_reference', $objectId)->exists()
            || Payment::where('provider_payment_id', $objectId)->exists())) {
            return true;
        }
        $customer = $object['customer'] ?? null;
        if (is_array($customer)) {
            $customer = $customer['id'] ?? null;
        }
        if ($customer) {
            $mapped = CompanyPaymentCustomer::where('provider_key', 'stripe')->where('provider_customer_id', $customer)->value('company_id');
            $named = isset($object['metadata']['company_id']) ? (int) $object['metadata']['company_id'] : null;

            return $mapped !== null && ($named === null || $named === (int) $mapped);
        }
        if (in_array($eventType, ['charge.refunded', 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated', 'charge.dispute.closed', 'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated'], true)) {
            $pi = $object['payment_intent'] ?? null;

            return $pi && Payment::where('provider_payment_id', 'like', $pi.'%')->exists();
        }

        return false;
    }

    private function resolveCompanyId(array $metadata, ?string $stripeCustomerId): ?int
    {
        // Primary: metadata.company_id
        $companyId = isset($metadata['company_id']) ? (int) $metadata['company_id'] : null;

        if ($companyId && Company::where('id', $companyId)->exists()) {
            return $companyId;
        }

        // Fallback: Stripe customer → CompanyPaymentCustomer
        if ($stripeCustomerId) {
            return CompanyPaymentCustomer::where('provider_key', 'stripe')
                ->where('provider_customer_id', $stripeCustomerId)
                ->first()
                ?->company_id;
        }

        return null;
    }

    private function resolveInvoice(array $metadata, int $companyId): ?Invoice
    {
        // Primary: metadata.invoice_id
        if (isset($metadata['invoice_id'])) {
            $invoice = Invoice::where('id', (int) $metadata['invoice_id'])
                ->where('company_id', $companyId)
                ->first();

            if ($invoice && $invoice->isFinalized()) {
                return $invoice;
            }
        }

        // Fallback: metadata.invoice_number
        if (isset($metadata['invoice_number'])) {
            $invoice = Invoice::where('number', $metadata['invoice_number'])
                ->where('company_id', $companyId)
                ->first();

            if ($invoice && $invoice->isFinalized()) {
                return $invoice;
            }
        }

        return null;
    }

    private function resolveSubscriptionId(Invoice $invoice, int $companyId): ?int
    {
        if ($invoice->subscription_id) {
            return $invoice->subscription_id;
        }

        return Subscription::where('company_id', $companyId)
            ->where('provider', 'stripe')
            ->whereIn('status', ['active', 'trialing', 'past_due'])
            ->first()
            ?->id;
    }

    // ── ADR-228: Expected confirmation resolution ────────

    private function resolveExpectedConfirmation(string $eventType, array $object): void
    {
        $objectId = $object['id'] ?? null;
        if (! $objectId) {
            return;
        }

        BillingExpectedConfirmation::where('provider_key', 'stripe')
            ->where('expected_event_type', $eventType)
            ->where('provider_reference', $objectId)
            ->where('status', 'pending')
            ->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);
    }
}
