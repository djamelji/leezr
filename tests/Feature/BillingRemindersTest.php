<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Notifications\Billing\BillingIdentityIncomplete;
use App\Notifications\Billing\InvoiceDueSoon;
use App\Notifications\Billing\TrialExpiring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * ADR-964.4 — automatic billing reminders : sent once, through the notification engine, as the Platform policy says.
 */
class BillingRemindersTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Fields\FieldDefinitionCatalog::sync();
        Notification::fake();
        $this->company = Company::create(['name' => 'Co', 'slug' => 'co', 'jobdomain_key' => 'logistique']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
    }

    private function invoice(array $attrs = []): Invoice
    {
        return Invoice::create(array_merge([
            'company_id' => $this->company->id, 'currency' => 'EUR', 'status' => 'open', 'number' => 'INV-T-'.uniqid(),
            'amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'tax_rate_bps' => 2000, 'wallet_credit_applied' => 0,
            'amount_due' => 3480, 'due_at' => now()->addDays(2),
        ], $attrs));
    }

    private function events(string $topic): int
    {
        return DB::table('notification_events')->where('company_id', $this->company->id)->where('topic_key', $topic)->count();
    }

    private function trial(): Subscription
    {
        return Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal',
            'status' => 'trialing', 'is_current' => 1, 'trial_ends_at' => now()->addDays(10)]);
    }

    private function completeIdentity(): void
    {
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@co.test'] as $code => $v) {
            $def = FieldDefinition::where('code', $code)->first();
            $this->assertNotNull($def, "field {$code} seeded");
            FieldValue::updateOrCreate(['field_definition_id' => $def->id, 'model_type' => 'company', 'model_id' => $this->company->id], ['value' => $v]);
        }
    }

    public function test_an_invoice_due_soon_is_recalled_once_with_its_amount_date_and_link(): void
    {
        $invoice = $this->invoice();

        Artisan::call('billing:send-reminders');
        Artisan::call('billing:send-reminders'); // the next day's run : nothing more

        Notification::assertSentToTimes($this->owner, InvoiceDueSoon::class, 1);
        $this->assertSame(1, $this->events('billing.invoice_due_soon'));
        $event = DB::table('notification_events')->where('topic_key', 'billing.invoice_due_soon')->first();
        $this->assertSame('/company/billing/invoices/'.$invoice->id, $event->link);
        $this->assertStringContainsString('34,80 EUR', $event->body);
        $this->assertStringNotContainsString(':', str_replace(['/'], '', preg_replace('/\d{2}\/\d{2}\/\d{4}/', '', $event->body)), 'every placeholder is filled');
        $this->assertNotEmpty($invoice->fresh()->metadata['due_reminder_sent_at'] ?? null);
    }

    public function test_a_failed_send_gives_the_mark_back_and_the_next_run_sends_it(): void
    {
        $invoice = $this->invoice();
        \App\Core\Notifications\NotificationEvent::creating(fn () => throw new \RuntimeException('store down'));

        Artisan::call('billing:send-reminders');
        $this->assertArrayNotHasKey('due_reminder_sent_at', $invoice->fresh()->metadata ?? [], 'the reminder is not lost');

        \App\Core\Notifications\NotificationEvent::flushEventListeners();
        Artisan::call('billing:send-reminders');
        $this->assertSame(1, $this->events('billing.invoice_due_soon'));
        $this->assertNotEmpty($invoice->fresh()->metadata['due_reminder_sent_at'] ?? null);
    }

    public function test_a_refused_invoice_is_told_once_with_its_amount_whatever_the_number_of_retries(): void
    {
        $sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal',
            'status' => 'active', 'is_current' => 1, 'current_period_start' => now()->subMonth(), 'current_period_end' => now()->addMonth()]);
        $invoice = $this->invoice(['subscription_id' => $sub->id, 'status' => 'overdue', 'due_at' => now()->subDays(2), 'next_retry_at' => now()->subHour(), 'retry_count' => 0]);
        PlatformBillingPolicy::instance()->update(['max_retry_attempts' => 5]);

        \App\Core\Billing\DunningEngine::processOverdueInvoices();
        $invoice->refresh()->update(['next_retry_at' => now()->subHour()]);
        \App\Core\Billing\DunningEngine::processOverdueInvoices();

        $this->assertSame(2, $invoice->fresh()->retry_count, 'two retries really ran');
        Notification::assertSentToTimes($this->owner, \App\Notifications\Billing\PaymentFailed::class, 1);
        $this->assertSame(1, $this->events('billing.payment_failed'));
        $this->assertSame('34,80 EUR', DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->value('data')
            ? json_decode(DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->value('data'), true)['amount'] : null);
    }

    public function test_a_refused_invoice_finally_paid_is_told_paid_once(): void
    {
        $sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal',
            'status' => 'active', 'is_current' => 1, 'current_period_start' => now()->subMonth(), 'current_period_end' => now()->addMonth()]);
        $invoice = $this->invoice(['subscription_id' => $sub->id, 'status' => 'overdue', 'due_at' => now()->subDays(2), 'next_retry_at' => now()->subHour(), 'retry_count' => 0]);
        PlatformBillingPolicy::instance()->update(['max_retry_attempts' => 5]);
        \App\Core\Billing\DunningEngine::processOverdueInvoices(); // refused (no method) : told once

        $invoice->refresh()->update(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()]); // paid by any path
        $invoice->refresh()->update(['notes' => 'touched again']);

        Notification::assertSentToTimes($this->owner, \App\Notifications\Billing\PaymentReceived::class, 1);
        $this->assertSame(1, $this->events('billing.payment_received'));
    }

    public function test_no_reminder_out_of_the_window_for_a_paid_invoice_or_when_the_platform_turns_it_off(): void
    {
        $this->invoice(['due_at' => now()->addDays(10)]);                  // too far
        $this->invoice(['status' => 'paid', 'amount_due' => 0]);           // settled
        $this->invoice(['due_at' => now()->subDay(), 'status' => 'overdue']); // dunning's business

        Artisan::call('billing:send-reminders');
        $this->assertSame(0, $this->events('billing.invoice_due_soon'));

        PlatformBillingPolicy::instance()->update(['invoice_due_reminder_days' => 0]);
        $this->invoice();
        Artisan::call('billing:send-reminders');
        $this->assertSame(0, $this->events('billing.invoice_due_soon'), '0 = no reminder');
        Notification::assertNotSentTo($this->owner, InvoiceDueSoon::class);
    }

    public function test_the_window_follows_the_platform_policy(): void
    {
        PlatformBillingPolicy::instance()->update(['invoice_due_reminder_days' => 7]);
        $this->invoice(['due_at' => now()->addDays(6)]);

        Artisan::call('billing:send-reminders');

        $this->assertSame(1, $this->events('billing.invoice_due_soon'));
    }

    public function test_an_incomplete_billing_identity_during_a_trial_is_told_once_with_the_fields_to_complete(): void
    {
        $sub = $this->trial();

        Artisan::call('billing:send-reminders');
        Artisan::call('billing:send-reminders');

        Notification::assertSentToTimes($this->owner, BillingIdentityIncomplete::class, 1);
        $this->assertSame(1, $this->events('billing.identity_incomplete'));
        $link = DB::table('notification_events')->where('topic_key', 'billing.identity_incomplete')->value('link');
        $this->assertStringStartsWith('/company/profile/overview?missing=', $link);
        $this->assertStringContainsString('billing_email', $link);
        $this->assertNotEmpty($sub->fresh()->metadata['identity_reminder_sent_at'] ?? null);
    }

    public function test_a_complete_identity_or_an_active_subscription_is_never_reminded(): void
    {
        $this->completeIdentity();
        $this->trial();
        Artisan::call('billing:send-reminders');

        $other = Company::create(['name' => 'Other', 'slug' => 'other', 'jobdomain_key' => 'logistique']);
        $owner2 = User::factory()->create();
        $other->memberships()->create(['user_id' => $owner2->id, 'role' => 'owner']);
        Subscription::create(['company_id' => $other->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal', 'status' => 'active', 'is_current' => 1]);
        Artisan::call('billing:send-reminders');

        Notification::assertNotSentTo($this->owner, BillingIdentityIncomplete::class);
        Notification::assertNotSentTo($owner2, BillingIdentityIncomplete::class);
    }

    public function test_the_trial_end_reminder_says_whole_days_and_links_to_the_payment_methods(): void
    {
        $this->completeIdentity();
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal',
            'status' => 'trialing', 'is_current' => 1, 'trial_ends_at' => now()->addDays(2)->addHours(3)]);

        Artisan::call('billing:check-trial-expiring');

        Notification::assertSentToTimes($this->owner, TrialExpiring::class, 1);
        $event = DB::table('notification_events')->where('topic_key', 'billing.trial_expiring')->first();
        $this->assertStringContainsString('3 jours', $event->body, 'whole days, :days filled');
        $this->assertSame('/company/billing/payment-methods', $event->link);
    }
}
