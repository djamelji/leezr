<?php

namespace Tests\Feature;

use App\Core\Email\EmailEventSubscriber;
use App\Core\Email\RecipientAllowlist;
use App\Core\Email\TransactionalMailChannel;
use App\Platform\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * ADR-936 — outside production a REAL transport only delivers to explicitly allowed recipients ; every mail
 * notification (password reset included) uses the Platform SMTP settings.
 */
class Adr936MailRecipientGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // a real SMTP (not log / array / local catch-all), outside production, with the real rule applied
        config(['mail.recipient_allowlist_test_enforce' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'mail.example.org']);
        $this->app['env'] = 'staging';
    }

    private function message(array $to, array $cc = [], array $bcc = []): Email
    {
        return (new Email)->from('noreply@example.org')->to(...$to)->cc(...$cc)->bcc(...$bcc)->subject('s')->text('t');
    }

    public function test_only_allowed_recipients_are_kept(): void
    {
        config(['mail.recipient_allowlist' => 'owner@real.example, @team.example']);
        $m = $this->message(['owner@real.example', 'demo@leezr.test'], ['x@team.example', 'third@party.example'], ['hidden@party.example']);
        $this->assertTrue(RecipientAllowlist::filter($m));
        $this->assertSame(['owner@real.example'], array_map(fn ($a) => $a->getAddress(), $m->getTo()));
        $this->assertSame(['x@team.example'], array_map(fn ($a) => $a->getAddress(), $m->getCc()));
        $this->assertSame([], $m->getBcc());
    }

    public function test_a_message_without_allowed_recipient_is_not_sent_and_empty_list_blocks_everything(): void
    {
        config(['mail.recipient_allowlist' => 'owner@real.example']);
        $sub = new EmailEventSubscriber;
        $this->assertFalse($sub->handleMessageSending(new MessageSending($this->message(['demo@leezr.test']), [])));
        $this->assertNull($sub->handleMessageSending(new MessageSending($this->message(['OWNER@real.example']), [])), 'case-insensitive');
        config(['mail.recipient_allowlist' => '']);
        $this->assertFalse(RecipientAllowlist::filter($this->message(['owner@real.example'])), 'fail-closed');
        $this->assertFalse(TransactionalMailChannel::available(), 'no secret-bearing mail through a real SMTP without allowlist');
        config(['mail.recipient_allowlist' => 'owner@real.example']);
        $this->assertTrue(TransactionalMailChannel::available());
    }

    public function test_not_applied_in_production_nor_to_log_or_local_catch_all(): void
    {
        config(['mail.recipient_allowlist' => '']);
        $this->app['env'] = 'production';
        $this->assertTrue(RecipientAllowlist::filter($this->message(['anyone@client.example'])));
        $this->app['env'] = 'staging';
        config(['mail.default' => 'log']);
        $this->assertFalse(RecipientAllowlist::enforced());
        $this->app['env'] = 'local';
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1']);
        $this->assertFalse(RecipientAllowlist::enforced(), 'Mailpit on a developer machine');
        $this->app['env'] = 'staging';
        $this->assertTrue(RecipientAllowlist::enforced(), 'localhost on a server is a real MTA');
    }

    public function test_every_mail_notification_uses_the_platform_smtp(): void
    {
        PlatformSetting::instance()->update(['email' => ['smtp_host' => 'mail.example.org', 'smtp_port' => 587, 'smtp_username' => 'box@example.org', 'smtp_password' => 'x', 'from_email' => 'box@example.org']]);
        config(['mail.default' => 'log']);
        $notifiable = new \Illuminate\Notifications\AnonymousNotifiable;
        (new EmailEventSubscriber)->handleNotificationSending(new NotificationSending($notifiable, new \Illuminate\Auth\Notifications\ResetPassword('t'), 'database'));
        $this->assertSame('log', config('mail.default'), 'other channels untouched');
        (new EmailEventSubscriber)->handleNotificationSending(new NotificationSending($notifiable, new \Illuminate\Auth\Notifications\ResetPassword('t'), 'mail'));
        $this->assertSame('dynamic', config('mail.default'));
        $this->assertSame('mail.example.org', config('mail.mailers.dynamic.host'));
        $this->assertSame(['smtp', 'mail.example.org'], RecipientAllowlist::effectiveTransport());
    }
}
