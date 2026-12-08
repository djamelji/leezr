<?php

namespace Tests\Feature;

use App\Core\Email\EmailLog;
use App\Core\Modules\ModuleRegistry;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformSetting;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * ADR-946.4 — Platform › Messagerie › « Tester la connexion » is an authenticated SMTP handshake only :
 * it never sends a message, never writes an e-mail log and is not subject to the DEV recipient allowlist ;
 * a refused connection answers 422 with the server's explicit message (shown as-is by the screen).
 */
class PlatformSmtpConnectionTestEndpointTest extends TestCase
{
    use RefreshDatabase;

    private PlatformUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        $this->admin = PlatformUser::create(['first_name' => 'Mail', 'last_name' => 'Admin', 'email' => 'mail-admin@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());
    }

    public function test_stored_passwords_are_never_returned_and_a_save_without_a_new_password_keeps_them(): void
    {
        $s = PlatformSetting::firstOrCreate([]);
        $s->update(['email' => ['smtp_host' => 'mail.example.com', 'smtp_username' => 'sender@example.com', 'smtp_password' => 'stored-smtp-secret',
            'imap_host' => 'mail.example.com', 'imap_username' => 'sender@example.com', 'imap_password' => 'stored-imap-secret']]);
        $api = $this->actingAs($this->admin, 'platform');

        $show = $api->getJson('/api/platform/email/settings')->assertOk();
        $this->assertStringNotContainsString('stored-smtp-secret', $show->getContent());
        $this->assertStringNotContainsString('stored-imap-secret', $show->getContent());
        $show->assertJsonPath('settings.smtp_password_set', true)->assertJsonPath('imap.imap_password_set', true);

        foreach (['********', '', null] as $empty) {
            $api->putJson('/api/platform/email/settings', ['smtp_host' => 'mail.example.com', 'smtp_password' => $empty, 'imap_password' => $empty])->assertOk();
        }
        $api->putJson('/api/platform/email/settings', ['smtp_port' => 587])->assertOk(); // field absent
        $e = PlatformSetting::first()->email;
        $this->assertSame('stored-smtp-secret', $e['smtp_password'], 'masked / empty / null / absent keeps the SMTP password');
        $this->assertSame('stored-imap-secret', $e['imap_password'], 'masked / empty / null / absent keeps the IMAP password');

        $api->putJson('/api/platform/email/settings', ['smtp_password' => 'a-new-password'])->assertOk();
        $this->assertSame('a-new-password', PlatformSetting::first()->email['smtp_password'], 'a real new password is saved');
    }

    public function test_a_refused_connection_is_a_422_with_an_explicit_message_and_nothing_is_sent(): void
    {
        config(['mail.recipient_allowlist' => ['allowed@example.com']]); // DEV protection active
        Mail::fake();
        $s = PlatformSetting::firstOrCreate([]);
        $s->update(['email' => ['smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_encryption' => 'tls',
            'smtp_username' => 'sender@example.com', 'smtp_password' => 'not-the-real-one', 'from_email' => 'sender@example.com']]);

        $r = $this->actingAs($this->admin, 'platform')->postJson('/api/platform/email/settings/test');

        $r->assertStatus(422)->assertJsonPath('success', false);
        $this->assertNotEmpty($r->json('message'), 'the SMTP failure is explained, not a bare 422');
        $this->assertStringNotContainsString('not-the-real-one', (string) $r->getContent(), 'the password is never echoed');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, EmailLog::count(), 'a connection test is not an e-mail : no log');
        $this->assertSame(['allowed@example.com'], config('mail.recipient_allowlist'), 'the DEV allowlist is untouched');
    }
}
