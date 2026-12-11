<?php

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * ADR-964.4 — during a trial, the billing identity the first invoice will print is incomplete (sent once per trial).
 */
class BillingIdentityIncomplete extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public ?int $emailLogId = null;

    public ?string $emailMessageId = null;

    public function __construct(private readonly string $trialEndsAt, private readonly string $link) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('billing.reminders.identity.subject'))
            ->greeting(__('billing.reminders.greeting', ['name' => $notifiable->first_name]))
            ->line(__('billing.reminders.identity.line', ['date' => $this->trialEndsAt]))
            ->action(__('billing.reminders.identity.action'), url($this->link));
    }
}
