<?php

namespace App\Console\Commands;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\Disputes\BillingDispute;
use App\Core\Billing\Disputes\DisputeSynchronizer;
use Illuminate\Console\Command;

/**
 * ADR-971.9 — reconcile the disputes whose events could not order contradictory outcomes (needs_provider_check) with the
 * provider's canonical object. Manual, never scheduled ; the adapter refuses a LIVE key outside production.
 *   billing:disputes-reconcile                 → every flagged dispute
 *   billing:disputes-reconcile --id=dp_…       → one dispute (flagged or not)
 *   billing:disputes-reconcile --dry-run       → list only
 */
class BillingDisputesReconcileCommand extends Command
{
    protected $signature = 'billing:disputes-reconcile {--id=* : Provider dispute id} {--dry-run}';

    protected $description = 'Reconcile flagged payment disputes with the provider canonical object (ADR-971.9)';

    public function handle(StripePaymentAdapter $stripe): int
    {
        $q = BillingDispute::withoutCompanyScope()->orderBy('id');
        $ids = (array) $this->option('id');
        $ids === [] ? $q->where('needs_provider_check', true) : $q->whereIn('provider_dispute_id', $ids);
        $disputes = $q->get();
        if ($disputes->isEmpty()) {
            $this->info('No dispute to reconcile.');

            return self::SUCCESS;
        }
        $failed = 0;
        foreach ($disputes as $d) {
            if ($this->option('dry-run')) {
                $this->line("{$d->provider_dispute_id} : {$d->status}");

                continue;
            }
            try {
                $r = DisputeSynchronizer::apply($stripe->retrieveDispute($d->provider_dispute_id), 'provider.reconciliation', 'reconcile:'.now()->format('YmdHisu'), null, true);
                $this->line("{$d->provider_dispute_id} : {$d->status} → {$r['dispute']?->status}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$d->provider_dispute_id} : ".$e->getMessage());
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
