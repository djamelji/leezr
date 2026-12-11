<?php

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * ADR-962.88 (billing audit lot 3C) — a change of the company's contracted price was scheduled by Platform (with the
 * commercial notice for an increase), or a scheduled change was cancelled before it applied.
 */
class PriceChangeScheduled extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public ?int $emailLogId = null;

    public ?string $emailMessageId = null;

    /** @param 'scheduled'|'cancelled' $mode */
    public function __construct(
        private readonly string $mode,
        private readonly string $planName,
        private readonly string $currentPrice,
        private readonly string $newPrice,
        private readonly ?string $firstAppliedOn,
    ) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $key = $this->mode === 'cancelled' ? 'price_change_cancelled' : 'price_change_scheduled';

        return (new MailMessage)
            ->subject(__("email.billing.{$key}.subject", ['plan' => $this->planName]))
            ->view('emails.billing.price-change', [
                'key' => $key,
                'user' => $notifiable,
                'planName' => $this->planName,
                'currentPrice' => $this->currentPrice,
                'newPrice' => $this->newPrice,
                'firstAppliedOn' => $this->firstAppliedOn,
                'emailLogId' => $this->emailLogId,
                'emailMessageId' => $this->emailMessageId,
            ]);
    }
}
