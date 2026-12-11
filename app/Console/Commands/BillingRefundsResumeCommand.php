<?php

namespace App\Console\Commands;

use App\Core\Billing\PaymentRefundService;
use Illuminate\Console\Command;

/**
 * ADR-962.97 — a bank refund whose provider call ended without an answer stays `requested` (amount reserved). It is
 * re-submitted with its OWN key (the provider answers with the same refund, never a second one) while the provider
 * guarantees idempotency (< 23 h) ; older ones are shown as « refund_uncertain » anomalies and never retried blindly.
 */
class BillingRefundsResumeCommand extends Command
{
    protected $signature = 'billing:refunds-resume';

    protected $description = 'Re-submit bank refunds whose provider answer is unknown (same idempotency key, < 23 h)';

    public function handle(PaymentRefundService $service): int
    {
        $count = $service->resumeUncertain();
        $this->info("Refunds re-submitted: {$count}");

        return self::SUCCESS;
    }
}
