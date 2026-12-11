<?php

namespace Tests\Feature;

use App\Core\Billing\Dunning\DunningNotifier;
use App\Core\Billing\Invoice;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-964.5 closure condition — a billing e-mail whose first delivery FAILS (mail server unreachable) is retried by the
 * real queue (database driver, worker run) and delivered ONCE ; the in-app notice is written once, never re-sent by
 * the retry ; a second trigger of the same event sends nothing.
 */
class BillingNotificationDeliveryResumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_billing_email_is_retried_by_the_queue_and_delivered_once(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Fields\FieldDefinitionCatalog::sync();
        config(['queue.default' => 'database']);
        $company = Company::create(['name' => 'Co', 'slug' => 'co-resume', 'jobdomain_key' => 'logistique']);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $invoice = Invoice::create(['company_id' => $company->id, 'currency' => 'EUR', 'status' => 'overdue', 'number' => 'INV-R-1',
            'amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'tax_rate_bps' => 2000, 'wallet_credit_applied' => 0, 'amount_due' => 3480, 'due_at' => now()->subDay()]);

        DunningNotifier::notifyPaymentFailed($invoice);
        DunningNotifier::notifyPaymentFailed($invoice->fresh()); // the same event again : nothing more
        $this->assertSame(1, DB::table('jobs')->count(), 'one mail job queued');
        $inApp = DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->count();
        $this->assertSame(1, $inApp);

        // 1st attempt : the mail server is unreachable → the job fails and is released for a later attempt
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);
        app('mail.manager')->forgetMailers();
        Artisan::call('queue:work', ['--once' => true, '--queue' => 'default', '--tries' => 3]);
        $job = DB::table('jobs')->first();
        $this->assertNotNull($job, 'released for a retry, not lost');
        $this->assertSame(1, (int) $job->attempts);
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // the server is back, the backoff has run : the retry delivers it — once
        config(['mail.default' => 'array']);
        app('mail.manager')->forgetMailers();
        $this->travel(2)->minutes();
        Artisan::call('queue:work', ['--once' => true, '--queue' => 'default', '--tries' => 3]);
        $this->assertSame(0, DB::table('jobs')->count());
        $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame($owner->email, $sent->first()->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertSame($inApp, DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->count(), 'the retry never re-writes the in-app notice');
    }
}
