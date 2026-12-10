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
            || ScheduledDebit::where('invoice_id', $invoiceId)->where('status', 'processing')->exists();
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
