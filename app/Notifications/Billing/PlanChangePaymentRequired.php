<?php

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * ADR-964.1 (D) — a scheduled upgrade waits for the payment of its supplement (`held`), or expired unpaid (`expired`).
 */
class PlanChangePaymentRequired extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public ?int $emailLogId = null;

    public ?string $emailMessageId = null;

    /** @param 'held'|'expired' $mode */
    public function __construct(
        private readonly string $mode,
        private readonly string $planName,
        private readonly ?string $amount,
        private readonly ?string $until,
    ) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $key = $this->mode === 'expired' ? 'plan_change_expired' : 'plan_change_payment_required';

        return (new MailMessage)
            ->subject(__("email.billing.{$key}.subject", ['plan' => $this->planName]))
            ->view('emails.billing.plan-change-payment', [
                'key' => $key,
                'user' => $notifiable,
                'planName' => $this->planName,
                'amount' => $this->amount,
                'until' => $this->until,
                'emailLogId' => $this->emailLogId,
                'emailMessageId' => $this->emailMessageId,
            ]);
    }
}
