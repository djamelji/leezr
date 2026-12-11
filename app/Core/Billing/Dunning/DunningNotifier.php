<?php

namespace App\Core\Billing\Dunning;

use App\Core\Billing\Invoice;
use App\Core\Models\Company;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\AccountSuspended;
use App\Notifications\Billing\PaymentFailed;
use Illuminate\Support\Facades\Log;

/**
 * Notification logic for the dunning engine.
 *
 * Handles payment failure and account suspension notifications.
 * All methods are wrapped in try/catch for graceful failure.
 */
class DunningNotifier
{
    /**
     * ADR-226: Notify company owner of payment failure.
     */
    public static function notifyPaymentFailed(Invoice $invoice): void
    {
        try {
            $company = $invoice->company;
            $owner = $company?->owner();

            // ADR-964.4 — a refusal is told ONCE per invoice, whatever the path (first refusal, each scheduled retry) :
            // the retries run silently, the failure action (suspension) has its own notice
            // (mark on the invoice, set under a row lock : true for every channel, whatever the user's preferences)
            $entity = 'invoice:'.$invoice->id;
            $first = $owner && \Illuminate\Support\Facades\DB::transaction(function () use ($invoice) {
                $row = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
                $meta = $row?->metadata ?? [];
                if (! $row || ! empty($meta['payment_failed_notified_at'])) {
                    return false;
                }
                $meta['payment_failed_notified_at'] = now()->toIso8601String();
                Invoice::whereKey($invoice->id)->update(['metadata' => json_encode($meta)]);

                return true;
            });
            if ($first) {
                NotificationDispatcher::send(
                    topicKey: 'billing.payment_failed',
                    recipients: [$owner],
                    payload: ['invoice_id' => $invoice->id, 'amount' => $invoice->formatted_total],
                    company: $company,
                    mailNotification: new PaymentFailed($invoice),
                    entityKey: $entity,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[dunning] Failed to send PaymentFailed notification', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * ADR-964.5 — the payment of an invoice whose refusal was told : « paiement reçu », once (mark under row lock), unless
     * the collecting path already told it.
     */
    public static function notifyRecovered(?Invoice $invoice): void
    {
        if (! $invoice) {
            return;
        }
        try {
            $owner = $invoice->company?->owner();
            $first = $owner && \Illuminate\Support\Facades\DB::transaction(function () use ($invoice) {
                $row = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
                $meta = $row?->metadata ?? [];
                if (! $row || $row->status !== 'paid' || ! empty($meta['payment_recovered_notified_at'])) {
                    return false;
                }
                $meta['payment_recovered_notified_at'] = now()->toIso8601String();
                Invoice::whereKey($invoice->id)->update(['metadata' => json_encode($meta)]);

                return true;
            });
            $already = \Illuminate\Support\Facades\DB::table('notification_events')->where('company_id', $invoice->company_id)
                ->where('topic_key', 'billing.payment_received')->where('data->invoice_id', $invoice->id)->exists();
            if ($first && ! $already) {
                NotificationDispatcher::send(
                    topicKey: 'billing.payment_received',
                    recipients: [$owner],
                    payload: ['invoice_id' => $invoice->id, 'amount' => $invoice->formatted_total],
                    company: $invoice->company,
                    mailNotification: new \App\Notifications\Billing\PaymentReceived($invoice),
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[dunning] Failed to send the recovered-payment notification', ['invoice_id' => $invoice->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * ADR-226: Notify company owner of account suspension.
     */
    public static function notifyAccountSuspended(Company $company): void
    {
        try {
            $owner = $company->owner();

            if ($owner) {
                NotificationDispatcher::send(
                    topicKey: 'billing.account_suspended',
                    recipients: [$owner],
                    payload: ['company_id' => $company->id, 'company_name' => $company->name],
                    company: $company,
                    mailNotification: new AccountSuspended,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[dunning] Failed to send AccountSuspended notification', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
