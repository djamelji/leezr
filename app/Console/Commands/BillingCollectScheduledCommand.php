<?php

namespace App\Console\Commands;

use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\PaymentGatewayManager;
use App\Core\Billing\ScheduledDebit;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Log;

/**
 * ADR-328 S2: Process due scheduled SEPA debits.
 *
 * Runs daily (06:00). For each pending debit where debit_date <= today:
 *   1. Mark processing
 *   2. Attempt payment via PaymentGatewayManager
 *   3. On success: mark collected, update invoice status
 *   4. On failure: mark failed, DunningEngine takes over
 */
class BillingCollectScheduledCommand extends Command implements Isolatable
{
    protected $signature = 'billing:collect-scheduled {--dry-run}';

    protected $description = 'Process due scheduled SEPA debits';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');

        // ADR-631i: supervisable automation — SEPA collection must be visible in ops monitoring.
        if (! $dryRun) {
            BillingJobHeartbeat::start('billing:collect-scheduled');
        }

        $dueDebits = ScheduledDebit::with(['invoice', 'invoice.company', 'paymentProfile'])
            ->pending()
            ->due()
            ->get();

        $stats = ['processed' => 0, 'collected' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($dueDebits as $debit) {
            $invoice = $debit->invoice;

            if (! $invoice || $invoice->status === 'paid' || $invoice->status === 'void') {
                $debit->update(['status' => 'cancelled']);
                $stats['skipped']++;

                continue;
            }

            if ($dryRun) {
                $this->line("  [dry-run] Would collect: company #{$debit->company_id}, invoice #{$invoice->id}, amount {$debit->amount}");
                $stats['processed']++;

                continue;
            }

            // ADR-962.53 — another payment of this invoice is already in flight : never a second collection
            if (\App\Core\Billing\PaymentInFlight::forInvoice($invoice->id)) {
                $stats['skipped']++;

                continue;
            }

            // ADR-962.56 — a customer payment (or a recovery attempt) currently holds this invoice : not now
            $claim = \Illuminate\Support\Facades\Cache::lock("billing:dunning:invoice:{$invoice->id}", 120);
            if (! $claim->get()) {
                $stats['skipped']++;

                continue;
            }

            $debit->update(['status' => 'processing']);

            try {
                $adapter = app(PaymentGatewayManager::class)->driver();
                // ADR-962.53 — its own attempt identity : a later recovery attempt never reuses this PaymentIntent key
                $result = $adapter->collectInvoice($invoice, $invoice->company, ['attempt' => "scheduled:{$debit->id}"]);
                $status = $result['status'] ?? '';

                if ($status === 'succeeded') {
                    $debit->update(['status' => 'collected', 'processed_at' => now()]);
                    $stats['collected']++;
                    Log::channel('billing')->info('Scheduled debit collected', ['debit_id' => $debit->id, 'invoice_id' => $invoice->id, 'amount' => $debit->amount]);
                } elseif ($status === 'processing') {
                    // SEPA : accepted by the bank network, settled in a few business days — the webhook finalizes.
                    // The debit STAYS processing (it is not a failure) and blocks every other collection meanwhile.
                    \App\Core\Billing\PaymentInFlight::record($invoice, $invoice->subscription_id, 'stripe', $result['provider_payment_id'] ?? null, (int) ($result['amount'] ?? $debit->amount));
                    $debit->update(['processed_at' => now()]);
                    $stats['processing'] = ($stats['processing'] ?? 0) + 1;
                    Log::channel('billing')->info('Scheduled debit submitted — processing', ['debit_id' => $debit->id, 'invoice_id' => $invoice->id, 'payment_intent' => $result['provider_payment_id'] ?? null]);
                } else {
                    $failureReason = $result['failure_reason'] ?? $result['error'] ?? ($result['raw_response']['error'] ?? 'unknown');
                    $debit->update(['status' => 'failed', 'processed_at' => now(), 'failure_reason' => mb_substr((string) $failureReason, 0, 255)]);
                    $stats['failed']++;
                    // ADR-962.48 — a refused debit always enters recovery (it used to only be logged)
                    \App\Core\Billing\Dunning\DunningTransitioner::markOverdue($invoice, \App\Core\Billing\PlatformBillingPolicy::instance());
                    Log::channel('billing')->warning('Scheduled debit failed — entering dunning', ['debit_id' => $debit->id, 'invoice_id' => $invoice->id, 'failure_reason' => $failureReason]);
                }
            } catch (\Throwable $e) {
                // technical error : back to pending, retried at the next run with the SAME attempt key (no double debit)
                $debit->update(['status' => 'pending', 'failure_reason' => mb_substr($e->getMessage(), 0, 255)]);
                $stats['failed']++;

                Log::error('[billing:collect-scheduled] Exception processing debit', [
                    'debit_id' => $debit->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $claim->release();
            $stats['processed']++;
        }

        $this->info("Scheduled debits: {$stats['processed']} processed, {$stats['collected']} collected, {$stats['failed']} failed, {$stats['skipped']} skipped");

        if (! $dryRun) {
            BillingJobHeartbeat::finish('billing:collect-scheduled', $stats['failed'] > 0 ? 'alert' : 'ok', $stats);
        }

        return self::SUCCESS;
    }
}
