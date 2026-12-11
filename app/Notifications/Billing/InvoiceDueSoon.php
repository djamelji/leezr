<?php

namespace App\Notifications\Billing;

use App\Core\Billing\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * ADR-964.4 — an open invoice the company pays itself is due in a few days (sent once per invoice).
 */
class InvoiceDueSoon extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public ?int $emailLogId = null;

    public ?string $emailMessageId = null;

    public function __construct(private readonly Invoice $invoice, private readonly string $amount) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $vars = ['number' => $this->invoice->number, 'amount' => $this->amount, 'date' => $this->invoice->due_at?->format('d/m/Y')];

        return (new MailMessage)
            ->subject(__('billing.reminders.due_soon.subject', $vars))
            ->greeting(__('billing.reminders.greeting', ['name' => $notifiable->first_name]))
            ->line(__('billing.reminders.due_soon.line', $vars))
            ->action(__('billing.reminders.due_soon.action'), url('/company/billing/invoices'))
            ->line(__('billing.reminders.due_soon.footer'));
    }
}
