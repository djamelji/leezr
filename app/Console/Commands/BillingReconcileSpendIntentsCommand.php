<?php

namespace App\Console\Commands;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\SpendIntents\BillingSpendIntent;
use App\Core\Billing\SpendIntents\SpendIntentFulfiller;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Log;

/**
 * Billing Lot 6b — the third recovery path of the immediate settlements (synchronous return, webhook, THIS task) :
 *  - every open intent : the provider payment is re-read (a lost webhook, an unknown outcome) ;
 *  - `paid` but not executed : the operation is retried — never a new charge ;
 *  - quote validity over and still unpaid : the provider payment is CANCELLED first ; the intent expires and its draft
 *    goes only once the cancellation is CONFIRMED (a payment still processing keeps everything : money may arrive).
 */
class BillingReconcileSpendIntentsCommand extends Command implements Isolatable
{
    protected $signature = 'billing:reconcile-spend-intents';

    protected $description = 'Reconcile immediate settlements of new spends (Billing Lot 6b)';

    public function handle(StripePaymentAdapter $adapter): int
    {
        BillingJobHeartbeat::start('billing:reconcile-spend-intents');
        $counts = ['synced' => 0, 'fulfilled' => 0, 'expired' => 0, 'errors' => 0];

        BillingSpendIntent::whereIn('status', array_merge(BillingSpendIntent::OPEN, ['paid']))->orderBy('id')->chunkById(100, function ($intents) use ($adapter, &$counts) {
            foreach ($intents as $intent) {
                try {
                    $intent = SpendIntentFulfiller::sync($intent, 'task');
                    if ($intent->isOpen() && $intent->expires_at->isPast()) {
                        $intent = $this->expire($intent, $adapter);
                    }
                    $counts[match ($intent->status) { 'fulfilled' => 'fulfilled', 'expired' => 'expired', default => 'synced' }]++;
                } catch (\Throwable $e) {
                    $counts['errors']++;
                    Log::channel('billing')->error('[spend-intent] reconciliation failed', ['spend_intent_id' => $intent->id, 'error' => $e->getMessage()]);
                }
            }
        });

        BillingJobHeartbeat::finish('billing:reconcile-spend-intents', $counts['errors'] > 0 ? 'failed' : 'ok', $counts);
        $this->info(json_encode($counts));

        return self::SUCCESS;
    }

    private function expire(BillingSpendIntent $intent, StripePaymentAdapter $adapter): BillingSpendIntent
    {
        if (! $intent->provider_payment_id) {
            return SpendIntentFulfiller::release($intent, 'expired'); // no provider payment was ever handed out
        }
        if ($intent->status === 'processing') {
            return $intent; // a SEPA debit in flight : the outcome decides, nothing is released
        }
        $adapter->cancelPaymentIntent($intent->provider_payment_id);

        return SpendIntentFulfiller::sync($intent, 'task'); // `canceled` confirmed by Stripe → released ; `succeeded` → honoured
    }
}
