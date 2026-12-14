<?php

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * P4-b (D-P4-3) — the e-mails of an end of contract : contract_ending (J-30 / J-7 / J-1), contract_ended (final
 * extraction offered, generated only on the owner's confirmation), recovery_ending (J-7 / J-1 before the window closes).
 */
class ContractClosureNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['contract_ending', 'contract_ended', 'recovery_ending'];

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public ?int $emailLogId = null;

    public ?string $emailMessageId = null;

    /** @param array{date: string, days?: int, window?: int} $vars */
    public function __construct(public readonly string $kind, public readonly array $vars, public readonly string $link) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('email.billing.'.$this->kind.'.subject', $this->vars))
            ->view('emails.billing.contract-closure', [
                'user' => $notifiable, 'kind' => $this->kind, 'vars' => $this->vars, 'link' => $this->link,
                'emailLogId' => $this->emailLogId, 'emailMessageId' => $this->emailMessageId,
            ]);
    }
}
