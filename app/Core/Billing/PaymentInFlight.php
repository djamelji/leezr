<?php

namespace App\Core\Billing;

/**
 * ADR-962.53 — a payment is IN FLIGHT for an invoice while the provider has accepted it but not settled it yet
 * (SEPA « processing », several business days). During that time NO other collection may start on the invoice —
 * auto-charge, scheduled retry, customer payment, settlement, scheduled debit — otherwise a late SEPA success would
 * double the payment. The webhook (succeeded / payment_failed) ends the flight.
 */
final class PaymentInFlight
{
    public static function forInvoice(int $invoiceId): bool
    {
        return Payment::where('invoice_id', $invoiceId)->where('status', 'processing')->exists()
            || ScheduledDebit::where('invoice_id', $invoiceId)->where('status', 'processing')->exists()
            || static::customerIntentOpen($invoiceId);
    }

    /**
     * ADR-962.59 — read-only : the company's invoices whose bank payment is being processed (SEPA debit or payment
     * `processing`). For the Company / Platform screens : such an invoice is shown « paiement en cours », never « à
     * payer », and no second payment is offered. No call to Stripe (a read never cancels anything).
     *
     * @return array<int, true> invoice id => true
     */
    public static function processingIds(int $companyId): array
    {
        $ids = Payment::where('company_id', $companyId)->where('status', 'processing')->whereNotNull('invoice_id')->pluck('invoice_id')
            ->merge(ScheduledDebit::where('company_id', $companyId)->where('status', 'processing')->pluck('invoice_id'))
            ->filter()->unique();

        return $ids->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * ADR-962.58 — a payment the customer started on the payment page (on-session PaymentIntent, row `pending`
     * « {pi}-inv-{invoice} ») is in flight while the customer may still confirm it. The 15-min hold (ADR-962.56) is only
     * the first barrier : once it expired, the PaymentIntent is asked to Stripe — still confirmable → CANCELLED at Stripe
     * (the customer can no longer pay it) and the row closed, so the next collection is the only one ; processing /
     * succeeded → in flight (the confirmation will settle) ; Stripe unreachable → in flight (fail safe : never a second
     * charge on doubt).
     */
    public static function customerIntentOpen(int $invoiceId): bool
    {
        $rows = Payment::where('invoice_id', $invoiceId)->where('status', 'pending')->where('provider_payment_id', 'like', 'pi_%-inv-%')->get();
        foreach ($rows as $row) {
            $pi = explode('-inv-', $row->provider_payment_id)[0];
            if ($row->created_at && $row->created_at->gt(now()->subSeconds(InvoiceBatchPayService::HOLD_SECONDS))) {
                return true;
            }
            $adapter = app(Adapters\StripePaymentAdapter::class);
            try {
                $status = $adapter->retrievePaymentIntent($pi)->status;
                if (in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
                    $adapter->cancelPaymentIntent($pi);
                    $status = 'canceled';
                }
            } catch (\Throwable) {
                try {
                    $status = $adapter->retrievePaymentIntent($pi)->status; // cancel refused : it moved meanwhile
                } catch (\Throwable) {
                    return true;
                }
            }
            if ($status === 'canceled') {
                Payment::where('provider_payment_id', 'like', $pi.'-inv-%')->where('status', 'pending')->update(['status' => 'canceled']);

                continue;
            }

            return true; // processing / succeeded : its confirmation settles the invoice
        }

        return false;
    }

    /** Record the provider-accepted, not yet settled payment (one row per PaymentIntent ; never downgrades a settled row). */
    public static function record(Invoice $invoice, ?int $subscriptionId, string $provider, ?string $providerPaymentId, int $amount): void
    {
        if (! $providerPaymentId) {
            return;
        }
        $existing = Payment::where('provider_payment_id', $providerPaymentId)->first();
        if ($existing && in_array($existing->status, ['succeeded', 'failed'], true)) {
            return; // the webhook was faster
        }
        Payment::updateOrCreate(['provider_payment_id' => $providerPaymentId], [
            'company_id' => $invoice->company_id,
            'subscription_id' => $subscriptionId,
            'invoice_id' => $invoice->id,
            'amount' => $amount > 0 ? $amount : (int) $invoice->amount_due, // SEPA processing : amount_received is still 0
            'currency' => $invoice->currency ?? 'EUR',
            'status' => 'processing',
            'provider' => $provider,
        ]);
    }
}
