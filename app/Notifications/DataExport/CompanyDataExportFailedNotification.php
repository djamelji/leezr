<?php

namespace App\Notifications\DataExport;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * ADR-974.5 (P1c-5.6) — the recipient is told ONCE that the export finally failed (definitive failure, or the recovery
 * budget spent) : sent by the winning transition only, after its commit. No intermediate notice, no technical detail.
 */
class CompanyDataExportFailedNotification extends Notification
{
    public function __construct(public string $companyName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('companyExport.mail.failed_subject', ['company' => $this->companyName]))
            ->greeting(__('companyExport.mail.greeting'))
            ->line(__('companyExport.mail.failed', ['company' => $this->companyName]))
            ->action(__('companyExport.mail.action'), url('/company/billing/closure'))
            ->line(__('companyExport.mail.notYou'));
    }
}
