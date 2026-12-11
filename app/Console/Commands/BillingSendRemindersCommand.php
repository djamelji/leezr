<?php

namespace App\Console\Commands;

use App\Core\Billing\BillingIdentity;
use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\Invoice;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\BillingIdentityIncomplete;
use App\Notifications\Billing\InvoiceDueSoon;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-964.4 — the billing reminders nobody has to send by hand. Each one goes ONCE (a mark set under a row lock before
 * sending, so a second run or a concurrent worker finds it set) through the existing notification engine (in-app +
 * e-mail, user preferences, deactivable topic) :
 *  - an open invoice the company pays itself is due within `invoice_due_reminder_days` (Platform policy, 0 = off) ;
 *  - during a trial, the billing identity the first invoice will print is incomplete.
 * The trial end (billing:check-trial-expiring), the card expiry and the refused payments (dunning) keep their own jobs.
 */
class BillingSendRemindersCommand extends Command implements Isolatable
{
    protected $signature = 'billing:send-reminders {--dry-run}';

    protected $description = 'Send the billing reminders (invoice due soon, incomplete billing identity during a trial)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun) {
            BillingJobHeartbeat::start('billing:send-reminders');
        }

        $stats = ['due_soon' => $this->dueSoon($dryRun), 'identity' => $this->identity($dryRun)];

        $this->info('Reminders: '.json_encode($stats));
        Log::channel('billing')->info('billing:send-reminders finished', $stats);
        if (! $dryRun) {
            BillingJobHeartbeat::finish('billing:send-reminders', 'ok', $stats);
        }

        return self::SUCCESS;
    }

    private function dueSoon(bool $dryRun): int
    {
        $days = (int) (PlatformBillingPolicy::instance()->invoice_due_reminder_days ?? 3);
        if ($days <= 0) {
            return 0;
        }

        $sent = 0;
        Invoice::query()
            ->where('status', 'open')->where('amount_due', '>', 0)
            ->whereNotNull('due_at')->where('due_at', '>', now())->where('due_at', '<=', now()->addDays($days))
            ->whereNull('metadata->due_reminder_sent_at')
            ->with('company')
            ->chunkById(100, function ($invoices) use ($dryRun, &$sent) {
                foreach ($invoices as $invoice) {
                    $owner = $invoice->company?->owner();
                    if (! $owner) {
                        continue;
                    }
                    if ($dryRun) {
                        $this->line("  [DRY-RUN] invoice #{$invoice->id} due {$invoice->due_at}");

                        continue;
                    }
                    if (! $this->claim(Invoice::class, $invoice->id, 'due_reminder_sent_at')) {
                        continue;
                    }
                    $amount = number_format($invoice->amount_due / 100, 2, ',', ' ').' '.$invoice->currency;
                    $ok = $this->send('billing.invoice_due_soon', $owner, $invoice->company, [
                        'number' => $invoice->number, 'amount' => $amount, 'date' => $invoice->due_at->format('d/m/Y'),
                        'link' => '/company/billing/invoices/'.$invoice->id,
                    ], new InvoiceDueSoon($invoice, $amount), 'invoice:'.$invoice->id);
                    $ok ? $sent++ : $this->release(Invoice::class, $invoice->id, 'due_reminder_sent_at');
                }
            });

        return $sent;
    }

    private function identity(bool $dryRun): int
    {
        $sent = 0;
        Subscription::query()
            ->where('status', 'trialing')->where('is_current', 1)
            ->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', now())
            ->whereNull('metadata->identity_reminder_sent_at')
            ->with('company')
            ->chunkById(100, function ($subscriptions) use ($dryRun, &$sent) {
                foreach ($subscriptions as $subscription) {
                    $company = $subscription->company;
                    $owner = $company?->owner();
                    $missing = $company ? BillingIdentity::missingFor($company) : [];
                    if (! $owner || $missing === []) {
                        continue;
                    }
                    if ($dryRun) {
                        $this->line("  [DRY-RUN] company #{$company->id} misses ".implode(',', $missing));

                        continue;
                    }
                    if (! $this->claim(Subscription::class, $subscription->id, 'identity_reminder_sent_at')) {
                        continue;
                    }
                    $link = '/company/profile/overview?missing='.implode(',', $missing);
                    $date = $subscription->trial_ends_at->format('d/m/Y');
                    $ok = $this->send('billing.identity_incomplete', $owner, $company, ['date' => $date, 'link' => $link],
                        new BillingIdentityIncomplete($date, $link), 'subscription:'.$subscription->id);
                    $ok ? $sent++ : $this->release(Subscription::class, $subscription->id, 'identity_reminder_sent_at');
                }
            });

        return $sent;
    }

    /** Set the « sent » mark under a row lock ; false when another run already set it (never sent twice). */
    private function claim(string $model, int $id, string $mark): bool
    {
        return DB::transaction(function () use ($model, $id, $mark) {
            $row = $model::whereKey($id)->lockForUpdate()->first();
            $meta = $row?->metadata ?? [];
            if (! $row || ! empty($meta[$mark])) {
                return false;
            }
            $meta[$mark] = now()->toIso8601String();
            $model::whereKey($id)->update(['metadata' => json_encode($meta)]);

            return true;
        });
    }

    /** A failed send gives the mark back : the next run tries again, the reminder is never lost (ADR-964.4). */
    private function release(string $model, int $id, string $mark): void
    {
        DB::transaction(function () use ($model, $id, $mark) {
            $row = $model::whereKey($id)->lockForUpdate()->first();
            $meta = $row?->metadata ?? [];
            unset($meta[$mark]);
            $model::whereKey($id)->update(['metadata' => json_encode($meta)]);
        });
    }

    /**
     * Sent when the notification is recorded (in-app) and the e-mail handed to the queue — the queued mail keeps its own
     * retries (tries / backoff). Any failure before that returns false.
     */
    private function send(string $topic, $owner, $company, array $payload, $mail, string $entity): bool
    {
        try {
            NotificationDispatcher::send(topicKey: $topic, recipients: [$owner], payload: $payload, company: $company,
                mailNotification: $mail, entityKey: $entity);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[billing:send-reminders] notification failed', ['topic' => $topic, 'company_id' => $company?->id, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
